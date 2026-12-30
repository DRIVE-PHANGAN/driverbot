<?php

namespace App\Domain\Availability\Services;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;

class BookingAvailabilityService
{
    public function isAvailable(
        Vehicle $vehicle,
        string $startsOn,
        string $endsOn,
        ?int $excludeBookingId = null,
        ?string $pickupTime = null,
        ?string $returnTime = null,
    ): bool {
        try {
            $this->assertAvailable($vehicle, $startsOn, $endsOn, $excludeBookingId, $pickupTime, $returnTime);

            return true;
        } catch (BookingException $exception) {
            if ($exception->errorCode === 'vehicle_unavailable') {
                return false;
            }

            throw $exception;
        }
    }

    public function lockVehicle(int $vehicleId): Vehicle
    {
        $vehicle = Vehicle::query()->lockForUpdate()->find($vehicleId);

        if (! $vehicle instanceof Vehicle) {
            throw new BookingException('vehicle_not_found', 'Vehicle was not found.', 404, [
                'vehicle_id' => $vehicleId,
            ]);
        }

        return $vehicle;
    }

    public function assertAvailable(
        Vehicle $vehicle,
        string $startsOn,
        string $endsOn,
        ?int $excludeBookingId = null,
        ?string $pickupTime = null,
        ?string $returnTime = null,
    ): void {
        $interval = RentalInterval::fromDates($startsOn, $endsOn, $pickupTime, $returnTime);
        $query = VehicleOccupancy::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('blocks_availability', true);
        $this->overlapping($query, $interval);

        if ($excludeBookingId !== null) {
            $query->where(function ($query) use ($excludeBookingId): void {
                $query->whereNull('booking_id')->orWhere('booking_id', '!=', $excludeBookingId);
            });
        }

        if ($query->exists()) {
            throw $this->unavailable($vehicle, $startsOn, $endsOn);
        }
    }

    /**
     * What blocks the period, for the admin to see who is in the way: other
     * bookings (customer, status, exact times) and maintenance blocks.
     *
     * @return array<int, array<string, mixed>>
     */
    public function conflicts(
        Vehicle $vehicle,
        string $startsOn,
        string $endsOn,
        ?int $excludeBookingId = null,
        ?string $pickupTime = null,
        ?string $returnTime = null,
    ): array {
        $interval = RentalInterval::fromDates($startsOn, $endsOn, $pickupTime, $returnTime);
        $query = VehicleOccupancy::query()->with('booking.customer')
            ->where('vehicle_id', $vehicle->id)
            ->where('blocks_availability', true);
        $this->overlapping($query, $interval);
        if ($excludeBookingId !== null) {
            $query->where(function ($query) use ($excludeBookingId): void {
                $query->whereNull('booking_id')->orWhere('booking_id', '!=', $excludeBookingId);
            });
        }
        $timezone = (string) config('business.timezone');

        return $query->orderBy('starts_at')->limit(5)->get()->map(function (VehicleOccupancy $occupancy) use ($timezone): array {
            $booking = $occupancy->booking;
            $name = $booking instanceof Booking
                ? (trim((string) $booking->contact_name) !== '' ? (string) $booking->contact_name : (string) $booking->customer?->name)
                : null;

            return [
                'type' => $occupancy->type->value,
                'booking_public_id' => $booking?->public_id,
                'customer_name' => $name,
                'status' => $booking instanceof Booking ? (string) $booking->getRawOriginal('status') : null,
                'label' => $occupancy->label,
                'starts_at' => $occupancy->starts_at?->setTimezone($timezone)->format('Y-m-d H:i'),
                'ends_at' => $occupancy->ends_at?->setTimezone($timezone)->format('Y-m-d H:i'),
            ];
        })->values()->all();
    }

    /**
     * Shared physical-overlap predicate; endpoint dates are never both inclusive.
     *
     * @param  Builder<VehicleOccupancy>  $query
     * @return Builder<VehicleOccupancy>
     */
    public function overlapping(Builder $query, RentalInterval $interval): Builder
    {
        return $query->where('starts_at', '<', $interval->endsAt->utc()->format('Y-m-d H:i:sP'))
            ->where('ends_at', '>', $interval->startsAt->utc()->format('Y-m-d H:i:sP'));
    }

    /** Actual historical entries do not reserve today, but cannot rewrite a collision. */
    public function assertHistoricalAvailable(Vehicle $vehicle, RentalInterval $interval): void
    {
        $conflicts = $this->historicalConflicts($vehicle, $interval);
        if ($conflicts !== []) {
            $list = implode('; ', array_map(fn (array $row): string => trim(preg_replace('/\s+/', ' ', sprintf(
                '%s %s %s %s – %s',
                $row['booking_public_id'] !== null ? '#'.$row['booking_public_id'] : (string) ($row['label'] ?? $row['type']),
                (string) ($row['customer_name'] ?? ''),
                $row['status'] !== null ? '('.$row['status'].')' : '',
                (string) $row['starts_at'],
                (string) $row['ends_at'],
            )) ?? ''), $conflicts));

            throw new BookingException('historical_booking_conflict', 'The vehicle is taken at that time: '.$list.'. Set the pickup time after that return, or change that booking first.', 409, ['vehicle_id' => $vehicle->id, 'conflicts' => $conflicts]);
        }
    }

