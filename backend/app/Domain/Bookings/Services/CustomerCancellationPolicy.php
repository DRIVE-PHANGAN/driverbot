<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * @phpstan-type Cancellation array{can_cancel: bool, requires_manager: bool, manager_telegram: string|null, support_url: string|null, unavailable_reason: string|null, cutoff_at: string|null, reason: string|null}
 */
class CustomerCancellationPolicy
{
    /** @return Cancellation */
    public function describe(Booking $booking, ?DateTimeInterface $at = null): array
    {
        $now = CarbonImmutable::instance($at ?? now());
        $status = $booking->bookingStatus();
        $canCancel = false;
        $requiresManager = false;
        $unavailableReason = 'status_closed';
        $cutoff = null;

        if ($status === BookingStatus::Pending) {
            $canCancel = $booking->pendingExpiresAt() === null || $now->lt($booking->pendingExpiresAt());
            $unavailableReason = $canCancel ? null : 'request_expired';
        } elseif ($status === BookingStatus::Approved) {
            $time = $booking->getRawOriginal('pickup_time');
            if (! is_string($time) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time)) {
                $requiresManager = true;
                $unavailableReason = 'pickup_time_missing';
            } else {
                $startsOn = $booking->getAttribute('starts_on')->format('Y-m-d');
                $start = CarbonImmutable::parse($startsOn.' '.$time, (string) config('business.timezone', 'Asia/Bangkok'));
                $cutoff = $start->subHours(24);
                $canCancel = $now->lte($cutoff);
                $requiresManager = ! $canCancel;
                $unavailableReason = $canCancel ? null : 'less_than_24_hours';
            }
        }

        return [
            'can_cancel' => $canCancel,
            'requires_manager' => $requiresManager,
            ...$this->support(),
            'unavailable_reason' => $unavailableReason,
            'cutoff_at' => $cutoff?->toIso8601String(),
            'reason' => $booking->cancellation_reason,
        ];
    }

    public function assertAllowed(Booking $booking, ?DateTimeInterface $at = null): void
    {
        $policy = $this->describe($booking, $at);
        if ($policy['can_cancel']) {
            return;
        }
        if ($policy['requires_manager']) {
            throw new BookingException('client_cancellation_requires_manager', 'Contact support to cancel this booking.', 409, $policy);
        }
        if ($policy['unavailable_reason'] === 'request_expired') {
            throw new BookingException('booking_request_expired', 'The request deadline has passed.', 409, $policy);
        }

        throw new BookingException('client_cancellation_unavailable', 'This booking cannot be cancelled by the customer.', 409, $policy);
    }

    /** @return array{manager_telegram: string|null, support_url: string|null} */
    public function support(): array
    {
        $username = ltrim(trim((string) config('business.manager_telegram')), '@');
        if (! preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/D', $username)) {
            return ['manager_telegram' => null, 'support_url' => null];
        }

        return ['manager_telegram' => '@'.$username, 'support_url' => 'https://t.me/'.$username];
    }
}
