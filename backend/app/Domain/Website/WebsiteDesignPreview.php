<?php

namespace App\Domain\Website;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Lets an admin see the new design on the live site while visitors keep the
 * classic look. The admin panel hands out a short signed link; opening it sets
 * an encrypted cookie that switches only that browser to the new design.
 */
class WebsiteDesignPreview
{
    public const COOKIE = 'website_design_preview';

    public const HOURS = 12;

    private const LINK_MINUTES = 120;

    /** True when the server runs the classic look, so a hidden preview makes sense. */
    public static function available(): bool
    {
        return config('website.enabled') === true && config('website.design') !== 'v2';
    }

    /**
     * Signed entry link on the public website. $path is where to land, e.g. "/ru/scooters";
     * $frame lands on the read-only page the admin design editor shows in its frame.
     */
    public static function link(string $locale, string $path = '', bool $frame = false): ?string
    {
        $base = rtrim((string) config('website.url'), '/');
        if (! self::available() || $base === '') {
            return null;
        }
        $relative = URL::temporarySignedRoute('website.design-preview', now()->addMinutes(self::LINK_MINUTES), [
            'locale' => $locale,
            'to' => self::safePath($path, $locale),
            ...($frame ? ['frame' => '1'] : []),
        ], absolute: false);

        return $base.$relative;
    }

    /** Switches this request to the new design when the preview cookie is valid. */
    public static function apply(Request $request): bool
    {
        if (! self::available() || ! self::active($request)) {
            return false;
        }
        config(['website.design' => 'v2']);
        $request->attributes->set('website_design_preview', true);
        view()->share('websiteDesignPreview', true);

        return true;
    }

    public static function active(Request $request): bool
    {
        $until = $request->cookies->get(self::COOKIE);
        if (! is_string($until) || ! ctype_digit($until)) {
            return false;
        }
        $until = (int) $until;

        return $until > time() && $until <= time() + self::HOURS * 3600;
    }

    public static function cookie(): Cookie
    {
        $until = time() + self::HOURS * 3600;

        return cookie(self::COOKIE, (string) $until, self::HOURS * 60, '/', null, null, true, false, 'lax');
    }

    public static function forget(): Cookie
    {
        return cookie()->forget(self::COOKIE);
    }

    /** Only same-site paths under a known locale; anything else lands on the home page. */
    public static function safePath(mixed $path, string $locale): string
    {
        $locales = (array) config('website.locales');
        if (is_string($path) && preg_match('~^/(en|ru|uk)(/[a-z0-9/_-]*)?$~D', $path, $match) === 1 && in_array($match[1], $locales, true)) {
            return $path;
        }

        return '/'.$locale;
    }
}
