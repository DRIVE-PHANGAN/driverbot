<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Support\RentalSpread;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Models\Booking;
use App\Models\PricingSeasonMonth;
use App\Models\Vehicle;
use App\Models\VehicleServiceRecord;
use Carbon\CarbonImmutable;

/**
 * One calendar year laid out like the owner's spreadsheet: vehicles down the side,
 * twelve months across, rental income and service cost in every cell.
 *
 * Income follows the same rule as the finance overview (see RentalSpread). Every cell is
 * rounded to whole baht first and all totals are sums of the shown cells, so the sheet
 * always adds up on screen.
 */
final class FinanceYearSheet
{
    /**
     * @return array{
     *     year: int,
     *     months: list<array{month: int, season: string|null}>,
     *     rows: list<array<string, mixed>>,
     *     totals: array{months: list<array{income: int, service: int, net: int}>, income: int, service: int, net: int}
     * }
     */
    public function build(int $year, ?string $type = null): array
    {
        $yearStart = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $monthStarts = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthStarts[$month] = $yearStart->addMonths($month - 1);
        }

        $vehicles = Vehicle::query()
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'external_code', 'type', 'is_active', 'archived_at', 'icon_path']);
        $ids = $vehicles->map(fn (Vehicle $vehicle): int => (int) $vehicle->id)->all();

        /** @var array<int, array<int, array{income: float, bookings: list<array<string, mixed>>, service: int, records: list<array<string, mixed>>}>> $cells */
        $cells = [];
        $blank = fn (): array => ['income' => 0.0, 'bookings' => [], 'service' => 0, 'records' => []];

        $bookings = Booking::query()
            ->whereIn('vehicle_id', $ids)
            ->whereIn('status', RentalSpread::revenueStatusValues())
            ->whereDate('starts_on', '<', $yearEnd->toDateString())
            ->whereDate('ends_on', '>=', $yearStart->toDateString())
            ->with('latestPriceSnapshot')
            ->orderBy('starts_on')->orderBy('id')
            ->get(['id', 'vehicle_id', 'starts_on', 'ends_on', 'status']);

        foreach ($bookings as $booking) {
            $id = (int) $booking->vehicle_id;
            [$start, $end] = RentalSpread::range($booking);
            $rentalDays = (int) $start->diffInDays($end);
            $total = RentalSpread::total($booking);

            foreach ($monthStarts as $month => $monthStart) {
                $inside = RentalSpread::overlap($start, $end, $monthStart, $monthStart->addMonth());
                if ($inside === 0) {
                    continue;
                }
                $share = $total * $inside / $rentalDays;
                $cells[$id][$month] ??= $blank();
                $cells[$id][$month]['income'] += $share;
                $cells[$id][$month]['bookings'][] = [
                    'id' => (int) $booking->id,
                    'starts_on' => $start->toDateString(),
                    'ends_on' => substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
                    'status' => (string) $booking->getRawOriginal('status'),
                    'days' => $inside,
                    'total' => (int) round($total),
                    'share' => (int) round($share),
                ];
            }
        }

        $records = VehicleServiceRecord::query()
            ->whereIn('vehicle_id', $ids)
            ->whereDate('performed_on', '>=', $yearStart->toDateString())
            ->whereDate('performed_on', '<', $yearEnd->toDateString())
            ->orderBy('performed_on')->orderBy('id')
            ->get(['id', 'vehicle_id', 'performed_on', 'description', 'cost_thb']);

        foreach ($records as $record) {
            $id = (int) $record->vehicle_id;
            $date = substr((string) $record->getRawOriginal('performed_on'), 0, 10);
            $month = (int) substr($date, 5, 2);
            $cost = (int) $record->getRawOriginal('cost_thb');
            $cells[$id][$month] ??= $blank();
            $cells[$id][$month]['service'] += $cost;
            $cells[$id][$month]['records'][] = [
                'id' => (int) $record->id,
                'date' => $date,
                'description' => (string) $record->description,
                'cost' => $cost,
            ];
        }

        $monthTotals = array_fill(1, 12, ['income' => 0, 'service' => 0, 'net' => 0]);
        $rows = [];
        foreach ($vehicles as $vehicle) {
            $id = (int) $vehicle->id;
            $active = (bool) $vehicle->is_active && $vehicle->archived_at === null;
            // Retired vehicles stay in the years in which they still earned or cost money.
            if (! $active && ! isset($cells[$id])) {
                continue;
            }

            $row = [];
            $income = $service = 0;
            for ($month = 1; $month <= 12; $month++) {
                $cell = $cells[$id][$month] ?? $blank();
                $cellIncome = (int) round($cell['income']);
                $row[] = [
                    'income' => $cellIncome,
                    'service' => $cell['service'],
                    'bookings' => $cell['bookings'],
                    'records' => $cell['records'],
                ];
                $income += $cellIncome;
                $service += $cell['service'];
                $monthTotals[$month]['income'] += $cellIncome;
                $monthTotals[$month]['service'] += $cell['service'];
            }

            $rows[] = [
                'id' => $id,
                'name' => (string) $vehicle->name,
                'code' => (string) $vehicle->external_code,
                'icon_url' => app(VehicleIconService::class)->url($vehicle),
                'type' => (string) $vehicle->getRawOriginal('type'),
                'is_active' => $active,
                'cells' => $row,
                'income' => $income,
                'service' => $service,
                'net' => $income - $service,
            ];
        }

        foreach ($monthTotals as $month => $totals) {
            $monthTotals[$month]['net'] = $totals['income'] - $totals['service'];
        }
        $income = array_sum(array_column($monthTotals, 'income'));
        $service = array_sum(array_column($monthTotals, 'service'));

        return [
            'year' => $year,
            'months' => $this->seasons(),
            'rows' => $rows,
            'totals' => [
                'months' => array_values($monthTotals),
                'income' => $income,
                'service' => $service,
                'net' => $income - $service,
            ],
        ];
    }

    /** @return list<array{month: int, season: string|null}> */
    private function seasons(): array
    {
        $seasons = [];
        foreach (PricingSeasonMonth::query()->with('season')->get() as $row) {
            $seasons[(int) $row->getAttribute('month')] = (string) $row->season?->getRawOriginal('key');
        }

        $result = [];
        for ($month = 1; $month <= 12; $month++) {
            $result[] = ['month' => $month, 'season' => ($seasons[$month] ?? '') === '' ? null : $seasons[$month]];
        }

        return $result;
    }
}
