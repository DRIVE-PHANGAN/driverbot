<?php

namespace App\Http\Controllers\Vehicles;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Domain\Vehicles\Services\VehicleMaintenanceService;
use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The operators' Fleet (capability maintain_fleet): every vehicle with its documents and service state,
 * and a page per vehicle to add service records and odometer readings. No catalog, prices or deleting.
 */
class FleetMaintenanceController extends Controller
{
    public function __construct(
        private readonly VehicleMaintenanceService $maintenance,
        private readonly VehicleIconService $icons,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $vehicles = Vehicle::query()
            ->whereNull('archived_at')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('inventory_code', "%{$search}%")
                ->orWhereLike('plate_number', "%{$search}%")
                ->orWhereLike('plate_number_th', "%{$search}%")
                ->orWhereLike('chassis_number', "%{$search}%")))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id')
            ->get();
        $summaries = $this->maintenance->summaries($vehicles->map(fn (Vehicle $vehicle): int => (int) $vehicle->id)->all());

        return Inertia::render('fleet-maintenance/Index', [
            'search' => $search,
            'vehicles' => $vehicles->map(fn (Vehicle $vehicle): array => [
                ...$this->vehicleValues($vehicle),
                'maintenance' => $summaries[(int) $vehicle->id] ?? null,
            ])->values()->all(),
        ]);
    }

    public function show(Request $request, Vehicle $vehicle, AdminCapabilityAuthorizer $authorizer): Response
    {
        $detail = $this->maintenance->detail($vehicle);
        // Operators see insurance and tax dates only; what they cost is the owner's (Finance).
        if (! $authorizer->allows($request->user()?->id, 'manage')) {
            $detail['coverages'] = array_map(
                fn (array $coverage): array => array_diff_key($coverage, ['cost_thb' => true]),
                $detail['coverages'],
            );
        }

        return Inertia::render('fleet-maintenance/Show', [
            'vehicle' => $this->vehicleValues($vehicle),
            'maintenance' => $detail,
        ]);
    }

    /** @return array<string, mixed> */
    private function vehicleValues(Vehicle $vehicle): array
    {
        return [
            'id' => (int) $vehicle->id,
            'name' => (string) $vehicle->name,
            'inventory_code' => $vehicle->inventory_code ?: null,
            'external_code' => (string) $vehicle->external_code,
            'year' => is_numeric($vehicle->year) ? (int) $vehicle->year : null,
            'plate_number' => $vehicle->plate_number ?: null,
            'plate_number_th' => $vehicle->plate_number_th ?: null,
            'chassis_number' => $vehicle->chassis_number ?: null,
            'engine_number' => $vehicle->engine_number ?: null,
            'is_active' => (bool) $vehicle->is_active,
            'icon_url' => $this->icons->url($vehicle),
        ];
    }
}
