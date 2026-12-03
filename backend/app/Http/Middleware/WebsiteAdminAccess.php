<?php

namespace App\Http\Middleware;

use App\Domain\Website\Content\WebsiteContentAuthorizer;
use App\Domain\Website\Content\WebsitePageSchema;
use App\Domain\Website\WebsitePreviewAdminProfile;
use App\Domain\Website\WebsitePreviewGuard;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class WebsiteAdminAccess
{
    public static function validationEditor(Request $request): string
    {
        $vehicle = $request->route('vehicle');
        if ($vehicle === null && $request->routeIs('admin.website.media.destroy')) {
            $vehicle = $request->input('vehicle_id');
        }
        if ((is_string($vehicle) && ctype_digit($vehicle) && (int) $vehicle > 0) || (is_int($vehicle) && $vehicle > 0)) {
            return route('admin.website.cards.edit', ['vehicle' => $vehicle]);
        }
        $key = $request->route('key');
        if (is_string($key) && in_array($key, WebsitePageSchema::KEYS, true)) {
            return route('admin.website.pages.edit', ['key' => $key]);
        }

        return $request->routeIs('admin.website.settings.*') ? route('admin.website.settings.edit') : route('admin.website.cards.index');
    }

    /** The same host/config boundary controls endpoint access and CMS navigation. */
    public static function allowsHost(Request $request): bool
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);
        $preview = config('website.preview.enabled');
        $previewAdmin = app(WebsitePreviewAdminProfile::class)->enabled()
            && $request->getHost() === WebsitePreviewAdminProfile::ADMIN_HOST;

        return config('website.cms.admin_enabled') === true && (! $preview || $previewAdmin)
            && is_string($host) && strcasecmp($request->getHost(), $host) === 0;
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::allowsHost($request), 404);
        $preview = config('website.preview.enabled');
        if ($preview) {
            app(WebsitePreviewGuard::class)->verifyRuntime();
        }
        $actor = $request->user();
        if (! $actor instanceof User) {
            return redirect()->route('login');
        }
        app(WebsiteContentAuthorizer::class)->authorize($actor);

        return $next($request);
    }
}
