<?php

namespace App\Http\Middleware;

use App\Domain\Website\WebsiteDesignPreview;
use App\Domain\Website\WebsiteSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WebsiteAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('website.enabled'), 404);
        if ($domain = config('website.domain')) {
            abort_unless(strcasecmp($request->getHost(), $domain) === 0, 404);
        }
        if ($locale = $request->route('locale')) {
            abort_unless(in_array($locale, config('website.locales'), true), 404);
            app()->setLocale($locale);
        }
        // Capture before StartSession ages flash data on its way out. Global
        // response headers must still treat this rendered form as private.
        $contactValidation = $request->routeIs('website.policy') && $request->route('policy') === 'contact'
            && $request->hasSession() && ($request->session()->has('_old_input') || $request->session()->has('errors'));
        $request->attributes->set('website_contact_private', $contactValidation);
        // An admin's hidden look at the new design; visitors keep the classic one.
        $designPreview = WebsiteDesignPreview::apply($request);
        $response = $next($request);
        if ($designPreview) {
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($request->routeIs('website.reviews.permit')
            || ($request->routeIs('website.home') && config('website.places_reviews.cards_enabled') === true)) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }
        if (! WebsiteSettings::indexable()
            || $contactValidation || $request->query() !== [] || $request->routeIs('website.booking*', 'website.status', 'website.offer*', 'website.quote', 'website.availability', 'website.contact.prepare')) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }
        if ($contactValidation || $request->routeIs('website.booking*', 'website.status', 'website.offer*', 'website.quote', 'website.availability', 'website.contact.prepare')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
