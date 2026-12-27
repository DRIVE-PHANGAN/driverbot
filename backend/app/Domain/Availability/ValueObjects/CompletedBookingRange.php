<?php

namespace App\Domain\Availability\ValueObjects;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Read-only history projection; never an availability interval. */
final readonly class CompletedBookingRange
{
    public function __construct(
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public ?CarbonImmutable $startsAt,
        public ?CarbonImmutable $endsAt,
        public bool $completionTimeVerified,
    ) {}

    public static function fromBooking(Booking $booking): self
    {
        $start = CarbonImmutable::parse($booking->starts_on->format('Y-m-d'), RentalInterval::TIMEZONE);
        $end = CarbonImmutable::parse($booking->ends_on->format('Y-m-d'), RentalInterval::TIMEZONE);
        if ($end->lt($start)) {
            // A damaged legacy date range still renders as a conservative day.
            return new self($start, $start, null, null, false);
        }
        $startsAt = null;
        $endsAt = null;
        try {
            $availability = app(BookingAvailabilityService::class);
            $interval = $availability->bookingInterval($booking);
            if ($interval->precision === 'exact') {
                $startsAt = $interval->startsAt->setTimezone(RentalInterval::TIMEZONE);
                $endsAt = $interval->endsAt->setTimezone(RentalInterval::TIMEZONE);
                // "Complete" pressed after the planned return is late bookkeeping,
                // not a longer rental (a longer rental is an extension), so the
                // history bar never runs past the planned return. An early
                // return still shortens it.
                $planned = $availability->bookingInterval($booking, false);
                if ($planned->precision === 'exact' && $endsAt->gt($planned->endsAt)) {
                    $endsAt = $planned->endsAt->setTimezone(RentalInterval::TIMEZONE);
                }
            }
        } catch (InvalidArgumentException) {
            // Malformed legacy hours do not establish an exact historical span.
        }

        if ($endsAt !== null) {
            $end = $endsAt->subMicrosecond()->startOfDay();
        }

        $history = $booking->latestStatusHistory;
        $verified = $startsAt !== null && $endsAt !== null
            && $booking->completed_at !== null && $endsAt->equalTo($booking->completed_at)
            && $history?->from_status === BookingStatus::Active && $history->to_status === BookingStatus::Completed
            && $history->getRawOriginal('actor_type') === 'admin' && $history->actor_admin_id !== null;

        return new self($start, $end, $startsAt, $endsAt, $verified);
    }

    public function overlaps(string $startsOn, string $endsOn): bool
    {
        return $this->startsOn->toDateString() <= $endsOn && $this->endsOn->toDateString() >= $startsOn;
    }
}
