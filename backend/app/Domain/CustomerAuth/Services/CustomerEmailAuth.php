<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Jobs\SendCustomerAuthMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class CustomerEmailAuth
{
    public function enabled(): bool
    {
        return config('customer_auth.enabled') === true && config('customer_auth.email.enabled') === true
            && config('customer_auth.email.delivery_ready') === true
            && ! config('website.block_outbound') && ! config('website.preview.enabled') && ! config('website.demo')
            && $this->safeMailTransport();
    }

    /** @param array<string, true> $seen */
    public function safeMailTransport(?string $name = null, array $seen = []): bool
    {
        $name ??= config('mail.default');
        if (! is_string($name) || isset($seen[$name]) || count($seen) >= 8) {
            return false;
        }
        $settings = config('mail.mailers.'.$name);
        if (! is_array($settings)) {
            return false;
        }
        $seen[$name] = true;
        $transport = $settings['transport'] ?? null;
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $children = $settings['mailers'] ?? [];

            return is_array($children) && $children !== [] && collect($children)
                ->every(fn ($child) => is_string($child) && $this->safeMailTransport($child, $seen));
        }
        if (! in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'mailgun', 'postmark', 'resend'], true)) {
            return false;
        }
        $url = $settings['url'] ?? null;

        return ! is_string($url) || $url === '' || in_array(parse_url($url, PHP_URL_SCHEME), ['smtp', 'smtps'], true);
    }

    public function assertAvailable(Request $request): void
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        if (! $this->enabled()) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
    }

    public function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function issue(Request $request, string $email, string $purpose, string $locale): void
    {
        $this->assertAvailable($request);
        if (! in_array($purpose, ['register', 'reset', 'add_email'], true)) {
            throw new CustomerAuthException;
        }
        $link = $purpose === 'add_email' ? app(CustomerNativeSession::class)->current($request) : null;
        $sessionHash = $link === null ? null : app(CustomerAuthContext::class)->sessionHash($request);
        $email = $this->normalize($email);
        $hash = hash_hmac('sha256', $email, (string) config('app.key'));
        // Same cooldown and response for existing, pending and unknown addresses.
        if (! RateLimiter::attempt('customer-email:'.$hash, 1, static fn () => true, 60)) {
            return;
        }
        DB::transaction(function () use ($email, $hash, $purpose, $locale, $link, $sessionHash): void {
            // Serialize registration/token rotation per address on PostgreSQL.
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['customer-email:'.$hash]);
            }
            $credential = DB::table('customer_email_credentials')->where('email', $email)->first();
            if ((in_array($purpose, ['register', 'add_email'], true) && $credential !== null) || ($purpose === 'reset' && $credential === null)
                || ($link !== null && DB::table('customer_email_credentials')->where('customer_account_id', $link->id)->exists())) {
                return;
            }
            DB::table('customer_email_tokens')->where('email_hash', $hash)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            $token = bin2hex(random_bytes(32));
            $id = DB::table('customer_email_tokens')->insertGetId([
                'token_hash' => hash('sha256', $token), 'email_hash' => $hash, 'email_ciphertext' => Crypt::encryptString($email),
                'purpose' => $purpose, 'locale' => $locale, 'expires_at' => now()->addMinutes(15),
                'customer_account_id' => $link?->id, 'account_session_version' => $link?->session_version, 'session_hash' => $sessionHash,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $outbox = DB::table('customer_auth_mail_outbox')->insertGetId([
                'customer_email_token_id' => $id, 'token_ciphertext' => Crypt::encryptString($token),
                'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            SendCustomerAuthMail::dispatch($outbox)->afterCommit();
        });
    }

    public function validToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $token) === 1
            && DB::table('customer_email_tokens')->where('token_hash', hash('sha256', $token))
                ->whereNull('consumed_at')->where('expires_at', '>', now())->exists();
    }

    public function choosePassword(Request $request, string $token, string $password): void
    {
        $this->assertAvailable($request);
        if (mb_strlen($password) < 12 || strlen($password) > 72) {
            throw new CustomerAuthException;
        }
        $passwordHash = Hash::make($password);
        DB::transaction(function () use ($request, $token, $passwordHash): void {
            $hint = DB::table('customer_email_tokens')->where('token_hash', hash('sha256', $token))->first();
            if ($hint === null) {
                throw new CustomerAuthException;
            }
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['customer-email:'.$hint->email_hash]);
            }
            $row = DB::table('customer_email_tokens')->where('id', $hint->id)->lockForUpdate()->first();
            if ($row === null || $row->consumed_at !== null || now()->gte($row->expires_at)) {
                throw new CustomerAuthException;
            }
            $email = Crypt::decryptString($row->email_ciphertext);
            $credential = DB::table('customer_email_credentials')->where('email', $email)->lockForUpdate()->first();
            if (in_array($row->purpose, ['register', 'add_email'], true)) {
                if ($credential !== null) {
                    throw new CustomerAuthException;
                }
                // The address is proven before either Customer or credential exists.
                // Never search legacy customers/OIDC identities by email or phone.
                if ($row->purpose === 'add_email') {
                    $account = app(CustomerNativeSession::class)->current($request);
                    $account = app(CustomerIdentityService::class)->active($account->id, true);
                    if ($account->id !== (int) $row->customer_account_id || $account->session_version !== (int) $row->account_session_version
                        || ! hash_equals((string) $row->session_hash, app(CustomerAuthContext::class)->sessionHash($request))
                        || DB::table('customer_email_credentials')->where('customer_account_id', $account->id)->exists()) {
                        throw new CustomerAuthException;
                    }
                } else {
                    $customer = Customer::query()->create(['name' => '', 'locale' => $row->locale]);
                    $account = CustomerAccount::query()->create(['customer_id' => $customer->id]);
                }
                DB::table('customer_email_credentials')->insert([
                    'customer_account_id' => $account->id, 'email' => $email, 'password' => $passwordHash,
                    'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif ($row->purpose === 'reset' && $credential !== null) {
                $account = app(CustomerIdentityService::class)->active((int) $credential->customer_account_id, true);
                DB::table('customer_email_credentials')->where('id', $credential->id)->update(['password' => $passwordHash, 'updated_at' => now()]);
                $account->forceFill(['session_version' => $account->session_version + 1])->save();
            } else {
                throw new CustomerAuthException;
            }
            DB::table('customer_email_tokens')->where('email_hash', $row->email_hash)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            DB::table('customer_auth_mail_outbox')->whereIn('customer_email_token_id', DB::table('customer_email_tokens')->where('email_hash', $row->email_hash)->select('id'))
                ->update(['token_ciphertext' => null]);
        });
        // Email proof never signs a browser in. Require a fresh password login.
    }

    public function login(Request $request, string $email, string $password): void
    {
        $this->assertAvailable($request);
        if (strlen($password) > 72) {
            throw new CustomerAuthException;
        }
        $attemptKey = 'customer-password:'.hash_hmac('sha256', $this->normalize($email), (string) config('app.key'));
        if (RateLimiter::tooManyAttempts($attemptKey, 5)) {
            throw new CustomerAuthException;
        }
        RateLimiter::hit($attemptKey, 300);
        // Framework-generated dummy follows the configured algorithm/cost, not a cheap fixed hash.
        $dummy = cache()->remember('customer-auth:dummy:'.hash('sha256', json_encode(config('hashing'), JSON_THROW_ON_ERROR)), 86400,
            static fn () => Hash::make(bin2hex(random_bytes(32))));
        $account = DB::transaction(function () use ($email, $password, $dummy): CustomerAccount {
            $credential = DB::table('customer_email_credentials')->where('email', $this->normalize($email))->lockForUpdate()->first();
            $valid = Hash::check($password, $credential->password ?? $dummy);
            if (! $valid || $credential === null || $credential->verified_at === null) {
                throw new CustomerAuthException;
            }

            // Same credential -> account lock order as reset. A concurrent reset
            // cannot grant the old password the new session version.
            return app(CustomerIdentityService::class)->active((int) $credential->customer_account_id, true);
        });
        app(CustomerNativeSession::class)->login($request, $account);
        RateLimiter::clear($attemptKey);
    }
}
