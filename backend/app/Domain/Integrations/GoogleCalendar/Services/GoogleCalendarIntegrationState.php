<?php

namespace App\Domain\Integrations\GoogleCalendar\Services;

use App\Models\Booking;
use Illuminate\Database\Eloquent\Builder;

class GoogleCalendarIntegrationState
{
    public function enabled(): bool
    {
        return (bool) config('google_calendar.enabled', false);
    }

    /**
     * Safe codes only; credentials and actual calendar IDs are never diagnostics.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        if (! $this->enabled()) {
            return ['integration_disabled'];
        }
        $problems = [];
        $driver = config('google_calendar.driver');
        if (! in_array($driver, ['google', 'local'], true) || ($driver === 'local' && app()->isProduction())) {
            $problems[] = 'driver_not_enabled';
        }
        if ($this->bookingScope() === null) {
            $problems[] = 'booking_scope_invalid';
        }
        foreach (['pickup', 'return'] as $type) {
            if (! is_string(config('google_calendar.calendars.'.$type)) || trim(config('google_calendar.calendars.'.$type)) === '') {
                $problems[] = $type.'_calendar_id_not_configured';
            }
        }

        return $problems;
    }

    public function canProcess(): bool
    {
        return $this->problems() === [];
    }

    public function includesBooking(Booking $booking): bool
    {
        $scope = $this->bookingScope();
        if ($scope === null) {
            return false;
        }
        $id = (int) $booking->getKey();

        return $scope['first'] === null || $id >= $scope['first'] || in_array($id, $scope['include'], true);
    }

    /** @param Builder<Booking> $query */
    public function restrictBookings(Builder $query): void
    {
        $scope = $this->bookingScope();
        if ($scope === null) {
            $query->whereRaw('1 = 0');
        } elseif ($scope['first'] !== null) {
            $query->where(fn (Builder $bookings) => $bookings
                ->where('bookings.id', '>=', $scope['first'])
                ->orWhereIn('bookings.id', $scope['include']));
        }
    }

    /** @return array{first: int|null, include: list<int>}|null */
    private function bookingScope(): ?array
    {
        $first = config('google_calendar.first_booking_id');
        $include = config('google_calendar.include_booking_ids');
        if ($first === null || $first === '') {
            return $include === null || $include === '' ? ['first' => null, 'include' => []] : null;
        }
        $firstId = $this->parseBookingId($first);
        if ($firstId === null || ($include !== null && ! is_string($include))) {
            return null;
        }
        $includedIds = [];
        foreach ($include === null || $include === '' ? [] : explode(',', $include) as $value) {
            $id = $this->parseBookingId($value);
            if ($id === null || $id >= $firstId || in_array($id, $includedIds, true)) {
                return null;
            }
            $includedIds[] = $id;
        }

        return ['first' => $firstId, 'include' => $includedIds];
    }

    private function parseBookingId(mixed $value): ?int
    {
        if ((! is_int($value) && ! is_string($value)) || preg_match('/\A[1-9][0-9]*\z/', (string) $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($parsed) ? $parsed : null;
    }
}
