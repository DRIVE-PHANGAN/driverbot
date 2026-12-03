<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\Customers\Enums\IdentityProvider;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;

class CustomerBotLogin
{
    public function enabled(): bool
    {
        return config('customer_auth.enabled') === true && config('customer_auth.bot.enabled') === true
            && preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', (string) config('customer_auth.bot.username')) === 1;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled()) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
    }

    /** @return array{confirmation_code: string, deep_link: string, expires_in: int} */
    public function begin(Request $request, string $locale, bool $link = false): array
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        $this->assertEnabled();
        $account = $link ? app(CustomerNativeSession::class)->current($request) : null;
        // A login started while already signed in must not silently replace identity.
        if (! $link && $request->user('customer_web') !== null) {
            throw new CustomerAuthException('customer_identity_conflict', 409);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $code = strtoupper(bin2hex(random_bytes(3)));
        $session = app(CustomerAuthContext::class)->sessionHash($request);
        DB::transaction(function () use ($token, $code, $session, $locale, $account): void {
            DB::table('customer_bot_login_challenges')->where('session_hash', $session)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            DB::table('customer_bot_login_challenges')->insert([
                'token_hash' => hash('sha256', $token), 'session_hash' => $session, 'confirmation_code' => $code,
                'intent' => $account === null ? 'login' : 'link', 'locale' => $locale,
                'customer_account_id' => $account?->id, 'account_session_version' => $account?->session_version,
                'expires_at' => now()->addSeconds(300), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $request->session()->put('customer_bot_challenge_hash', hash('sha256', $token));

        return ['confirmation_code' => $code, 'deep_link' => 'https://t.me/'.config('customer_auth.bot.username').'?start=web_'.$token,
            'expires_in' => 300];
    }

    /**
     * Called only behind the trusted Bot API bearer; browser never attests a Telegram ID.
     *
     * @return array{origin: string, confirmation_code: string, locale: string, expires_in: int}|array{origin: string, confirmed: true}
     */
    public function attest(string $token, string $actor, ?string $code = null): array
    {
        $this->assertEnabled();
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) !== 1 || preg_match('/^[1-9][0-9]{0,19}$/D', $actor) !== 1) {
            throw new CustomerAuthException;
        }

        return DB::transaction(function () use ($token, $actor, $code): array {
            $row = $this->valid(DB::table('customer_bot_login_challenges')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first());
            if ($code !== null && $row->telegram_user_id === null) {
                throw new CustomerAuthException;
            }
            if ($row->telegram_user_id !== null && ! hash_equals($row->telegram_user_id, $actor)) {
                throw new CustomerAuthException('customer_auth_failed', 409);
            }
            if ($code !== null && (! preg_match('/^[A-F0-9]{6}$/D', $code) || ! hash_equals($row->confirmation_code, $code))) {
                throw new CustomerAuthException;
            }
            DB::table('customer_bot_login_challenges')->where('id', $row->id)->update([
                'telegram_user_id' => $actor, 'confirmed_at' => $code !== null ? ($row->confirmed_at ?? now()) : $row->confirmed_at,
                'updated_at' => now(),
            ]);
            $common = ['origin' => app(CustomerAuthContext::class)->origin()];

            return $code === null
                ? [...$common, 'confirmation_code' => $row->confirmation_code, 'locale' => $row->locale,
                    'expires_in' => max(0, CarbonImmutable::parse($row->expires_at)->getTimestamp() - now()->getTimestamp())]
                : [...$common, 'confirmed' => true];
        });
    }

    /** @return array{status: 'pending'|'ready'} */
    public function poll(Request $request): array
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        $this->assertEnabled();
        $row = $this->browserRow($request);

        // Read only: polling cannot bind identity, consume a challenge or rotate a session.
        return ['status' => $row->confirmed_at === null ? 'pending' : 'ready'];
    }

    public function consume(Request $request): void
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        $this->assertEnabled();
        try {
            $account = DB::transaction(function () use ($request): CustomerAccount {
                $row = $this->browserRow($request, true);
                if ($row->confirmed_at === null || $row->telegram_user_id === null) {
                    throw new CustomerAuthException;
                }
                $linkAccount = $row->intent === 'link' ? app(CustomerNativeSession::class)->current($request) : null;
                if ($linkAccount !== null && ($linkAccount->id !== (int) $row->customer_account_id
                    || $linkAccount->session_version !== (int) $row->account_session_version)) {
                    throw new CustomerAuthException;
                }
                $actor = $row->telegram_user_id;
                // Same lock key as TelegramCustomerService, preventing duplicate first sync/login.
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['telegram:'.$actor]);
                }
                $identity = CustomerIdentity::query()->where('provider', IdentityProvider::Telegram->value)
                    ->where('external_id', $actor)->lockForUpdate()->first();
                $botIdentity = DB::table('customer_bot_account_identities')->where('telegram_user_id', $actor)->lockForUpdate()->first();
                $customer = $identity === null ? null : Customer::query()->lockForUpdate()->findOrFail($identity->customer_id);
                if ($customer === null) {
                    $customer = $linkAccount === null ? Customer::query()->create(['name' => 'Telegram #'.$actor, 'locale' => $row->locale === 'uk' ? 'ua' : $row->locale,
                        'private_data' => ['name_completed' => false, 'language_completed' => false]]) : $linkAccount->customer;
                    $customer->identities()->create(['provider' => IdentityProvider::Telegram, 'external_id' => $actor, 'metadata' => []]);
                }
                $legacyAccount = CustomerAccount::query()->where('customer_id', $customer->id)->lockForUpdate()->first();
                $account = $botIdentity === null ? $legacyAccount : app(CustomerIdentityService::class)->active((int) $botIdentity->customer_account_id, true);
                if ($linkAccount !== null) {
                    if (DB::table('customer_bot_account_identities')->where('customer_account_id', $linkAccount->id)
                        ->where('telegram_user_id', '!=', $actor)->exists()) {
                        throw new CustomerAuthException('customer_identity_conflict', 409);
                    }
                    // No automatic merge/reparent of an existing bot Customer or account.
                    if (($legacyAccount !== null && $legacyAccount->id !== $linkAccount->id)
                        || ($account !== null && $account->id !== $linkAccount->id)) {
                        throw new CustomerAuthException('customer_identity_conflict', 409);
                    }
                    $account = $linkAccount;
                }
                if ($account === null) {
                    $account = CustomerAccount::query()->create(['customer_id' => $customer->id]);
                }
                $account = app(CustomerIdentityService::class)->active($account->id, true);
                if ($row->intent === 'link' && $account->session_version !== (int) $row->account_session_version) {
                    throw new CustomerAuthException('customer_sign_in_required', 401);
                }
                if ($botIdentity !== null && $botIdentity->customer_account_id !== $account->id) {
                    throw new CustomerAuthException('customer_identity_conflict', 409);
                }
                if ($botIdentity === null) {
                    DB::table('customer_bot_account_identities')->insert([
                        'customer_account_id' => $account->id, 'telegram_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                DB::table('customer_bot_login_challenges')->where('id', $row->id)->update(['consumed_at' => now(), 'updated_at' => now()]);

                return $account;
            });
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new CustomerAuthException('customer_identity_conflict', 409);
            }
            throw $exception;
        }
        app(CustomerNativeSession::class)->login($request, $account);
        $request->session()->forget('customer_bot_challenge_hash');
    }

    private function browserRow(Request $request, bool $lock = false): stdClass
    {
        $hash = $request->session()->get('customer_bot_challenge_hash');
        $query = DB::table('customer_bot_login_challenges')->where('token_hash', is_string($hash) ? $hash : '');
        $row = $this->valid(($lock ? $query->lockForUpdate() : $query)->first());
        if (! hash_equals($row->session_hash, app(CustomerAuthContext::class)->sessionHash($request))) {
            throw new CustomerAuthException;
        }

        return $row;
    }

    private function valid(?stdClass $row): stdClass
    {
        if ($row === null || $row->consumed_at !== null || now()->gte($row->expires_at)) {
            throw new CustomerAuthException;
        }

        return $row;
    }
}
