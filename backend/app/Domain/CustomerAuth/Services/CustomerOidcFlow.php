<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Models\CustomerAccount;
use App\Models\CustomerAuthChallenge;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CustomerOidcFlow
{
    public function __construct(private readonly OidcTransport $transport, private readonly OidcIdentityVerifier $verifier,
        private readonly CustomerIdentityService $identities, private readonly CustomerAuthContext $context) {}

    public function begin(Request $request, string $provider, string $locale, ?CustomerAccount $linkAccount = null): string
    {
        $this->context->assertWebsite($request);
        $settings = app(OidcProviderCatalog::class)->get($provider);
        $sessionHash = $this->context->sessionHash($request);
        $challenge = DB::transaction(function () use ($sessionHash, $provider, $locale, $linkAccount): array {
            // Per-session bound complements IP/session HTTP rate limits. Lock the
            // session in the route too; unique state still protects direct calls.
            if (CustomerAuthChallenge::query()->where('session_hash', $sessionHash)->whereNull('consumed_at')->where('expires_at', '>', now())->count() >= 3) {
                throw new CustomerAuthException('customer_auth_throttled', 429);
            }
            if ($linkAccount !== null) {
                $this->identities->active($linkAccount->id, true);
            }
            $state = bin2hex(random_bytes(32));
            $nonce = bin2hex(random_bytes(32));
            $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $redirect = $this->context->origin().'/'.$locale.'/auth/'.$provider.'/callback';
            CustomerAuthChallenge::query()->create([
                'state_hash' => hash('sha256', $state), 'nonce_hash' => hash('sha256', $nonce),
                'session_hash' => $sessionHash, 'provider' => $provider, 'intent' => $linkAccount === null ? 'login' : 'link',
                'customer_account_id' => $linkAccount?->id, 'account_session_version' => $linkAccount?->session_version,
                'verifier' => $verifier, 'redirect_uri' => $redirect, 'locale' => $locale,
                'expires_at' => now()->addSeconds(min(600, max(60, (int) config('customer_auth.challenge_ttl_seconds', 300)))),
            ]);

            return compact('state', 'nonce', 'verifier', 'redirect');
        });

        return $settings['authorization'].'?'.http_build_query([
            'client_id' => $settings['client_id'], 'redirect_uri' => $challenge['redirect'], 'response_type' => 'code',
            'scope' => $settings['scope'], 'state' => $challenge['state'], 'nonce' => $challenge['nonce'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $challenge['verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function complete(Request $request, string $provider, string $locale): CustomerAccount
    {
        $this->context->assertWebsite($request);
        app(OidcProviderCatalog::class)->get($provider);
        // Consume before any exchange/provider validation, including user refusal.
        // Failures cannot reuse the challenge or leave a provisional login behind.
        $challenge = DB::transaction(function () use ($request, $provider, $locale): array {
            $state = $request->query('state');
            if (! is_string($state) || preg_match('/^[a-f0-9]{64}$/D', $state) !== 1) {
                throw new CustomerAuthException;
            }
            $model = CustomerAuthChallenge::query()->where('state_hash', hash('sha256', $state))->lockForUpdate()->first();
            if ($model === null || $model->consumed_at !== null
                || $model->provider !== $provider || $model->locale !== $locale
                || ! hash_equals($model->session_hash, $this->context->sessionHash($request))) {
                throw new CustomerAuthException;
            }
            $expired = CarbonImmutable::parse($model->getRawOriginal('expires_at'))->lte(now());
            $verifier = $expired ? null : $model->verifier;
            $data = ['verifier' => $verifier, 'redirect_uri' => $model->redirect_uri, 'nonce_hash' => $model->nonce_hash,
                'created_at' => $model->created_at->getTimestamp(), 'account_id' => $model->customer_account_id,
                'account_version' => $model->account_session_version, 'expired' => $expired];
            $model->forceFill(['consumed_at' => now(), 'verifier' => null])->save();

            return $data;
        });
        if ($challenge['expired'] || ! is_string($challenge['verifier'])) {
            throw new CustomerAuthException;
        }
        $linkAccount = null;
        if ($challenge['account_id'] !== null) {
            $current = Auth::guard('customer_web')->user();
            if (! $current instanceof CustomerAccount || $current->id !== (int) $challenge['account_id']
                || $current->session_version !== $challenge['account_version']) {
                throw new CustomerAuthException;
            }
            $linkAccount = $current;
        }
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '' || strlen($code) > 4096) {
            throw new CustomerAuthException;
        }
        $token = $this->transport->token($provider, $code, $challenge['verifier'], $challenge['redirect_uri']);
        $identity = $this->verifier->verify($provider, $token, $challenge['nonce_hash'], $challenge['created_at']);
        $account = $this->identities->resolve($identity, $locale, $linkAccount);
        // Regenerate for both login and explicit linking; retain only the same
        // guest ownership context, never claim its historical requests implicitly.
        $request->session()->regenerate(true);
        Auth::guard('customer_web')->login($account);
        $request->session()->put('customer_session_version', $account->session_version);

        return $account;
    }
}
