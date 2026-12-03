<?php

namespace App\Http\Middleware;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\CustomerAuth\Services\CustomerSessionHandler;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Runs after Laravel cookie verification, before StartSession. */
class SelectCustomerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('customer_auth.enabled')) {
            return $next($request);
        }
        $context = app(CustomerAuthContext::class);
        if (! $request->routeIs('website.*')) {
            $websiteHost = parse_url((string) config('website.url'), PHP_URL_HOST);
            $adminHost = parse_url((string) config('app.url'), PHP_URL_HOST);
            $isCustomerHost = is_string($websiteHost) && is_string($adminHost) && strcasecmp($websiteHost, $adminHost) !== 0
                && strcasecmp($request->getHost(), $websiteHost) === 0;
            if ($request->getPathInfo() === '/' && $request->isMethod('GET') && $isCustomerHost) {
                return redirect('/en');
            }
            abort_if($isCustomerHost, 404);

            // Persistent containers must reload the admin cookie, not retain a
            // principal/payload from a preceding request to either surface.
            $store = app(SessionManager::class)->driver();
            if ($store instanceof Store) {
                $store->flush();
                $store->setExists(false);
            }
            Auth::forgetGuards();

            return $next($request);
        }
        $context->assertWebsite($request);
        $keys = ['driver', 'cookie', 'domain', 'path', 'secure', 'http_only', 'same_site', 'partitioned'];
        $previous = [];
        foreach ($keys as $key) {
            $previous['session.'.$key] = config('session.'.$key);
        }
        $defaultGuard = Auth::getDefaultDriver();
        if (! in_array($previous['session.driver'], ['database', 'file', 'redis', 'memcached', 'array'], true)) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
        $manager = app(SessionManager::class);
        $originalSessionStore = app('session.store');
        $adminStore = $manager->driver();
        if (! $adminStore instanceof Store) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
        if (! is_string($request->cookies->get((string) config('customer_auth.cookie')))) {
            $legacyId = $request->cookies->get((string) $previous['session.cookie']);
            if (is_string($legacyId) && preg_match('/^[a-zA-Z0-9]{40}$/D', $legacyId) === 1) {
                $legacy = clone $adminStore;
                $legacy->setHandler(clone $adminStore->getHandler());
                $legacy->flush();
                $legacy->setId($legacyId);
                $legacy->start();
                $owner = $legacy->get('website_owner');
                if (is_string($owner) && $owner !== '' && strlen($owner) <= 255) {
                    // Only guest ownership crosses the cookie cutover. Never copy
                    // admin login, CSRF token or password-confirmation state.
                    $request->attributes->set('legacy_website_owner', $owner);
                }
            }
        }
        $manager->extend('customer_isolated', fn () => new CustomerSessionHandler(clone $adminStore->getHandler()));
        $customerStore = $manager->driver('customer_isolated');
        if (! $customerStore instanceof Store) {
            throw new CustomerAuthException('customer_auth_unavailable', 503);
        }
        $customerStore->flush();
        $customerStore->setId(null);
        $customerStore->setName((string) config('customer_auth.cookie'));
        config(['session.driver' => 'customer_isolated', 'session.cookie' => config('customer_auth.cookie'),
            'session.domain' => null, 'session.path' => '/', 'session.secure' => true,
            'session.http_only' => true, 'session.same_site' => 'lax', 'session.partitioned' => false]);
        app()->instance('session.store', $customerStore);
        Auth::forgetGuards();
        Auth::shouldUse('customer_web');
        try {
            return $next($request);
        } finally {
            config($previous);
            app()->instance('session.store', $originalSessionStore);
            Auth::forgetGuards();
            Auth::shouldUse($defaultGuard);
        }
    }
}
