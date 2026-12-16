<?php

namespace App\Domain\Finance\Support;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use Carbon\CarbonImmutable;

/**
 * Shared rules for spreading a booking's agreed money over its rental days.
 *
 * Money is the latest immutable price snapshot. It is spread evenly over the rental days,
 * so a rental that crosses a period boundary only counts the days inside the period.
 * The return day is not a rental day, and a same-day rental still bills one day.
 */
final class RentalSpread
{
    /** Bookings that represent agreed money: upcoming, running and finished rentals. */
    public const REVENUE_STATUSES = [BookingStatus::Approved, BookingStatus::Active, BookingStatus::Completed];

    /** @return list<string> */
    public static function revenueStatusValues(): array
    {
        return array_map(fn (BookingStatus $status): string => $status->value, self::REVENUE_STATUSES);
    }

    public static function day(mixed $value): CarbonImmutable
    {
        return CarbonImmutable::parse(substr((string) $value, 0, 10), 'UTC')->startOfDay();
    }

    /**
     * The billed days of a booking as a half-open range [start, end).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(Booking $booking): array
    {
        $start = self::day($booking->getRawOriginal('starts_on'));
        $end = self::day($booking->getRawOriginal('ends_on'));

        return [$start, $end->greaterThan($start) ? $end : $start->addDay()];
    }

    /** Agreed total of the booking; the latestPriceSnapshot relation must be loaded. */
    public static function total(Booking $booking): float
    {
        $snapshot = $booking->getRelation('latestPriceSnapshot');

        return $snapshot instanceof BookingPriceSnapshot ? (float) $snapshot->getAttribute('final_total') : 0.0;
    }

    /** Whole days shared by two half-open day ranges. */
    public static function overlap(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $left = $start->greaterThan($from) ? $start : $from;
        $right = $end->lessThan($to) ? $end : $to;

        return $right->greaterThan($left) ? (int) $left->diffInDays($right) : 0;
    }
}
