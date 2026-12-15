<?php

namespace App\Domain\Operations\Queries;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;

/** Owner dashboard charts: fleet load ahead, bookings and revenue by month, booking sources. */
class DashboardCharts
{
    private const LOAD_DAYS = 30;

    private const MONTHS = 12;

    private const SOURCE_DAYS = 90;

    /** Statuses that represent real rentals (confirmed, running or finished). */
    private const RENTAL_STATUSES = [
        BookingStatus::Approved,
        BookingStatus::Active,
        BookingStatus::Completed,
    ];

    /**
     * @return array{
     *     fleet_load: list<array{date: string, busy: int, total: int}>,
     *     months: list<array{month: string, bookings: int, revenue: int}>,
     *     sources: list<array{source: string, count: int}>,
     *     currency: string
     * }
     */
    public function build(CarbonImmutable $today): array
    {
        return [
            'fleet_load' => $this->fleetLoad($today),
            'months' => $this->months($today),
            'sources' => $this->sources($today),
            'currency' => 'THB',
        ];
    }

    /** @return list<array{date: string, busy: int, total: int}> */
    private function fleetLoad(CarbonImmutable $today): array
    {
        $first = $today->toDateString();
        $last = $today->addDays(self::LOAD_DAYS - 1)->toDateString();
        $total = Vehicle::query()->where('is_active', true)->count();
        $rows = VehicleOccupancy::query()
            ->whereHas('vehicle', fn ($query) => $query->where('is_active', true))
            ->where('blocks_availability', true)
            ->where('starts_on', '<=', $last)
            ->where('ends_on', '>=', $first)
            ->toBase()
            ->get(['vehicle_id', 'starts_on', 'ends_on']);

        $busyByDay = [];
        foreach ($rows as $row) {
            $start = max(substr((string) $row->starts_on, 0, 10), $first);
            $end = min(substr((string) $row->ends_on, 0, 10), $last);
            for ($day = CarbonImmutable::parse($start); $day->toDateString() <= $end; $day = $day->addDay()) {
                $busyByDay[$day->toDateString()][(int) $row->vehicle_id] = true;
            }
        }

        $days = [];
        for ($offset = 0; $offset < self::LOAD_DAYS; $offset++) {
            $date = $today->addDays($offset)->toDateString();
            $days[] = ['date' => $date, 'busy' => min($total, count($busyByDay[$date] ?? [])), 'total' => $total];
        }

        return $days;
    }

    /** @return list<array{month: string, bookings: int, revenue: int}> */
    private function months(CarbonImmutable $today): array
    {
        $firstMonth = $today->startOfMonth()->subMonths(self::MONTHS - 1);
        $months = [];
        for ($offset = 0; $offset < self::MONTHS; $offset++) {
            $months[$firstMonth->addMonths($offset)->format('Y-m')] = ['bookings' => 0, 'revenue' => 0];
        }

        Booking::query()
            ->whereIn('status', array_map(fn (BookingStatus $status): string => $status->value, self::RENTAL_STATUSES))
            ->where('starts_on', '>=', $firstMonth->toDateString())
            ->where('starts_on', '<=', $today->endOfMonth()->toDateString())
            ->with('latestPriceSnapshot')
            ->get(['id', 'starts_on'])
            ->each(function (Booking $booking) use (&$months): void {
                $key = substr((string) $booking->getRawOriginal('starts_on'), 0, 7);
                if (! isset($months[$key])) {
                    return;
                }
                $months[$key]['bookings']++;
                $snapshot = $booking->latestPriceSnapshot;
                $months[$key]['revenue'] += $snapshot instanceof BookingPriceSnapshot ? (int) $snapshot->final_total : 0;
            });

        $result = [];
        foreach ($months as $month => $values) {
            $result[] = ['month' => $month, ...$values];
        }

        return $result;
    }

    /** @return list<array{source: string, count: int}> */
    private function sources(CarbonImmutable $today): array
    {
        $since = $today->subDays(self::SOURCE_DAYS - 1)->startOfDay();

        return array_values(Booking::query()
            ->where('status', '!=', BookingStatus::Process->value)
            ->where('created_at', '>=', $since->utc())
            ->selectRaw('source, count(*) as aggregate')
            ->groupBy('source')
            ->orderByDesc('aggregate')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['source' => (string) $row->source, 'count' => (int) $row->aggregate])
            ->all());
    }
}
