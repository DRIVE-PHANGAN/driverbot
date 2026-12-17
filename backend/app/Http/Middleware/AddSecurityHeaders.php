<?php

namespace App\Http\Middleware;

use App\Domain\CustomerAuth\Services\OidcProviderCatalog;
use App\Domain\Website\VerifiedWebsiteReviews;
use App\Domain\Website\WebsiteAnalytics;
use App\Domain\Website\WebsiteSettings;
use App\Domain\Website\WebsiteThemePreview;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class AddSecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $this->configureTrustedProxies();
        $nonce = config('security.csp.enabled') ? Vite::useCspNonce() : null;
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // The admin design page frames read-only public pages; CSP frame-ancestors names that one origin.
        if (! config('security.csp.enabled') || ! WebsiteThemePreview::requested($request)) {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }
        $isOffer = $request->routeIs('website.offer*') || preg_match('~(?:^|/)offer(?:/|$)~i', $request->decodedPath()) === 1;
        $isRecovery = $request->is('forgot-password', 'reset-password', 'reset-password/*', '*/auth/*', '*/account', '*/account/*');
        $response->headers->set('Referrer-Policy', $isRecovery ? 'no-referrer' : 'strict-origin-when-cross-origin');
        if ($isRecovery) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($request->is('website', 'website/*')) {
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }
        if ($request->is('website-media/*')) {
            // Vehicle photos can be unpublished at any time. Design pictures (WebsiteImages) get a new
            // address with every upload, so only those may stay in the browser cache.
            if ($request->attributes->get('website_design_image') !== true || $response->getStatusCode() !== 200) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }
            if (! WebsiteSettings::indexable() || $response->getStatusCode() >= 400) {
                $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            }
        }
        // Apply these outside the website route middleware as well, including rejected
        // owner access, CSRF errors, validation failures and throttled submissions.
        if ($request->routeIs('website.*') || $isOffer) {
            $isContactValidation = $request->attributes->get('website_contact_private') === true;
            $isPrivateWebsite = $isOffer || $isContactValidation || $request->routeIs('website.booking*', 'website.status', 'website.quote', 'website.availability', 'website.contact.prepare');
            if (! WebsiteSettings::indexable() || $isPrivateWebsite || $request->query() !== []) {
                $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            }
            if ($isPrivateWebsite) {
                $response->headers->set('Cache-Control', 'no-store, private');
                $response->headers->set('Referrer-Policy', 'no-referrer');
            }
        }
        $response->headers->set('Permissions-Policy', 'camera=(), geolocation=(), microphone=()');
        if (config('website.preview.enabled')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Referrer-Policy', 'no-referrer');
        }
        if (! $isOffer && app(VerifiedWebsiteReviews::class)->browserWidgetConfiguration($request) !== null) {
            // Referrer-restricted browser keys need the public origin. Private
            // account/request pages keep the no-referrer policy above.
            $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        if (is_string($nonce)) {
            $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy($nonce, $request));
        }

        if (config('security.hsts.enabled') && $request->isSecure()) {
            $value = 'max-age='.(int) config('security.hsts.max_age', 31536000);

            if (config('security.hsts.include_subdomains')) {
                $value .= '; includeSubDomains';
            }

            $response->headers->set('Strict-Transport-Security', $value);
        }

        return $response;
    }

    private function configureTrustedProxies(): void
    {
        $trustedProxies = config('security.trusted_proxies', []);

        if (! is_array($trustedProxies) || $trustedProxies === []) {
            return;
        }

        Request::setTrustedProxies(
            $trustedProxies,
            Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
    }

    private function contentSecurityPolicy(string $nonce, Request $request): string
    {
        $formOrigins = ["'self'"];
        if ($request->routeIs('website.customer.account', 'website.customer.link') && config('customer_auth.enabled')) {
            foreach (['google' => 'https://accounts.google.com', 'telegram' => 'https://oauth.telegram.org'] as $provider => $origin) {
                if (app(OidcProviderCatalog::class)->enabled($provider)) {
                    $formOrigins[] = $origin;
                }
            }
        }
        $analyticsAllowed = app(WebsiteAnalytics::class)->configuration($request) !== null;
        $analyticsScripts = $analyticsAllowed ? ' https://www.googletagmanager.com' : '';
        $analyticsConnections = $analyticsAllowed ? ' https://www.googletagmanager.com https://*.google-analytics.com' : '';
        $placesAllowed = app(VerifiedWebsiteReviews::class)->browserWidgetConfiguration($request) !== null;
        $placesScripts = $placesAllowed ? ' https://maps.googleapis.com https://maps.gstatic.com' : '';
        $placesConnections = $placesAllowed ? ' https://*.googleapis.com https://*.gstatic.com https://*.google.com' : '';
        $placesImages = $placesAllowed ? ' https://*.googleapis.com https://*.gstatic.com https://*.googleusercontent.com https://*.ggpht.com' : '';
        $placesFonts = $placesAllowed ? ' https://fonts.gstatic.com' : '';
        $placesStyles = $placesAllowed ? ' https://fonts.googleapis.com' : '';
        $directives = [
            "default-src 'self'",
            "base-uri 'self'",
            "connect-src 'self'".$analyticsConnections.$placesConnections,
            "font-src 'self' https://fonts.bunny.net data:".$placesFonts,
            'form-action '.implode(' ', $formOrigins),
            "frame-ancestors 'self'".(WebsiteThemePreview::requested($request) ? ' '.WebsiteThemePreview::adminOrigin() : ''),
            "img-src 'self' data: blob:".$analyticsConnections.$placesImages,
            "object-src 'none'",
            "script-src 'self' 'nonce-{$nonce}'".$analyticsScripts.$placesScripts,
            "style-src 'self' 'nonce-{$nonce}' https://fonts.bunny.net".$placesStyles,
        ];
        if ($placesAllowed) {
            $directives[] = 'frame-src https://*.google.com';
            $directives[] = "worker-src 'self' blob:";
            // The official UI Kit sets style attributes inside its components.
            // Script execution and style elements still require the page nonce.
            $directives[] = "style-src-attr 'unsafe-inline'";
        }
        // The admin "Website design" page shows the public site in a frame for its live preview.
        if ($request->routeIs('website-design.edit') && ($websiteOrigin = WebsiteThemePreview::websiteOrigin()) !== null) {
            $directives[] = "frame-src 'self' ".$websiteOrigin;
        }

        if (config('security.csp.upgrade_insecure_requests')) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }
}
