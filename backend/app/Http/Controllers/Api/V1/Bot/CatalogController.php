<?php

namespace App\Http\Controllers\Api\V1\Bot;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Integrations\Bot\Exceptions\BotApiException;
use App\Domain\Integrations\Bot\Presenters\BotApiPresenter;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Website\PublicAvailability;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Bot\AvailableBotVehiclesRequest;
use App\Http\Requests\Api\V1\Bot\ListBotVehiclesRequest;
use App\Http\Requests\Api\V1\Bot\VehicleAvailabilityRequest;
use App\Http\Responses\BotApiResponse;
use App\Models\Category;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function categories(Request $request, BotApiPresenter $presenter): JsonResponse
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->whereHas('vehicles', fn (Builder $query) => $query
                ->whereNull('archived_at')
                ->where('is_active', true)
                ->where('is_visible_for_booking', true))
            ->withCount(['vehicles as vehicles_count' => fn (Builder $query) => $query
                ->whereNull('archived_at')
                ->where('is_active', true)
                ->where('is_visible_for_booking', true)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $category): array => $presenter->category($category))
            ->values()
            ->all();

        return BotApiResponse::success($request, $categories);
    }

    public function vehicles(ListBotVehiclesRequest $request, BotApiPresenter $presenter): JsonResponse
    {
        $query = $this->vehicleQuery();
        $this->filters($query, $request->validated());

        return BotApiResponse::success($request, $query->get()
            ->map(fn (Vehicle $vehicle): array => $presenter->vehicle($vehicle))
            ->values()
            ->all());
    }

    public function available(AvailableBotVehiclesRequest $request, BotApiPresenter $presenter): JsonResponse
    {
        $data = $request->validated();
        $query = $this->vehicleQuery();
        $this->filters($query, $data);
        $provisional = ($data['quote_mode'] ?? 'final') === 'provisional';
        $pickup = $provisional ? '12:00' : $data['pickup_time'];
        $return = $provisional ? '12:00' : $data['return_time'];
        $vehicles = $query->get()->filter(function (Vehicle $vehicle) use ($data, $provisional, $pickup, $return): bool {
            try {
                app(CustomerRentalPolicy::class)->assertAllowed($vehicle, RentalPeriod::fromStrings($data['start_date'], $data['end_date']), $pickup, $return);
            } catch (BookingException) {
                return false;
            }
            if (! $provisional) {
                return app(BookingAvailabilityService::class)->isAvailable($vehicle, $data['start_date'], $data['end_date'], pickupTime: $pickup, returnTime: $return);
            }
            // A noon preview must not discard a vehicle whose same-day return permits later pickup.
            $calendar = app(PublicAvailability::class)->calendar($vehicle, $data['start_date'], $data['start_date'], includeSeasons: false);
            if ($calendar['day_availability'][0]['state'] === 'busy') {
                return false;
            }
            $interior = new RentalInterval(CarbonImmutable::parse($data['start_date'], 'Asia/Bangkok')->addDay()->startOfDay(),
                CarbonImmutable::parse($data['end_date'], 'Asia/Bangkok')->startOfDay(), 'exact');

            return ! app(BookingAvailabilityService::class)->overlapping($vehicle->occupancies()->getQuery()->where('blocks_availability', true), $interior)->exists();
        });

        return BotApiResponse::success($request, $vehicles
            ->map(fn (Vehicle $vehicle): array => $presenter->vehicle($vehicle))
            ->values()
            ->all(), meta: ['provisional_times' => $provisional, 'pickup_time' => $pickup, 'return_time' => $return, 'interval_semantics' => 'half_open']);
    }

    public function show(Request $request, int $vehicle, BotApiPresenter $presenter): JsonResponse
    {
        $model = $this->vehicleQuery()->find($vehicle);

        if (! $model instanceof Vehicle) {
            throw new BotApiException('vehicle_not_found', 'Vehicle was not found.', 404);
        }

        return BotApiResponse::success($request, $presenter->vehicle($model));
    }

    public function availability(VehicleAvailabilityRequest $request, int $vehicle): JsonResponse
    {
        $model = $this->vehicleQuery()->find($vehicle);

        if (! $model instanceof Vehicle) {
            throw new BotApiException('vehicle_not_found', 'Vehicle was not found.', 404);
        }

        $data = $request->validated();
        $provisional = ($data['quote_mode'] ?? 'final') === 'provisional';
        $pickup = $provisional ? '12:00' : $data['pickup_time'];
        $return = $provisional ? '12:00' : $data['return_time'];
        $calendar = app(PublicAvailability::class)->calendar($model, $data['start_date'], $data['end_date'],
            $data['selected_starts_on'] ?? null, $pickup, $return, false);
        $unavailableDates = array_column(array_filter($calendar['day_availability'], fn (array $day): bool => $day['state'] === 'busy'), 'date');
        $positive = $data['end_date'].' '.$return > $data['start_date'].' '.$pickup;

        return BotApiResponse::success($request, [
            'vehicle_id' => $model->id,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'available' => $positive && app(BookingAvailabilityService::class)->isAvailable($model, $data['start_date'], $data['end_date'], pickupTime: $pickup, returnTime: $return),
            'unavailable_dates' => $unavailableDates,
            'provisional_times' => $provisional, 'pickup_time' => $pickup, 'return_time' => $return,
            'interval_semantics' => 'half_open', 'day_availability' => $calendar['day_availability'],
            'selected_starts_on' => $calendar['selected_starts_on'],
        ]);
    }

    /** @return Builder<Vehicle> */
    private function vehicleQuery(): Builder
    {
        return Vehicle::query()
            ->whereNull('archived_at')
            ->where('is_active', true)
            ->where('is_visible_for_booking', true)
            ->with([
                'category' => function (Relation $relation): void {
                    $relation->getQuery()->withCount([
                        'vehicles' => fn (Builder $query) => $query
                            ->where('is_active', true)
                            ->where('is_visible_for_booking', true),
                    ]);
                },
                'photos',
            ])
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * @param  Builder<Vehicle>  $query
     * @param  array<string, mixed>  $filters
     */
    private function filters(Builder $query, array $filters): void
    {
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }

        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }
    }
}
