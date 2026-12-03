<?php

namespace App\Http\Middleware;

use App\Domain\Website\WebsitePreviewAdminProfile;
use App\Domain\Website\WebsitePreviewGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class WebsitePreviewAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('website.preview.enabled')) {
            return $next($request);
        }
        $path = $request->getPathInfo();
        $profile = app(WebsitePreviewAdminProfile::class);
        $adminSurface = $profile->enabled() && $request->getHost() === WebsitePreviewAdminProfile::ADMIN_HOST;
        $reference = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
        $publicPath = preg_match('~^/(?:en|ru|uk)(?:/(?:cars|scooters|how-it-works|island-guide|vehicles/[0-9]+-[a-z0-9-]+|vehicles/[0-9]+/(?:quote|availability)|book/[0-9]+|requests/'.$reference.'(?:/cancel)?|policies/(?:terms|privacy|contact)|policies/contact/prepare))?/?$~D', $path)
            || in_array($path, ['/', '/robots.txt', '/sitemap.xml'], true)
            || preg_match('~^/website-media/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}/(?:card|card_2x|detail)/[a-f0-9]{64}\.webp$~D', $path);
        $allowedMethod = in_array($request->method(), ['GET', 'HEAD'], true)
            || ($request->isMethod('POST') && preg_match('~^/(?:en|ru|uk)/(?:book/[0-9]+|policies/contact/prepare|requests/'.$reference.'/cancel)$~D', $path));
        $reviewPermit = $request->isMethod('POST') && preg_match('~^/(?:en|ru|uk)/reviews/permit$~D', $path);
        $publicPath = $publicPath || $reviewPermit;
        $allowedMethod = $allowedMethod || $reviewPermit;
        if (config('customer_auth.enabled')) {
            $customerPath = preg_match('~^/(?:en|ru|uk)/(?:auth/(?:google|telegram)(?:/callback)?|account(?:/login|/logout|/link/(?:google|telegram)|/claim/[a-f0-9-]{36}|/sessions/revoke)?)$~D', $path);
            $publicPath = $publicPath || $customerPath;
            $allowedMethod = $allowedMethod || ($request->isMethod('POST') && $customerPath);
        }
        // Public preview is an explicit server setting, never a client header or
        // a fabricated REMOTE_USER. Session ownership still protects requests.
        $accessAllowed = config('website.preview.public_access') === true
            || $request->server('REMOTE_USER') === config('website.preview.auth_user');
        $publicSurface = $request->getHost() === config('website.preview.host') && $publicPath && $allowedMethod && $accessAllowed;
        abort_unless($publicSurface || ($adminSurface && $profile->allowsAdminPath($path, $request->method())), 404);
        try {
            app(WebsitePreviewGuard::class)->verifyRuntime();
        } catch (Throwable) {
            abort(503, 'Preview is unavailable.');
        }
        if (! $adminSurface && $path === '/') {
            return redirect('/en');
        }

        return $next($request);
    }
}
