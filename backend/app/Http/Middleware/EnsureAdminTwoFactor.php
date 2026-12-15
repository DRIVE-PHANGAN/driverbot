<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accounts marked requires_two_factor see only the security page until they
 * have confirmed an authenticator app.
 */
class EnsureAdminTwoFactor
{
    /** What the administrator needs to set up two-factor authentication or leave. */
    private const SETUP_ROUTES = [
        'security.edit',
        'two-factor.*',
        'password.confirm*',
        'user-password.update',
        'logout',
        'verification.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User
            || ! $user->requires_two_factor
            || $user->two_factor_confirmed_at !== null
            || $request->routeIs(...self::SETUP_ROUTES)
            || ! $this->isSignedInArea($request)) {
            return $next($request);
        }

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            return redirect()->route('security.edit')
                ->with('status', 'Turn on two-factor authentication to open the admin area.');
        }

        abort(403, 'Two-factor authentication must be turned on first.');
    }

    private function isSignedInArea(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:'))) {
                return true;
            }
        }

        return false;
    }
}
