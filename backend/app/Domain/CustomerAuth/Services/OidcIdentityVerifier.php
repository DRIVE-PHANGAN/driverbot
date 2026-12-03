<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\Customers\Services\PhoneNumberService;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Throwable;

class OidcIdentityVerifier
{
    public function __construct(private readonly OidcTransport $transport) {}

    /** @return array{provider:string,issuer:string,subject:string,name:string,email:?string,phone_e164:?string} */
    public function verify(string $provider, #[\SensitiveParameter] string $token, string $nonceHash, int $challengeCreatedAt): array
    {
        $settings = app(OidcProviderCatalog::class)->get($provider);
        $previousTimestamp = JWT::$timestamp;
        $previousLeeway = JWT::$leeway;
        try {
            if ($token === '' || strlen($token) > 16384) {
                throw new CustomerAuthException;
            }
            $now = now()->getTimestamp();
            JWT::$timestamp = $now;
            JWT::$leeway = 30;
            $cacheKey = 'customer-oidc-jwks:'.$provider;
            $jwks = Cache::remember($cacheKey, 600, function () use ($provider): array {
                $keys = $this->transport->keys($provider);
                $this->rsaKeys($keys);

                return $keys;
            });
            try {
                $claims = JWT::decode($token, $this->rsaKeys($jwks));
            } catch (\UnexpectedValueException $exception) {
                // Only unknown kid warrants a single fresh JWKS fetch. Signature,
                // expiry and algorithm failures do not trigger a provider fetch loop.
                if (! str_contains($exception->getMessage(), 'kid') || ! str_contains($exception->getMessage(), 'key')) {
                    throw $exception;
                }
                $jwks = $this->transport->keys($provider);
                $this->rsaKeys($jwks);
                Cache::put($cacheKey, $jwks, 600);
                $claims = JWT::decode($token, $this->rsaKeys($jwks));
            }
            $issuer = $claims->iss ?? null;
            $allowedIssuers = $provider === 'google' ? ['https://accounts.google.com', 'accounts.google.com'] : [$settings['issuer']];
            $audiences = is_array($claims->aud ?? null) ? $claims->aud : [$claims->aud ?? null];
            if (! in_array($issuer, $allowedIssuers, true) || ! in_array($settings['client_id'], $audiences, true)
                || count($audiences) > 10 || (count($audiences) > 1 && ($claims->azp ?? null) !== $settings['client_id'])
                || (isset($claims->azp) && $claims->azp !== $settings['client_id'])
                || ! is_int($claims->exp ?? null) || ! is_int($claims->iat ?? null)
                || $claims->iat < $challengeCreatedAt - 60 || $claims->iat > $now + 30
                || $claims->exp <= $now - 30 || $claims->exp <= $claims->iat
                || ! is_string($claims->nonce ?? null) || ! hash_equals($nonceHash, hash('sha256', $claims->nonce))
                || ! is_string($claims->sub ?? null) || preg_match('/^[\x21-\x7E]{1,255}$/D', $claims->sub) !== 1) {
                throw new CustomerAuthException;
            }
            $email = null;
            if ($provider === 'google') {
                if (! in_array($claims->email_verified ?? null, [true, 'true'], true) || ! is_string($claims->email ?? null)
                    || strlen($claims->email) > 254 || filter_var($claims->email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new CustomerAuthException;
                }
                $email = $claims->email;
            }
            $phone = null;
            if ($provider === 'telegram' && config('customer_auth.providers.telegram.request_phone')
                && ($claims->phone_number_verified ?? null) === true && is_string($claims->phone_number ?? null)) {
                $value = $claims->phone_number;
                if (preg_match('/^\+?[1-9][0-9]{5,14}$/D', $value) === 1) {
                    $phone = app(PhoneNumberService::class)->normalizeInternational($value);
                }
            }

            return ['provider' => $provider, 'issuer' => $settings['issuer'], 'subject' => $claims->sub,
                'name' => is_string($claims->name ?? null) ? mb_substr(trim($claims->name), 0, 120) : '',
                'email' => $email, 'phone_e164' => $phone];
        } catch (Throwable) {
            throw new CustomerAuthException;
        } finally {
            JWT::$timestamp = $previousTimestamp;
            JWT::$leeway = $previousLeeway;
        }
    }

    /** @param array<string,mixed> $jwks
     * @return array<string, Key>
     */
    private function rsaKeys(array $jwks): array
    {
        $keys = $jwks['keys'] ?? null;
        if (! is_array($keys) || count($keys) > 10) {
            throw new CustomerAuthException;
        }
        $keys = array_values(array_filter($keys, fn ($key): bool => is_array($key)
            && ($key['kty'] ?? null) === 'RSA' && ($key['alg'] ?? 'RS256') === 'RS256'
            && ($key['use'] ?? 'sig') === 'sig' && is_string($key['kid'] ?? null)
            && strlen($key['kid']) > 0 && strlen($key['kid']) <= 128));

        return JWK::parseKeySet(['keys' => $keys], 'RS256');
    }
}
