<?php

namespace App\Domain\Availability\Presenters;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;

/**
 * Day-by-day picture of one vehicle around a booking, for the admin booking page:
 * which days this booking takes, which are taken by others, which are free.
 */
final class AdminVehicleCalendar
{
    /**
     * @return array{from: string, to: string, days: list<array{date: string, state: string, booking: ?string}>}
     */
    public function forBooking(Booking $booking): array
    {
        $tz = RentalInterval::TIMEZONE;
        $startsOn = substr((string) $booking->getRawOriginal('starts_on'), 0, 10);
        $endsOn = substr((string) $booking->getRawOriginal('ends_on'), 0, 10);
        $from = CarbonImmutable::parse($startsOn, $tz)->subDays(7)->startOfMonth();
        $to = CarbonImmutable::parse($endsOn, $tz)->addDays(21)->endOfMonth()->startOfDay();
        if ($from->diffInMonths($to) > 3) {
            $to = $from->addMonths(4)->subDay();
        }
        $window = new RentalInterval($from, $to->addDay(), 'exact');

        $taken = app(BookingAvailabilityService::class)->overlapping(
            VehicleOccupancy::query()->where('vehicle_id', $booking->vehicle_id)->where('blocks_availability', true),
            $window,
        )->with('booking:id,public_id')->get()->map(fn (VehicleOccupancy $row): array => [
            'starts_at' => CarbonImmutable::instance($row->starts_at),
            'ends_at' => CarbonImmutable::instance($row->ends_at),
            'booking_id' => $row->booking_id,
            'reference' => $row->booking?->public_id,
        ]);
        $requests = Booking::query()->where('vehicle_id', $booking->vehicle_id)->whereKeyNot($booking->id)
            ->where('status', BookingStatus::Pending->value)
            ->where('starts_on', '<=', $to->toDateString())->where('ends_on', '>=', $from->toDateString())
            ->get(['id', 'public_id', 'starts_on', 'ends_on']);

        $days = [];
        for ($day = $from; $day->lte($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $next = $day->addDay();
            $state = 'free';
            $reference = null;
            if ($date >= $startsOn && $date <= $endsOn) {
                $state = 'this';
            }
            foreach ($taken as $row) {
                if ($row['booking_id'] === $booking->id || ! ($row['starts_at']->lt($next) && $row['ends_at']->gt($day))) {
                    continue;
                }
                $state = $state === 'this' ? 'conflict' : 'busy';
                $reference = $row['reference'];
                break;
            }
            if ($state === 'free') {
                foreach ($requests as $request) {
                    if ($date >= substr((string) $request->getRawOriginal('starts_on'), 0, 10) && $date <= substr((string) $request->getRawOriginal('ends_on'), 0, 10)) {
                        $state = 'request';
                        $reference = (string) $request->public_id;
                        break;
                    }
                }
            }
            $days[] = ['date' => $date, 'state' => $state, 'booking' => $reference];
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days];
    }
}
