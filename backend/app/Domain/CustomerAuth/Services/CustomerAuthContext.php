<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use Illuminate\Http\Request;

class CustomerAuthContext
{
    public function origin(): string
    {
        $url = (string) config('website.url');
        $parts = parse_url($url);
        $adminHost = parse_url((string) config('app.url'), PHP_URL_HOST);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || ! is_string($adminHost) || strcasecmp($adminHost, $parts['host']) === 0
            || (config('website.domain') && strcasecmp((string) config('website.domain'), $parts['host']) !== 0)) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }

        return 'https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public function assertWebsite(Request $request): void
    {
        if (! config('customer_auth.enabled')) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
        abort_unless($request->isSecure() && strcasecmp($request->getSchemeAndHttpHost(), $this->origin()) === 0, 404);
    }

    public function sessionHash(Request $request): string
    {
        return hash_hmac('sha256', $request->session()->getId(), (string) config('app.key'));
    }
}
