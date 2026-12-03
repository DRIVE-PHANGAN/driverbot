<?php

namespace App\Domain\Website;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WebsiteAnalytics
{
    /**
     * Public configuration only. Visitor consent is a separate browser contract;
     * neither an environment flag nor a CMS value can grant it.
     *
     * @return array{measurement_id:string,page_location:string,page_title:string}|null
     */
    public function configuration(Request $request): ?array
    {
        $id = config('website_analytics.measurement_id');
        if (config('website_analytics.enabled') !== true || config('website_analytics.stream_reviewed') !== true
            || ! is_string($id) || preg_match('/^G-[A-Z0-9]{4,20}$/D', $id) !== 1
            || ! config('website.enabled') || ! WebsiteSettings::indexable()
            || config('website.preview.enabled') || config('website.block_outbound')
            || ! $request->isMethod('GET') || $request->query() !== []
            || $request->getSchemeAndHttpHost() !== WebsiteSettings::origin()
            || Auth::guard('web')->check()) {
            return null;
        }
        $locale = $request->route('locale');
        if (! in_array($locale, ['en', 'ru', 'uk'], true)) {
            return null;
        }
        $page = match ($request->route()?->getName()) {
            'website.home' => 'home',
            'website.how-it-works' => 'how-it-works',
            'website.island-guide' => 'island-guide',
            'website.catalog' => in_array($request->route('catalog'), ['cars', 'scooters'], true) ? $request->route('catalog') : null,
            'website.vehicle' => 'vehicles',
            // Contact can contain restored form input after validation. Keep the
            // whole contact workflow outside analytics, including its GET page.
            'website.policy' => in_array($request->route('policy'), ['terms', 'privacy'], true) ? $request->route('policy') : null,
            default => null,
        };
        if ($page === null) {
            return null;
        }

        return [
            'measurement_id' => $id,
            // No actual vehicle slug, request path, query, fragment or CMS title.
            'page_location' => WebsiteSettings::origin().'/'.$locale.($page === 'home' ? '' : '/'.$page),
            'page_title' => 'Drive Phangan - '.$page,
        ];
    }
}
