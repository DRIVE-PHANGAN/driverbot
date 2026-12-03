<?php

namespace App\Domain\Website;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/** Public physical-day capabilities, never private rental or customer identifiers. */
class PublicAvailability
{
    /**
     * @param  Builder<VehicleOccupancy>  $query
     * @return Builder<VehicleOccupancy>
     */
    public function blocking(Builder $query, string $from, string $to): Builder
    {
        return app(BookingAvailabilityService::class)->overlapping($query->where('blocks_availability', true), RentalInterval::publicPeriod($from, $to));
    }

    /**
     * @param  list<int>  $vehicleIds
     * @return array<int, bool>
     */
    public function forVehicles(array $vehicleIds, string $from, string $to): array
    {
        if ($vehicleIds === []) {
            return [];
        }
        $busy = $this->blocking(VehicleOccupancy::query()->whereIn('vehicle_id', $vehicleIds), $from, $to)->distinct()->pluck('vehicle_id')->all();

        return array_replace(array_fill_keys($vehicleIds, true), array_fill_keys($busy, false));
    }

    /** @return array<string, mixed> */
    public function calendar(Vehicle $vehicle, string $from, string $to, ?string $selectedStart = null, string $pickupTime = '12:00', string $returnTime = '12:00', bool $includeSeasons = true): array
    {
        $policy = app(CustomerRentalPolicy::class);
        $minimum = $policy->minimumDays($vehicle->category_id);
        $rangeStart = CarbonImmutable::parse(min($from, $selectedStart ?? $from), 'Asia/Bangkok')->startOfDay();
        // Starting on the last displayed day must also examine its complete minimum period.
        $rangeEnd = CarbonImmutable::parse($to, 'Asia/Bangkok')->addDays($minimum + 2)->startOfDay();
        $rows = app(BookingAvailabilityService::class)->overlapping($vehicle->occupancies()->getQuery()->where('blocks_availability', true),
            new RentalInterval($rangeStart, $rangeEnd, 'exact'))->orderBy('starts_at')->get();
        $intervals = $rows->map(fn (VehicleOccupancy $row): RentalInterval => new RentalInterval(
            CarbonImmutable::instance($row->starts_at), CarbonImmutable::instance($row->ends_at), $row->interval_precision));
        $available = static fn (RentalInterval $candidate): bool => ! $intervals->contains(fn (RentalInterval $occupied): bool => $occupied->overlaps($candidate));
        $days = [];
        $busy = [];
        $free = [];
        $earliest = CustomerRentalPolicy::earliest()->toDateString();
        for ($date = CarbonImmutable::parse($from, 'Asia/Bangkok'); $date->toDateString() <= $to; $date = $date->addDay()) {
            $key = $date->toDateString();
            $dayEnd = $date->addDay()->startOfDay();
            $wholeDay = new RentalInterval($date->startOfDay(), $dayEnd, 'exact');
            $overlapping = $intervals->filter(fn (RentalInterval $interval): bool => $interval->overlaps($wholeDay));
            $cursor = $date->startOfDay();
            foreach ($overlapping as $interval) {
                if ($interval->startsAt->gt($cursor)) {
                    break;
                }
                if ($interval->endsAt->gt($cursor)) {
                    $cursor = $interval->endsAt;
                }
            }
            $state = $cursor->gte($dayEnd) ? 'busy' : ($overlapping->isEmpty() ? 'free' : 'partial');
            if ($state === 'busy') {
                $this->appendRange($busy, $key);
            } elseif ($state === 'free' && $key >= $earliest) {
                $this->appendRange($free, $key);
            }
            $minimumEnd = $date->addDays($minimum + ($returnTime < $pickupTime ? 1 : 0))->toDateString();
            $canStart = $key >= $earliest && $available(RentalInterval::fromDates($key, $minimumEnd, $pickupTime, $returnTime));
            $canEnd = null;
            $endReason = 'start_required';
            if ($selectedStart !== null) {
                $canEnd = false;
                $endReason = 'minimum_rental_days';
                if ($key >= $selectedStart) {
                    try {
                        $period = RentalPeriod::fromStrings($selectedStart, $key);
                        $policy->assertAllowed($vehicle, $period, $pickupTime, $returnTime);
                        $canEnd = $available(RentalInterval::fromDates($selectedStart, $key, $pickupTime, $returnTime));
                        $endReason = $canEnd ? null : 'vehicle_unavailable';
                    } catch (BookingException $exception) {
                        $endReason = $exception->errorCode === 'rental_start_too_early' ? 'too_early' : 'minimum_rental_days';
                    }
                }
            }
            $days[] = ['date' => $key, 'state' => $state, 'can_start' => $canStart, 'can_end' => $canEnd,
                'start_unavailable_reason' => $canStart ? null : ($key < $earliest ? 'too_early' : 'vehicle_unavailable'),
                'end_unavailable_reason' => $endReason];
        }

        return ['from' => $from, 'to' => $to, 'busy' => $busy, 'free' => $free, 'inclusive' => false,
            'interval_semantics' => 'half_open', 'timezone' => 'Asia/Bangkok', 'pickup_time' => $pickupTime, 'return_time' => $returnTime,
            'selected_starts_on' => $selectedStart, 'day_availability' => $days,
            ...($includeSeasons ? app(PublicSeasonCalendar::class)->forVehicle($vehicle, $from, $to) : [])];
    }

    /** @param list<array{starts_on: string, ends_on: string}> $ranges */
    private function appendRange(array &$ranges, string $date): void
    {
        $last = count($ranges) - 1;
        if ($last >= 0 && CarbonImmutable::parse($ranges[$last]['ends_on'])->addDay()->toDateString() === $date) {
            $ranges[$last] = ['starts_on' => $ranges[$last]['starts_on'], 'ends_on' => $date];
        } else {
            $ranges[] = ['starts_on' => $date, 'ends_on' => $date];
        }
    }
}
