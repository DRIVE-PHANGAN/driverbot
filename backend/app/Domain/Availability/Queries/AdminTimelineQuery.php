<?php

namespace App\Domain\Availability\Queries;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\CompletedBookingRange;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class AdminTimelineQuery
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{vehicles: Collection<int, Vehicle>, occupancies: Collection<int, VehicleOccupancy>, blockingOccupancies: Collection<int, VehicleOccupancy>, completedBookings: Collection<int, Booking>}
     */
    public function get(array $filters): array
    {
        $startsOn = (string) $filters['starts_on'];
        $endsOn = (string) $filters['ends_on'];
        $status = (string) ($filters['status'] ?? '');
        $vehicles = Vehicle::query()->whereNull('archived_at')->with('category');

        $this->applyVehicleFilters($vehicles, $filters);

        if ((bool) ($filters['available_only'] ?? false)) {
            $availableInRange = /** @param Builder<VehicleOccupancy> $query */
                fn (Builder $query) => $this->overlapping($query, $startsOn, $endsOn);
            $vehicles->whereDoesntHave('occupancies', $availableInRange);
        } elseif ($status === 'completed') {
            $completedInRange = /** @param Builder<Booking> $query */
                fn (Builder $query) => $this->completedInRange($query, $startsOn, $endsOn);
            $vehicles->whereHas('bookings', $completedInRange);
        } elseif ($status !== '') {
            $withMatchingStatus = /** @param Builder<VehicleOccupancy> $query */
                function (Builder $query) use ($startsOn, $endsOn, $status): void {
                    $this->overlapping($query, $startsOn, $endsOn, $status !== 'pending');
                    $this->withStatus($query, $status);
                };
            $vehicles->whereHas('occupancies', $withMatchingStatus);
        }

        $vehicleRows = $vehicles
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        if ($vehicleRows->isEmpty()) {
            return [
                'vehicles' => $vehicleRows,
                'occupancies' => collect(),
                'blockingOccupancies' => collect(),
                'completedBookings' => collect(),
            ];
        }

        $allInRange = /** @param Builder<VehicleOccupancy> $query */
            function (Builder $query) use ($startsOn, $endsOn): void {
                $this->overlapping($query, $startsOn, $endsOn, false);
            };
        $allOccupancies = VehicleOccupancy::query()
            ->whereIn('vehicle_id', $vehicleRows->pluck('id'))
            ->with('booking.customer')
            ->where($allInRange)
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get();
        $blockingOccupancies = $allOccupancies->filter(fn (VehicleOccupancy $occupancy): bool => (bool) $occupancy->blocks_availability)->values();
        $occupancyRows = $status === ''
            ? $allOccupancies
            : $allOccupancies
                ->filter(fn (VehicleOccupancy $occupancy): bool => $this->matchesStatus($occupancy, $status))
                ->values();

        $completedBookings = collect();
        if ($status === '' || $status === 'completed') {
            $history = Booking::query()->whereIn('vehicle_id', $vehicleRows->pluck('id'))->with(['customer', 'latestStatusHistory']);
            $this->completedInRange($history, $startsOn, $endsOn);
            $completedBookings = $history->orderBy('starts_on')->orderBy('id')->get()
                ->filter(fn (Booking $booking): bool => CompletedBookingRange::fromBooking($booking)->overlaps($startsOn, $endsOn))->values();
            if ($status === 'completed' && ! (bool) ($filters['available_only'] ?? false)) {
                $historyVehicles = $completedBookings->pluck('vehicle_id');
                $vehicleRows = $vehicleRows->filter(fn (Vehicle $vehicle): bool => $historyVehicles->contains($vehicle->id))->values();
                $blockingOccupancies = $blockingOccupancies->whereIn('vehicle_id', $vehicleRows->pluck('id'))->values();
            }
        }

        return [
            'vehicles' => $vehicleRows,
            'occupancies' => $occupancyRows,
            'blockingOccupancies' => $blockingOccupancies,
            'completedBookings' => $completedBookings,
        ];
    }

    /** @param Builder<Booking> $query */
    private function completedInRange(Builder $query, string $startsOn, string $endsOn): void
    {
        // Candidate lookup tolerates database/session date zones; the projection
        // applies the exact Bangkok, half-open historical bounds afterwards.
        $completionCandidateDate = CarbonImmutable::parse($startsOn)->subDay()->toDateString();
        $query->where('status', 'completed')->whereDate('starts_on', '<=', $endsOn)
            ->where(fn (Builder $query) => $query->whereDate('ends_on', '>=', $startsOn)
                ->orWhereDate('completed_at', '>=', $completionCandidateDate));
    }

    /**
     * @param  Builder<Vehicle>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyVehicleFilters(Builder $query, array $filters): void
    {
        if (is_string($filters['vehicle_type'] ?? null) && $filters['vehicle_type'] !== '') {
            $query->where('type', $filters['vehicle_type']);
        }

        if (is_numeric($filters['category_id'] ?? null)) {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if (is_numeric($filters['vehicle_id'] ?? null)) {
            $query->whereKey((int) $filters['vehicle_id']);
        }

        match ((string) ($filters['visibility'] ?? 'active')) {
            'visible' => $query->where('is_active', true)->where('is_visible_for_booking', true),
            'hidden' => $query->where('is_active', true)->where('is_visible_for_booking', false),
            'inactive' => $query->where('is_active', false),
            'all' => null,
            default => $query->where('is_active', true),
        };
    }

    /** @param Builder<VehicleOccupancy> $query */
    private function overlapping(Builder $query, string $startsOn, string $endsOn, bool $blockingOnly = true): void
    {
        if ($blockingOnly) {
            $query->where('blocks_availability', true);
        } else {
            $query->where(fn (Builder $query) => $query->where('blocks_availability', true)
                ->orWhereHas('booking', fn (Builder $booking) => $booking->where('status', 'pending')));
        }
        app(BookingAvailabilityService::class)->overlapping($query, RentalInterval::fromDates($startsOn, $endsOn));
    }

    /** @param Builder<VehicleOccupancy> $query */
    private function withStatus(Builder $query, string $status): void
    {
        if ($status === 'maintenance') {
            $query->where('type', OccupancyType::Maintenance->value);

            return;
        }

        $query
            ->where('type', OccupancyType::Booking->value)
            ->whereHas('booking', fn (Builder $query) => $query->where('status', $status));
    }

    private function matchesStatus(VehicleOccupancy $occupancy, string $status): bool
    {
        if ($status === 'maintenance') {
            return $occupancy->occupancyType() === OccupancyType::Maintenance;
        }

        $booking = $occupancy->booking;

        return $occupancy->occupancyType() === OccupancyType::Booking
            && $booking instanceof Booking
            && $booking->bookingStatus()->value === $status;
    }
}
