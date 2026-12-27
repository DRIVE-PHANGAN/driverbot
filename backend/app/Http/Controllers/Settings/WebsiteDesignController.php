<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Website\PublicCatalog;
use App\Domain\Website\WebsiteDesignPreview;
use App\Domain\Website\WebsiteImages;
use App\Domain\Website\WebsiteTheme;
use App\Domain\Website\WebsiteThemePreview;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebsiteThemePreset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteDesignController extends Controller
{
    public function edit(WebsiteTheme $themes, WebsiteImages $images): Response
    {
        $locales = config('website.locales');
        $locale = is_array($locales) && $locales !== [] ? (string) $locales[0] : 'en';
        $pages = [];
        $paths = ['home' => '', 'terms' => '/policies/terms', 'contact' => '/policies/contact', 'scooters' => '/scooters', 'cars' => '/cars', 'guide' => '/island-guide'];
        // The vehicle page shows the availability calendar and the glass booking block.
        $catalog = app(PublicCatalog::class);
        $vehicle = $catalog->query()->orderBy('id')->first();
        if ($vehicle !== null) {
            $paths = [...array_slice($paths, 0, 5, true), 'vehicle' => '/vehicles/'.$catalog->slug($vehicle), 'guide' => '/island-guide'];
        }
        if (config('website.enabled') === true && config('website.design') === 'v2') {
            $base = rtrim((string) config('website.url'), '/');
            foreach ($paths as $key => $path) {
                $pages[$key] = $base.'/'.$locale.$path.'?design-preview=1';
            }
        } elseif (WebsiteDesignPreview::available() && WebsiteDesignPreview::adminSetsCookie()) {
            // Visitors still see the classic look. Opening this page switches only this admin's
            // browser to the new design (cookie for the shared domain), so the frame and the
            // button use plain public addresses that Nginx already lets through.
            Cookie::queue(WebsiteDesignPreview::cookie());
            foreach ($paths as $key => $path) {
                $pages[$key] = (string) WebsiteDesignPreview::directUrl('/'.$locale.$path.'?design-preview=1');
            }
            $pages = array_filter($pages);
            $hiddenPreviewUrl = WebsiteDesignPreview::directUrl('/'.$locale);
        } elseif (WebsiteDesignPreview::available()) {
            // Unrelated hosts: each frame page goes through the signed hidden-preview link.
            foreach ($paths as $key => $path) {
                $pages[$key] = (string) WebsiteDesignPreview::link($locale, '/'.$locale.$path, frame: true);
            }
            $pages = array_filter($pages);
        }

        return Inertia::render('website-design/Edit', [
            ...$themes->configuration(),
            'defaults' => WebsiteTheme::DEFAULTS,
            'builtInPresets' => collect(WebsiteTheme::PRESETS)->map(fn (array $theme, string $name): array => ['name' => $name, 'theme' => $theme])->values()->all(),
            'previewPages' => $pages,
            'previewOrigin' => $pages === [] ? null : WebsiteThemePreview::websiteOrigin(),
            'designEnabled' => config('website.design') === 'v2',
            'hiddenPreviewUrl' => $hiddenPreviewUrl ?? WebsiteDesignPreview::link($locale),
            'hiddenPreviewHours' => WebsiteDesignPreview::HOURS,
            'images' => $images->configuration(),
        ]);
    }

    /** "Exit preview" from the bar on the public site: forget the shared cookie, back to the site. */
    public function exitPreview(Request $request): RedirectResponse
    {
        $locales = (array) config('website.locales');
        $locale = in_array($request->query('locale'), $locales, true) ? (string) $request->query('locale') : (string) ($locales[0] ?? 'en');
        $target = rtrim((string) config('website.url'), '/');
        $response = $target === '' ? to_route('website-design.edit') : redirect()->away($target.'/'.$locale);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response->withCookie(WebsiteDesignPreview::forget());
    }

    public function update(Request $request, WebsiteTheme $themes): RedirectResponse
    {
        $data = $request->validate([...WebsiteTheme::rules(), 'revision' => ['required', 'integer', 'min:0']]);
        $themes->update($this->admin($request), $data['theme'], (int) $data['revision'], $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Website design saved.']);

        return to_route('website-design.edit');
    }

    public function storePreset(Request $request, WebsiteTheme $themes): RedirectResponse
    {
        $data = $request->validate([...WebsiteTheme::rules(), 'name' => ['required', 'string', 'max:40']]);
        $name = trim((string) preg_replace('/\s+/u', ' ', $data['name']));
        $themes->storePreset($this->admin($request), $name, $data['theme'], $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Preset saved.']);

        return to_route('website-design.edit');
    }

    public function destroyPreset(Request $request, WebsiteThemePreset $preset, WebsiteTheme $themes): RedirectResponse
    {
        $themes->deletePreset($this->admin($request), $preset, $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Preset deleted.']);

        return to_route('website-design.edit');
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        return $admin;
    }

    private function requestId(Request $request): ?string
    {
        $id = $request->attributes->get('request_id');

        return is_string($id) ? $id : null;
    }
}
