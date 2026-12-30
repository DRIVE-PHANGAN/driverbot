<?php

namespace App\Http\Controllers\Vehicles;

use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Pricing\Presenters\PricingPresetPresenter;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingTemplateService;
use App\Domain\Shared\Services\AdminAuditService;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Domain\Vehicles\Exceptions\VehicleCatalogException;
use App\Domain\Vehicles\Presenters\AdminVehiclePresenter;
use App\Domain\Vehicles\Presenters\VehicleBookingsPresenter;
use App\Domain\Vehicles\Services\VehicleCatalogService;
use App\Domain\Vehicles\Services\VehicleMaintenanceService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicles\ListVehiclesRequest;
use App\Http\Requests\Vehicles\QuickUpdateVehicleRequest;
use App\Http\Requests\Vehicles\SaveVehicleRequest;
use App\Models\Category;
use App\Models\PricingPreset;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class VehicleController extends Controller
{
    use HandlesAdminContext;

    public function index(
        ListVehiclesRequest $request,
        AdminVehiclePresenter $presenter,
        VehicleMaintenanceService $maintenance,
    ): Response {
        $filters = $request->filters();
        $query = Vehicle::query()
            ->with(['category', 'photos'])
            ->withCount([
                'photos',
                'bookings',
                'unfinishedBookings',
                'occupancies',
                'priceTiers as active_price_tiers_count' => fn (Builder $query) => $query->where('is_active', true),
            ]);

        $this->applyFilters($query, $filters);

        $vehicles = $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) $filters['per_page'])
            ->withQueryString();
        $maintenanceSummaries = $maintenance->summaries(
            array_map(fn (Vehicle $vehicle): int => (int) $vehicle->id, $vehicles->items()),
        );
        $vehicles->through(fn (Vehicle $vehicle): array => [
            ...$presenter->listItem($vehicle),
            'maintenance' => $maintenanceSummaries[(int) $vehicle->id] ?? null,
        ]);

        return Inertia::render('vehicles/Index', [
            'vehicles' => $vehicles,
            'filters' => $filters,
            'summary' => [
                'total' => Vehicle::query()->count(),
                'archived' => Vehicle::query()->whereNotNull('archived_at')->count(),
                'active' => Vehicle::query()->where('is_active', true)->count(),
                'visible' => Vehicle::query()->where('is_visible_for_booking', true)->count(),
                'incomplete_pricing' => Vehicle::query()
                    ->has('priceTiers', '!=', 15, 'and', fn (Builder $query) => $query->where('is_active', true))
                    ->count(),
            ],
            'options' => [
                'types' => array_column(VehicleType::cases(), 'value'),
                'categories' => $this->categoryOptions(),
                'pricing_presets' => PricingPreset::query()
                    ->orderBy('sort_order')
                    ->orderBy('name')
                    ->get(['id', 'name', 'vehicle_type', 'version'])
                    ->map(fn (PricingPreset $preset): array => [
                        'id' => (int) $preset->id,
                        'name' => (string) $preset->name,
                        'vehicle_type' => $preset->getRawOriginal('vehicle_type'),
                        'version' => (int) $preset->version,
                    ])
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('vehicles/Create', [
            'types' => array_column(VehicleType::cases(), 'value'),
            'categories' => $this->categoryOptions(),
        ]);
    }

    public function store(
        SaveVehicleRequest $request,
        VehicleCatalogService $catalog,
        AdminAuditService $audit,
    ): RedirectResponse {
        try {
            $vehicle = DB::transaction(function () use ($request, $catalog, $audit): Vehicle {
                $vehicle = $catalog->createVehicle($request->validated());
                $audit->record(
                    $this->admin($request),
                    $vehicle,
                    'vehicle.created',
                    null,
                    $this->auditValues($vehicle),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );

                return $vehicle;
            });
        } catch (VehicleCatalogException $exception) {
            $this->throwCatalogValidation($exception);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Vehicle created. Add prices before publishing it.']);

        return to_route('vehicles.edit', $vehicle);
    }

    public function edit(
        Request $request,
        Vehicle $vehicle,
        AdminVehiclePresenter $presenter,
        PricingTemplateService $pricingTemplates,
        PricingPresetPresenter $pricingPresetPresenter,
        VehicleMaintenanceService $maintenance,
    ): Response {
        $vehicle->load(['category', 'photos', 'priceTiers.season', 'pricingPreset'])->loadCount([
            'photos',
            'bookings',
            'unfinishedBookings',
            'occupancies',
            'priceTiers as active_price_tiers_count' => fn (Builder $query) => $query->where('is_active', true),
        ]);

        return Inertia::render('vehicles/Edit', [
            'return_to' => $this->fleetReturnTo($request),
            'vehicle' => $presenter->detail($vehicle),
            'maintenance' => $maintenance->detail($vehicle),
            'bookings' => app(VehicleBookingsPresenter::class)->present($vehicle),
            'types' => array_column(VehicleType::cases(), 'value'),
            'categories' => $this->categoryOptions(),
            'pricing_templates' => $pricingTemplates->options($vehicle->type),
            'pricing_calendar_revision' => $this->pricingCalendarRevision(),
            'pricing_presets' => PricingPreset::query()
                ->with(['prices.season', 'vehicles:id,pricing_preset_id'])
                ->where(fn (Builder $query) => $query
                    ->whereNull('vehicle_type')
                    ->orWhere('vehicle_type', $vehicle->getRawOriginal('type')))
                ->orderBy('name')
                ->get()
                ->map(fn (PricingPreset $preset): array => $pricingPresetPresenter->present($preset))
                ->values()
                ->all(),
        ]);
    }

    public function update(
        SaveVehicleRequest $request,
        Vehicle $vehicle,
        VehicleCatalogService $catalog,
        AdminAuditService $audit,
    ): RedirectResponse {
        $oldValues = $this->auditValues($vehicle);

        try {
            DB::transaction(function () use ($request, $vehicle, $catalog, $audit, $oldValues): void {
                $updated = $catalog->updateVehicle($vehicle, $request->validated(), $this->requestId($request));
                $audit->record(
                    $this->admin($request),
                    $updated,
                    'vehicle.updated',
                    $oldValues,
                    $this->auditValues($updated),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );
            });
        } catch (VehicleCatalogException $exception) {
            $this->throwCatalogValidation($exception);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Vehicle saved.']);

        return to_route('vehicles.edit', $this->fleetEditParameters($request, $vehicle));
    }

    /**
     * Inline edit from the Fleet page: only the name and category change, every
     * other field is passed through unchanged so the usual catalog rules apply.
     */
    public function quickUpdate(
        QuickUpdateVehicleRequest $request,
        Vehicle $vehicle,
        VehicleCatalogService $catalog,
        AdminVehiclePresenter $presenter,
        AdminAuditService $audit,
    ): JsonResponse {
        $oldValues = $this->auditValues($vehicle);
        $attributes = [
            ...$oldValues,
            'type' => $vehicle->getRawOriginal('type'),
            ...$request->validated(),
        ];

        try {
            $updated = DB::transaction(function () use ($request, $vehicle, $catalog, $audit, $oldValues, $attributes): Vehicle {
                $updated = $catalog->updateVehicle($vehicle, $attributes, $this->requestId($request));
                $audit->record(
                    $this->admin($request),
                    $updated,
                    'vehicle.updated',
                    $oldValues,
                    $this->auditValues($updated),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );

                return $updated;
            });
        } catch (VehicleCatalogException $exception) {
            throw ValidationException::withMessages([
                match (true) {
                    str_starts_with($exception->errorCode, 'category_') => 'category_id',
                    $request->has('is_visible_for_booking') => 'is_visible_for_booking',
                    default => 'name',
                } => $exception->getMessage(),
            ]);
        }

        $updated->load(['category', 'photos']);

        return response()->json(['data' => $presenter->listItem($updated)]);
    }

    /**
     * @param  Builder<Vehicle>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if ($filters['tab'] === 'archive') {
            $query->whereNotNull('archived_at');
        } else {
            $query->whereNull('archived_at');
        }
        $search = trim((string) $filters['search']);

        if ($search !== '') {
            $query->where(fn (Builder $query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('external_code', "%{$search}%")
                ->orWhereLike('inventory_code', "%{$search}%")
                ->orWhereLike('plate_number', "%{$search}%")
                ->orWhereLike('plate_number_th', "%{$search}%")
                ->orWhereLike('chassis_number', "%{$search}%")
                ->orWhereLike('engine_number', "%{$search}%"));
        }

        if ($filters['type'] !== '') {
            $query->where('type', $filters['type']);
        }

        if (is_numeric($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if ($filters['state'] === 'active') {
            $query->where('is_active', true);
        } elseif ($filters['state'] === 'inactive') {
            $query->where('is_active', false);
        }

        if ($filters['visibility'] === 'visible') {
            $query->where('is_visible_for_booking', true);
        } elseif ($filters['visibility'] === 'hidden') {
            $query->where('is_visible_for_booking', false);
        }

        if ($filters['pricing'] === 'complete') {
            $query->whereHas('priceTiers', fn (Builder $query) => $query->where('is_active', true), '=', 15);
        } elseif ($filters['pricing'] === 'incomplete') {
            $query->has('priceTiers', '!=', 15, 'and', fn (Builder $query) => $query->where('is_active', true));
        }
    }

    /** @return list<array<string, mixed>> */
    private function categoryOptions(): array
    {
        $categories = Category::query()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $options = [];

        foreach ($categories as $category) {
            $options[] = [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'type' => $category->getRawOriginal('vehicle_type'),
                'is_active' => (bool) $category->is_active,
            ];
        }

        return $options;
    }

    /** @return array<string, mixed> */
    private function auditValues(Vehicle $vehicle): array
    {
        return $vehicle->only([
            'external_code',
            'type',
            'category_id',
            'name',
            'inventory_code',
            'year',
            'brand',
            'model',
            'engine_cc',
            'color',
            'abs',
            'seats',
            'transmission',
            'trim',
            'bags',
            'bluetooth',
            'rear_camera',
            'hybrid',
            'description',
            'description_ru',
            'description_ua',
            'characteristics_text',
            'emoji',
            'is_active',
            'is_visible_for_booking',
            'sort_order',
            'pricing_profile',
        ]);
    }

    private function throwCatalogValidation(VehicleCatalogException $exception): never
    {
        $field = match (true) {
            $exception->errorCode === 'pricing_preset_type_mismatch' => 'type',
            str_starts_with($exception->errorCode, 'category_') => 'category_id',
            default => 'is_visible_for_booking',
        };

        throw ValidationException::withMessages([$field => $exception->getMessage()]);
    }

    /** Pricing mutations on this page must echo the global calendar revision they were made against. */
    private function pricingCalendarRevision(): ?string
    {
        try {
            return app(PricingCalendarAuthority::class)->snapshot(false)['revision'];
        } catch (PricingCalendarException) {
            return null;
        }
    }
}
