<?php

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The next thing the team has to do with a booking: hand the vehicle over (pending or approved)
 * or take it back (active). Finished and cancelled bookings have no next event.
 */
class BookingNextEvent
{
    /** SQL for the date of the next event, usable in where / order by. */
    public const SQL_DATE = "DATE(CASE WHEN bookings.status = 'active' THEN bookings.ends_on ELSE bookings.starts_on END)";

    /** SQL for the time of the next event (may be null). */
    public const SQL_TIME = "(CASE WHEN bookings.status = 'active' THEN bookings.return_time ELSE bookings.pickup_time END)";

    /** Statuses that still have a pickup or a return ahead. */
    public const OPEN_STATUSES = [
        BookingStatus::Pending->value,
        BookingStatus::Approved->value,
        BookingStatus::Active->value,
    ];

    /** Statuses whose next event is a pickup. */
    public const PICKUP_STATUSES = [
        BookingStatus::Pending->value,
        BookingStatus::Approved->value,
    ];

    /**
     * @return array{type: 'pickup'|'return', date: string, time: ?string, overdue: bool, late: bool,
     *     delivery_required: bool, delivery_address: ?string}|null
     */
    public static function for(Booking $booking, ?CarbonImmutable $now = null): ?array
    {
        $status = $booking->bookingStatus()->value;

        if (! in_array($status, self::OPEN_STATUSES, true)) {
            return null;
        }

        $now ??= CarbonImmutable::now((string) config('business.timezone', 'Asia/Bangkok'));
        $isReturn = $status === BookingStatus::Active->value;
        $date = self::date($booking, $isReturn ? 'ends_on' : 'starts_on');
        $rawTime = $booking->getRawOriginal($isReturn ? 'return_time' : 'pickup_time');
        $time = is_string($rawTime) && trim($rawTime) !== '' ? substr(trim($rawTime), 0, 5) : null;
        $today = $now->toDateString();
        $address = trim((string) $booking->delivery_address);

        return [
            'type' => $isReturn ? 'return' : 'pickup',
            'date' => $date,
            'time' => $time,
            'overdue' => $date < $today,
            'late' => $date === $today && $time !== null && $time < $now->format('H:i'),
            'delivery_required' => (bool) $booking->delivery_required,
            'delivery_address' => $address === '' ? null : $address,
        ];
    }

    private static function date(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }
}
