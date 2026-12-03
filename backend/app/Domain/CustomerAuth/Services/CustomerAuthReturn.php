<?php

namespace App\Domain\CustomerAuth\Services;

use Illuminate\Http\Request;

class CustomerAuthReturn
{
    private const SESSION_KEY = 'customer_auth_return';

    public function safe(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 4096 || preg_match('/[\\\\\x00-\x20\x7f#]/', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if (! is_array($parts) || array_diff(array_keys($parts), ['path', 'query']) !== []) {
            return null;
        }
        $path = $parts['path'] ?? '';
        // Match only application pages. Encoded separators, dot segments, auth
        // callbacks and private/admin routes never become a navigation target.
        if (! preg_match('~^/(?:en|ru|uk)(?:/?|/account|/(?:cars|scooters|how-it-works|island-guide)|/vehicles/[0-9]+-[A-Za-z0-9_-]+|/book/[0-9]+|/requests/[a-fA-F0-9-]{36}|/policies/(?:terms|privacy|contact))$~D', $path)
            || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f|5c)/i', $value)) {
            return null;
        }

        return $value;
    }

    public function loginUrl(Request $request, string $locale): string
    {
        $return = $request->isMethod('GET') ? $this->safe($request->getRequestUri()) : null;

        return '/'.$locale.'/account/login'.($return === null ? '' : '?'.http_build_query(['return_to' => $return], '', '&', PHP_QUERY_RFC3986));
    }

    public function capture(Request $request): void
    {
        if ($request->query->has('return_to')) {
            $this->remember($request, $request->query('return_to'));
        }
    }

    public function remember(Request $request, mixed $value): void
    {
        $safe = $this->safe($value);
        if ($safe === null) {
            $request->session()->forget(self::SESSION_KEY);
        } else {
            $request->session()->put(self::SESSION_KEY, $safe);
        }
    }

    public function pending(Request $request): ?string
    {
        return $this->safe($request->session()->get(self::SESSION_KEY));
    }

    public function consume(Request $request, string $locale): string
    {
        return $this->safe($request->session()->pull(self::SESSION_KEY)) ?? '/'.$locale.'/account';
    }
}