    /**
     * What physically holds the vehicle during a past interval: blocking
     * occupancies plus approved, active and completed rentals. A completed
     * rental holds the vehicle only until it actually came back.
     *
     * @return list<array<string, mixed>>
     */
    public function historicalConflicts(Vehicle $vehicle, RentalInterval $interval, ?int $excludeBookingId = null): array
    {
        $timezone = (string) config('business.timezone');
        $rows = [];
        $seen = [];
        $query = VehicleOccupancy::query()->with('booking.customer')->where('vehicle_id', $vehicle->id)->where('blocks_availability', true);
        foreach ($this->overlapping($query, $interval)->orderBy('starts_at')->limit(5)->get() as $occupancy) {
            $booking = $occupancy->booking;
            if ($booking instanceof Booking) {
                if ($booking->id === $excludeBookingId) {
                    continue;
                }
                $seen[$booking->id] = true;
            }
            $rows[] = $this->conflictRow($occupancy->type->value, $booking, $occupancy->label, $occupancy->starts_at, $occupancy->ends_at, $timezone);
        }
        Booking::query()->with('customer')->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [BookingStatus::Approved->value, BookingStatus::Active->value, BookingStatus::Completed->value])
            ->when($excludeBookingId !== null, fn ($query) => $query->whereKeyNot($excludeBookingId))
            ->orderBy('id')->chunkById(200, function ($bookings) use ($interval, &$rows, $seen, $timezone): bool {
                foreach ($bookings as $booking) {
                    if (isset($seen[$booking->id])) {
                        continue;
                    }
                    $other = $this->returnedInterval($booking);
                    if ($other->overlaps($interval)) {
                        $rows[] = $this->conflictRow('booking', $booking, null, $other->startsAt, $other->endsAt, $timezone);
                        if (count($rows) >= 5) {
                            return false;
                        }
                    }
                }

                return true;
            });

        return array_slice($rows, 0, 5);
    }

    /** A completed rental ends when the bike came back, even when that was before the planned end. */
    private function returnedInterval(Booking $booking): RentalInterval
    {
        $interval = $this->bookingInterval($booking);
        if ($booking->bookingStatus() === BookingStatus::Completed && $booking->completed_at !== null) {
            $returned = CarbonImmutable::instance($booking->completed_at);
            if ($returned->gt($interval->startsAt) && $returned->lt($interval->endsAt)) {
                return new RentalInterval($interval->startsAt, $returned, 'exact');
            }
        }

        return $interval;
    }

    /** @return array<string, mixed> */
    private function conflictRow(string $type, ?Booking $booking, ?string $label, ?DateTimeInterface $startsAt, ?DateTimeInterface $endsAt, string $timezone): array
    {
        $name = $booking instanceof Booking
            ? (trim((string) $booking->contact_name) !== '' ? (string) $booking->contact_name : (string) $booking->customer?->name)
            : null;

        return [
            'type' => $type,
            'booking_public_id' => $booking?->public_id,
            'customer_name' => $name,
            'status' => $booking instanceof Booking ? (string) $booking->getRawOriginal('status') : null,
            'label' => $label,
            'starts_at' => $startsAt !== null ? CarbonImmutable::instance($startsAt)->setTimezone($timezone)->format('Y-m-d H:i') : null,
            'ends_at' => $endsAt !== null ? CarbonImmutable::instance($endsAt)->setTimezone($timezone)->format('Y-m-d H:i') : null,
        ];
    }

    public function bookingInterval(Booking $booking, bool $useActualCompletion = true): RentalInterval
    {
        $interval = RentalInterval::fromDates(
            $this->bookingDate($booking, 'starts_on'), $this->bookingDate($booking, 'ends_on'),
            $booking->getRawOriginal('pickup_time'), $booking->getRawOriginal('return_time'),
        );
        // A real completion action establishes the return even when the rental
        // was originally entered as already active historical data.
        if ($useActualCompletion && $booking->bookingStatus() === BookingStatus::Completed
            && $interval->precision === 'exact' && $booking->completed_at !== null) {
            $history = $booking->relationLoaded('latestStatusHistory')
                ? $booking->latestStatusHistory : $booking->statusHistory()->reorder('id', 'desc')->first();
            if ($history?->from_status === BookingStatus::Active && $history->to_status === BookingStatus::Completed
                && $history->getRawOriginal('actor_type') === 'admin' && $history->actor_admin_id !== null) {
                $completedAt = CarbonImmutable::instance($booking->completed_at);
                if ($completedAt->gt($interval->startsAt)) {
                    return new RentalInterval($interval->startsAt, $completedAt, 'exact');
                }
            }
        }

        return $interval;
    }

    public function syncBookingOccupancy(Booking $booking): ?VehicleOccupancy
    {
        if (! $booking->blocksAvailability() && $booking->bookingStatus() !== BookingStatus::Pending) {
            $booking->occupancy()->delete();

            return null;
        }

        return $booking->occupancy()->updateOrCreate([], [
            'vehicle_id' => $booking->vehicle_id,
            'type' => OccupancyType::Booking,
            'starts_on' => $this->bookingDate($booking, 'starts_on'),
            'ends_on' => $this->bookingDate($booking, 'ends_on'),
            'blocks_availability' => $booking->blocksAvailability(),
            'label' => null,
            'created_by_admin_id' => $booking->created_by_admin_id,
            'metadata' => null,
        ]);
    }

    public function rethrowAsBookingConflict(QueryException $exception, int $vehicleId, string $startsOn, string $endsOn): never
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        if ($sqlState === '23P01' || str_contains($exception->getMessage(), 'vehicle_occupancies_no_overlap')) {
            $vehicle = new Vehicle;
            $vehicle->id = $vehicleId;

            throw $this->unavailable($vehicle, $startsOn, $endsOn);
        }

        throw $exception;
    }

    private function unavailable(Vehicle $vehicle, string $startsOn, string $endsOn): BookingException
    {
        return new BookingException('vehicle_unavailable', 'Vehicle is unavailable for the selected dates.', 409, [
            'vehicle_id' => $vehicle->id,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
        ]);
    }

    private function bookingDate(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }
}
