<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Website\WebsiteDesignPreview;
use App\Domain\Website\WebsiteTheme;
use App\Domain\Website\WebsiteThemePreview;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebsiteThemePreset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteDesignController extends Controller
{
    public function edit(WebsiteTheme $themes): Response
    {
        $locales = config('website.locales');
        $locale = is_array($locales) && $locales !== [] ? (string) $locales[0] : 'en';
        $pages = [];
        $paths = ['home' => '', 'terms' => '/policies/terms', 'contact' => '/policies/contact', 'scooters' => '/scooters', 'cars' => '/cars', 'guide' => '/island-guide'];
        if (config('website.enabled') === true && config('website.design') === 'v2') {
            $base = rtrim((string) config('website.url'), '/');
            foreach ($paths as $key => $path) {
                $pages[$key] = $base.'/'.$locale.$path.'?design-preview=1';
            }
        } elseif (WebsiteDesignPreview::available()) {
            // Visitors still see the classic look: each frame page goes through the signed
            // hidden-preview link, which switches only this admin's browser to the new design.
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
            'hiddenPreviewUrl' => WebsiteDesignPreview::link($locale),
            'hiddenPreviewHours' => WebsiteDesignPreview::HOURS,
        ]);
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
