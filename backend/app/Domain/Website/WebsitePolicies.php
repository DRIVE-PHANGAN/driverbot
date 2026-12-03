<?php

namespace App\Domain\Website;

class WebsitePolicies
{
    public const RENTAL_TERMS_RELEASE = '2026-11-19';

    public static function bundledTerms(string $locale): bool
    {
        return ! config('website.demo')
            && config('website.rental_terms_release') === self::RENTAL_TERMS_RELEASE
            && config('website.terms_version') === self::RENTAL_TERMS_RELEASE
            && in_array($locale, ['en', 'ru', 'uk'], true)
            && view()->exists('website.partials.rental-terms.'.$locale);
    }

    public static function privacyAvailable(string $locale): bool
    {
        return filled(config("website.policies.privacy.$locale"));
    }

    public static function acceptingRequests(string $locale): bool
    {
        $mode = config('website.policy_mode', 'terms-and-privacy');
        $bundled = filled(config('website.rental_terms_release'));
        $terms = $bundled ? self::bundledTerms($locale) : filled(config("website.policies.terms.$locale"));

        return in_array($mode, ['terms-and-privacy', 'terms-only'], true)
            && (bool) config('website.accepting_requests') && filled(config('website.terms_version'))
            && $terms && ($mode === 'terms-only' || self::privacyAvailable($locale))
            && (! config('website.demo') || app()->environment(['local', 'testing']) || app(WebsitePreviewGuard::class)->verified());
    }
}
