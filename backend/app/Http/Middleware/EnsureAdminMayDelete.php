<?php

namespace App\Http\Middleware;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every deletion in the admin area is a DELETE request, so one check here covers
 * the admin pages, the website editor and Fortify's own routes alike.
 */
class EnsureAdminMayDelete
{
    /** DELETE routes that only unlink or remove the administrator's own sign-in settings. */
    private const ALWAYS_ALLOWED = [
        'telegram.binding.destroy',
        'passkey.destroy',
        'trusted-devices.destroy',
        'trusted-devices.destroy-all',
        'vehicles.pricing-preset.detach',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->isMethod('DELETE')
            && $user instanceof User
            && ! $request->routeIs(...self::ALWAYS_ALLOWED)
            && ! app(AdminCapabilityAuthorizer::class)->allows($user->id, 'delete_records')) {
            abort(403, 'This administrator cannot delete records.');
        }

        return $next($request);
    }
}
