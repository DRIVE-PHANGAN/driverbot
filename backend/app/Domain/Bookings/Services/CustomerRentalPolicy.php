<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\RentalPolicy;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;

/** Admission rules only. Historical prices and existing snapshots are not admission. */
class CustomerRentalPolicy
{
    public const DEFAULT_MINIMUM_DAYS = 5;

    public static function earliest(): CarbonImmutable
    {
        return CarbonImmutable::now('Asia/Bangkok')->startOfDay()->addDay();
    }

    public function minimumDays(?int $categoryId = null): int
    {
        return RentalPolicy::query()->find(1)?->minimumFor($categoryId) ?? self::DEFAULT_MINIMUM_DAYS;
    }

    public function assertAllowed(Vehicle $vehicle, RentalPeriod $period, ?string $pickupTime = null, ?string $returnTime = null): void
    {
        if ($period->startsOn->format('Y-m-d') < self::earliest()->toDateString()) {
            throw new BookingException('rental_start_too_early', 'Rental must start tomorrow or later in Asia/Bangkok.', 422,
                ['earliest_start_date' => self::earliest()->toDateString(), 'timezone' => 'Asia/Bangkok']);
        }
        $minimum = $this->minimumDays($vehicle->category_id);
        $tooShort = $period->totalDays() < $minimum;
        if ($pickupTime !== null && $returnTime !== null) {
            $start = CarbonImmutable::parse($period->startsOn->format('Y-m-d').' '.$pickupTime, 'Asia/Bangkok');
            $end = CarbonImmutable::parse($period->endsOn->format('Y-m-d').' '.$returnTime, 'Asia/Bangkok');
            $tooShort = $tooShort || $end->lt($start->addDays($minimum));
        }
        if ($tooShort) {
            throw new BookingException('minimum_rental_days', "Minimum rental duration is {$minimum} days.", 422,
                ['minimum_days' => $minimum, 'total_days' => $period->totalDays()]);
        }
    }
}
