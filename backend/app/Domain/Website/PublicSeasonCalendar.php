<?php

namespace App\Domain\Website;

use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Date-only season projection of the same calendars consumed by price calculation. */
class PublicSeasonCalendar
{
    /** @return array{seasons:array<string,string|null>,season_source:string} */
    public function forVehicle(Vehicle $vehicle, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from, 'Asia/Bangkok');
        $end = CarbonImmutable::parse($to, 'Asia/Bangkok');
        if ($end->lessThan($start) || $start->diffInDays($end) > 366) {
            throw new InvalidArgumentException('Season projection must use a bounded date range.');
        }

        return DB::transaction(function () use ($vehicle, $start, $end): array {
            Vehicle::query()->whereKey($vehicle->id)->sharedLock()->firstOrFail();
            $calendar = app(PricingCalendarAuthority::class)->snapshot();
            $seasons = [];
            for ($date = $start; $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
                $seasons[$date->format('Y-m-d')] = $calendar['months'][(int) $date->format('n') - 1];
            }

            return ['seasons' => $seasons, 'season_source' => 'global', 'calendar_revision' => $calendar['revision']];
        });
    }
}
