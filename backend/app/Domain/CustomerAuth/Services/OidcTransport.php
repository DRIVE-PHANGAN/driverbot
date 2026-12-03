<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Throwable;

class OidcTransport
{
    private readonly Factory $http;

    public function __construct(?Factory $http = null)
    {
        // Separate, event-less client: instrumentation must not record OAuth
        // secrets or token responses. Tests inject a fully faked Factory.
        $this->http = $http ?? new Factory;
        if ($http === null && app()->environment('testing')) {
            $this->http->preventStrayRequests();
        }
    }

    public function token(string $provider, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri): string
    {
        $settings = app(OidcProviderCatalog::class)->get($provider);
        $this->assertOutboundAllowed();
        try {
            $request = $this->http->asForm()->acceptJson()->connectTimeout(2)->timeout(5)->withoutRedirecting()->withOptions(['stream' => true, 'read_timeout' => 5]);
            $body = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri,
                'client_id' => $settings['client_id'], 'code_verifier' => $verifier];
            if ($provider === 'telegram') {
                $request->withBasicAuth($settings['client_id'], $settings['client_secret']);
            } else {
                $body['client_secret'] = $settings['client_secret'];
            }
            // Authorization codes are single use. Never automatically retry exchanges.
            $data = $this->json($request->post($settings['token'], $body));
            if (! is_string($data['id_token'] ?? null) || strlen($data['id_token']) > 16384) {
                throw new CustomerAuthException;
            }

            return $data['id_token'];
        } catch (Throwable) {
            throw new CustomerAuthException;
        }
    }

    /** @return array<string, mixed> */
    public function keys(string $provider): array
    {
        $settings = app(OidcProviderCatalog::class)->get($provider);
        $this->assertOutboundAllowed();
        try {
            return $this->json($this->http->acceptJson()->connectTimeout(2)->timeout(5)->withoutRedirecting()
                ->withOptions(['stream' => true, 'read_timeout' => 5])->get($settings['jwks']));
        } catch (Throwable) {
            throw new CustomerAuthException;
        }
    }

    private function assertOutboundAllowed(): void
    {
        if (config('website.block_outbound') || config('website.preview.enabled') || config('website.demo')) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $stream = $response->toPsrResponse()->getBody();
        try {
            if (! $response->successful()) {
                throw new CustomerAuthException;
            }
            $body = '';
            while (strlen($body) <= 65536) {
                $chunk = $stream->read(min(8192, 65537 - strlen($body)));
                if ($chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            if (strlen($body) > 65536 || ! $stream->eof()) {
                throw new CustomerAuthException;
            }
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new CustomerAuthException;
            }

            return $data;
        } finally {
            $stream->close();
        }
    }
}
