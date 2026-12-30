<?php

namespace App\Domain\Vehicles\Presenters;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The Bookings tab of a vehicle in Fleet: whether it is free right now, what
 * comes next and its whole booking history.
 */
final class VehicleBookingsPresenter
{
    private const HISTORY_LIMIT = 100;

    /**
     * @return array{
     *     now: array{state: string, label: string|null, booking_public_id: string|null, until: string|null, next_starts_at: string|null},
     *     upcoming: list<array<string, mixed>>,
     *     history: list<array<string, mixed>>,
     *     history_total: int,
     *     counts: array{completed: int, cancelled: int, total_days: int}
     * }
     */
    public function present(Vehicle $vehicle): array
    {
        $now = CarbonImmutable::now();
        $occupancies = VehicleOccupancy::query()
            ->with('booking:id,public_id,status')
            ->where('vehicle_id', $vehicle->id)
            ->where('blocks_availability', true)
            ->where('ends_at', '>', $now)
            ->orderBy('starts_at')
            ->get();
        $current = $occupancies->first(fn (VehicleOccupancy $row): bool => $row->starts_at !== null && $row->starts_at->lte($now));
        $next = $occupancies->first(fn (VehicleOccupancy $row): bool => $row->starts_at !== null && $row->starts_at->gt($now));

        $bookings = Booking::query()
            ->with(['customer:id,name', 'latestPriceSnapshot'])
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get();
        $open = [BookingStatus::Process, BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active];
        $upcoming = array_values($bookings
            ->filter(fn (Booking $booking): bool => in_array($booking->bookingStatus(), $open, true))
            ->sortBy(fn (Booking $booking): string => $this->date($booking, 'starts_on').' '.($booking->getRawOriginal('pickup_time') ?? ''))
            ->map(fn (Booking $booking): array => $this->row($booking))
            ->all());
        $past = $bookings->reject(fn (Booking $booking): bool => in_array($booking->bookingStatus(), $open, true));
        $cancelled = [BookingStatus::Cancelled, BookingStatus::CancelledByClient, BookingStatus::CancelledUnavailable,
            BookingStatus::Expired, BookingStatus::NoShow];
        $completed = $past->filter(fn (Booking $booking): bool => $booking->bookingStatus() === BookingStatus::Completed);

        return [
            'now' => [
                'state' => $current === null ? 'free' : ($current->type === OccupancyType::Maintenance ? 'maintenance' : 'rented'),
                'label' => $current?->type === OccupancyType::Maintenance ? $current->label : null,
                'booking_public_id' => $current?->booking?->public_id,
                'until' => $this->moment($current?->ends_at),
                'next_starts_at' => $this->moment($next?->starts_at),
            ],
            'upcoming' => $upcoming,
            'history' => array_values($past->take(self::HISTORY_LIMIT)->map(fn (Booking $booking): array => $this->row($booking))->all()),
            'history_total' => $past->count(),
            'counts' => [
                'completed' => $completed->count(),
                'cancelled' => $past->filter(fn (Booking $booking): bool => in_array($booking->bookingStatus(), $cancelled, true))->count(),
                'total_days' => (int) $completed->sum(fn (Booking $booking): int => (int) ($booking->latestPriceSnapshot->total_days ?? 0)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function row(Booking $booking): array
    {
        $contact = trim((string) $booking->contact_name);
        $snapshot = $booking->latestPriceSnapshot;

        return [
            'public_id' => (string) $booking->public_id,
            'customer_name' => $contact !== '' ? $contact : $booking->customer?->name,
            'status' => (string) $booking->getRawOriginal('status'),
            'source' => (string) $booking->getRawOriginal('source'),
            'starts_on' => $this->date($booking, 'starts_on'),
            'ends_on' => $this->date($booking, 'ends_on'),
            'pickup_time' => $this->time($booking->getRawOriginal('pickup_time')),
            'return_time' => $this->time($booking->getRawOriginal('return_time')),
            'completed_at' => $this->moment($booking->completed_at),
            'total_days' => $snapshot === null ? null : (int) $snapshot->total_days,
            'final_total' => $snapshot === null ? null : (int) $snapshot->final_total,
            'currency' => $snapshot === null ? null : (string) $snapshot->currency,
        ];
    }

    private function date(Booking $booking, string $attribute): string
    {
        return substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 5) : null;
    }

    private function moment(?DateTimeInterface $value): ?string
    {
        return $value === null ? null : CarbonImmutable::instance($value)
            ->setTimezone((string) config('business.timezone'))->toIso8601String();
    }
}
