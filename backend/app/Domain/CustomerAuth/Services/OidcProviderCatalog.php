<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;

class OidcProviderCatalog
{
    /** @return array{issuer: string, authorization: string, token: string, jwks: string, client_id: string, client_secret: string, scope: string} */
    public function get(string $provider): array
    {
        if (! $this->enabled($provider)) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
        $endpoints = match ($provider) {
            'google' => ['issuer' => 'https://accounts.google.com', 'authorization' => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token' => 'https://oauth2.googleapis.com/token', 'jwks' => 'https://www.googleapis.com/oauth2/v3/certs'],
            'telegram' => ['issuer' => 'https://oauth.telegram.org', 'authorization' => 'https://oauth.telegram.org/auth',
                'token' => 'https://oauth.telegram.org/token', 'jwks' => 'https://oauth.telegram.org/.well-known/jwks.json'],
            default => throw new CustomerAuthException('customer_auth_unavailable', 503),
        };

        return ['issuer' => $endpoints['issuer'], 'authorization' => $endpoints['authorization'], 'token' => $endpoints['token'], 'jwks' => $endpoints['jwks'],
            'client_id' => (string) config("customer_auth.providers.{$provider}.client_id"),
            'client_secret' => (string) config("customer_auth.providers.{$provider}.client_secret"),
            'scope' => $provider === 'google' ? 'openid email profile'
                : ('openid profile'.(config('customer_auth.providers.telegram.request_phone') ? ' phone' : ''))];
    }

    public function enabled(string $provider): bool
    {
        return in_array($provider, ['google', 'telegram'], true) && config('customer_auth.enabled') === true
            && config("customer_auth.providers.{$provider}.enabled") === true
            && trim((string) config("customer_auth.providers.{$provider}.client_id")) !== ''
            && trim((string) config("customer_auth.providers.{$provider}.client_secret")) !== '';
    }
}
