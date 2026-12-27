<?php

namespace App\Http\Middleware;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireAdminCapability
{
    public function handle(Request $request, Closure $next): Response
    {
        $authorizer = app(AdminCapabilityAuthorizer::class);
        if ($request->routeIs('dashboard') && ! $authorizer->allows($request->user()?->id, 'manage')
            && $authorizer->allows($request->user()?->id, 'review_bookings')) {
            return redirect()->route('bookings.index');
        }
        $capability = $request->routeIs('bookings.index', 'bookings.show', 'timeline.bookings.show')
            ? 'review_bookings' : 'manage';
        if ($request->routeIs('bookings.create', 'bookings.store', 'bookings.customers.search')) {
            $capability = 'create_bookings';
        }
        // Operators may read the schedule; maintenance blocks stay behind 'manage'.
        if ($request->routeIs('timeline.index')) {
            $capability = 'view_timeline';
        }
        // Operators keep the service log and mileage; documents, catalog and deleting stay behind 'manage'.
        if ($request->routeIs('fleet-maintenance.*', 'vehicles.maintenance.store', 'vehicles.maintenance.update', 'vehicles.mileage.store', 'vehicles.mileage.update')) {
            $capability = 'maintain_fleet';
        }
        if ($request->routeIs('finance.*')) {
            $capability = 'view_finance';
        }
        if ($request->routeIs('bookings.quote')) {
            $capability = 'quote_for_admin';
        }
        if ($request->routeIs('bookings.complete')) {
            $capability = 'complete_rentals';
        }
        if ($request->routeIs('bookings.extension-quote', 'bookings.extensions.store')) {
            $capability = 'extend_bookings';
        }
        if ($request->routeIs('profile.edit', 'profile.update', 'security.edit', 'user-password.update', 'appearance.edit', 'telegram.edit', 'telegram.binding-code.store', 'telegram.binding.destroy', 'telegram.test', 'display-preferences.update')
            || $request->path() === 'settings') {
            $capability = 'self_security';
        }
        abort_unless($authorizer->allows($request->user()?->id, $capability), 403);

        return $next($request);
    }
}
