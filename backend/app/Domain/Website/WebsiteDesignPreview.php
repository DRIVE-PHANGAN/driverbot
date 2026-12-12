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
        $locale = $request->route('locale');
        view()->share('websiteDesignPreviewExit', self::exitUrl(is_string($locale) ? $locale : 'en'));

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

    /**
     * True when the admin panel can set the preview cookie for the public website itself:
     * both run on one host, or the admin host is a subdomain of the website host
     * (admin.drivephangan.com → drivephangan.com). Production Nginx only lets known public
     * paths through, so the signed entry route on the website is not reachable there.
     */
    public static function adminSetsCookie(): bool
    {
        $admin = self::host((string) config('app.url'));
        $website = self::host((string) config('website.url'));

        return $admin !== null && $website !== null && ($admin === $website || str_ends_with($admin, '.'.$website));
    }

    /** Cookie Domain shared by the admin host and the website; null keeps it host-only. */
    public static function cookieDomain(): ?string
    {
        $admin = self::host((string) config('app.url'));
        $website = self::host((string) config('website.url'));

        return $admin !== null && $website !== null && $admin !== $website && str_ends_with($admin, '.'.$website) ? $website : null;
    }

    /** Plain website address for the preview; the admin page has already set the cookie. */
    public static function directUrl(string $path): ?string
    {
        $base = rtrim((string) config('website.url'), '/');

        return self::available() && $base !== '' ? $base.$path : null;
    }

    /** Where the "Exit preview" link in the preview bar points. */
    public static function exitUrl(string $locale): string
    {
        if (! self::adminSetsCookie()) {
            return '/'.$locale.'/design-preview/exit';
        }

        return rtrim((string) config('app.url'), '/').'/settings/website-design/preview-exit?locale='.rawurlencode($locale);
    }

    public static function cookie(): Cookie
    {
        $until = time() + self::HOURS * 3600;

        return cookie(self::COOKIE, (string) $until, self::HOURS * 60, '/', self::cookieDomain(), null, true, false, 'lax');
    }

    public static function forget(): Cookie
    {
        return cookie()->forget(self::COOKIE, '/', self::cookieDomain());
    }

    private static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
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
