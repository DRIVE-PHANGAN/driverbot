<?php

namespace App\Http\Controllers\Vehicles;

use App\Domain\Shared\Services\AdminAuditService;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicles\StoreVehicleIconRequest;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class VehicleIconController extends Controller
{
    use HandlesAdminContext;

    public function store(
        StoreVehicleIconRequest $request,
        Vehicle $vehicle,
        VehicleIconService $icons,
        AdminAuditService $audit,
    ): RedirectResponse|JsonResponse {
        $file = $request->file('icon');
        abort_if($file === null, 422);

        DB::transaction(function () use ($request, $vehicle, $icons, $audit, $file): void {
            $old = $vehicle->getAttribute('icon_path');
            $path = $icons->store($vehicle, $file);
            $audit->record(
                $this->admin($request),
                $vehicle,
                'vehicle.icon_uploaded',
                $old === null ? null : ['icon_path' => $old],
                ['icon_path' => $path],
                $this->requestId($request),
                $request->ip(),
                $this->userAgent($request),
            );
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => ['icon_url' => $icons->url($vehicle->refresh())]]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Icon uploaded.']);

        return to_route('vehicles.edit', $this->fleetEditParameters($request, $vehicle));
    }

    public function destroy(
        Request $request,
        Vehicle $vehicle,
        VehicleIconService $icons,
        AdminAuditService $audit,
    ): RedirectResponse|JsonResponse {
        DB::transaction(function () use ($request, $vehicle, $icons, $audit): void {
            $old = $vehicle->getAttribute('icon_path');
            $icons->delete($vehicle);
            $audit->record(
                $this->admin($request),
                $vehicle,
                'vehicle.icon_deleted',
                $old === null ? null : ['icon_path' => $old],
                null,
                $this->requestId($request),
                $request->ip(),
                $this->userAgent($request),
            );
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => ['icon_url' => null]]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Icon deleted.']);

        return to_route('vehicles.edit', $this->fleetEditParameters($request, $vehicle));
    }
}
