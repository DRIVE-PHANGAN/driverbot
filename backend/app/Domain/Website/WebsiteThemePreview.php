<?php

namespace App\Domain\Website;

use Illuminate\Http\Request;

/**
 * The admin "Website design" page shows read-only public pages in a frame and sends the
 * unsaved theme to them. Only those pages, only with ?design-preview=1 and only the admin
 * origin may frame them; everything else keeps frame-ancestors 'self'.
 */
class WebsiteThemePreview
{
    public const PAGES = ['website.home', 'website.catalog', 'website.vehicle', 'website.island-guide', 'website.how-it-works', 'website.policy'];

    public static function requested(Request $request): bool
    {
        return config('website.design') === 'v2' && $request->isMethod('GET')
            && $request->query('design-preview') === '1' && $request->routeIs(...self::PAGES)
            && self::adminOrigin() !== null;
    }

    /** scheme://host[:port] of the admin panel. */
    public static function adminOrigin(): ?string
    {
        return self::origin((string) config('app.url'));
    }

    /** scheme://host[:port] of the public website. */
    public static function websiteOrigin(): ?string
    {
        return self::origin((string) config('website.url'));
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ! is_string($parts['host'] ?? null)) {
            return null;
        }

        return strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
