<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Finance\Enums\FinanceDirection;
use App\Domain\Finance\Support\RentalSpread;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\PricingSeasonMonth;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;

/**
 * Read-only revenue and utilisation figures per vehicle.
 *
 * Revenue comes from the latest immutable price snapshot of confirmed bookings and is
 * spread evenly over the rental days, so a rental crossing the period boundary only
 * contributes the days that fall inside the period. The return day is not a rental day.
 */
final class VehicleFinanceReport
{
    /** Bookings that represent agreed money: upcoming, running and finished rentals. */
    private const REVENUE_STATUSES = RentalSpread::REVENUE_STATUSES;

    /**
     * @return array{
     *     period: array{from:string,to:string,days:int},
     *     totals: array<string, int|float|null>,
     *     vehicles: list<array<string, mixed>>,
     *     months: list<array{month:int,revenue:int,season:string|null}>,
     *     year: int
     * }
     */
    public function build(CarbonImmutable $from, CarbonImmutable $to, ?string $type = null): array
    {
        $from = $from->startOfDay();
        $endExclusive = $to->startOfDay()->addDay();
        $periodDays = (int) $from->diffInDays($endExclusive);

        $vehicles = Vehicle::query()
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'external_code', 'type', 'is_active', 'archived_at', 'icon_path']);

        $ids = [];
        $revenue = $upcoming = $incidents = [];
        $rented = $count = $maintenanceDays = [];
        foreach ($vehicles as $vehicle) {
            $id = (int) $vehicle->id;
            $ids[] = $id;
            $revenue[$id] = $upcoming[$id] = $incidents[$id] = 0.0;
            $rented[$id] = $count[$id] = $maintenanceDays[$id] = 0;
        }

        $bookings = Booking::query()
            ->whereIn('vehicle_id', $ids)
            ->whereIn('status', array_map(fn (BookingStatus $status): string => $status->value, self::REVENUE_STATUSES))
            ->whereDate('starts_on', '<', $endExclusive->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->with('latestPriceSnapshot')
            ->get();

        foreach ($bookings as $booking) {
            $id = (int) $booking->vehicle_id;
            $start = $this->day($booking->getRawOriginal('starts_on'));
            $end = $this->day($booking->getRawOriginal('ends_on'));
            // A same-day rental still occupies and bills one day.
            $rentalEnd = $end->greaterThan($start) ? $end : $start->addDay();
            $rentalDays = (int) $start->diffInDays($rentalEnd);
            $inside = $this->overlap($start, $rentalEnd, $from, $endExclusive);
            if ($inside === 0) {
                continue;
            }
            $snapshot = $booking->getRelation('latestPriceSnapshot');
            $total = $snapshot instanceof BookingPriceSnapshot ? (float) $snapshot->getAttribute('final_total') : 0.0;
            $share = $total * $inside / $rentalDays;
            $revenue[$id] += $share;
            if ($booking->bookingStatus() === BookingStatus::Approved) {
                $upcoming[$id] += $share;
            }
            $rented[$id] += $inside;
            $count[$id]++;
            // Damage is recorded when the vehicle comes back, so it belongs to the return date.
            if ($end->greaterThanOrEqualTo($from) && $end->lessThan($endExclusive)) {
                $incidents[$id] += (float) ($booking->getRawOriginal('incident_amount_thb') ?? 0);
            }
        }

        $maintenance = VehicleOccupancy::query()
            ->whereIn('vehicle_id', $ids)
            ->where('type', OccupancyType::Maintenance->value)
            ->whereDate('starts_on', '<', $endExclusive->toDateString())
            ->whereDate('ends_on', '>=', $from->toDateString())
            ->get(['vehicle_id', 'starts_on', 'ends_on']);

        foreach ($maintenance as $block) {
            // Maintenance blocks include both their first and last day.
            $start = $this->day($block->getRawOriginal('starts_on'));
            $end = $this->day($block->getRawOriginal('ends_on'))->addDay();
            $maintenanceDays[(int) $block->vehicle_id] += $this->overlap($start, $end, $from, $endExclusive);
        }

        $ledger = $this->ledger($ids, $from, $endExclusive);
        $year = (int) $to->format('Y');
        $months = $this->months($ids, $year);

        $list = [];
        foreach ($vehicles as $vehicle) {
            $id = (int) $vehicle->id;
            $days = min($rented[$id], $periodDays);
            $money = (int) round($revenue[$id]);
            $purchase = $ledger['purchase'][$id] ?? null;
            $earned = (int) round($ledger['earned'][$id] ?? 0.0);
            $serviceAll = $ledger['serviceAll'][$id] ?? 0;
            $service = $ledger['service'][$id] ?? 0;
            $list[] = [
                'id' => $id,
                'name' => (string) $vehicle->name,
                'code' => (string) $vehicle->external_code,
                'icon_url' => app(VehicleIconService::class)->url($vehicle),
                'type' => (string) $vehicle->getRawOriginal('type'),
                'is_active' => (bool) $vehicle->is_active && $vehicle->archived_at === null,
                'revenue' => $money,
                'upcoming_revenue' => (int) round($upcoming[$id]),
                'rented_days' => $days,
                'bookings' => $count[$id],
                'maintenance_days' => $maintenanceDays[$id],
                'incidents' => (int) round($incidents[$id]),
                'utilization' => $periodDays > 0 ? round($days / $periodDays * 100, 1) : 0.0,
                'average_per_day' => $days > 0 ? (int) round($money / $days) : 0,
                'service_cost' => $service,
                'net' => $money - $service,
                'purchase_price' => $purchase,
                'purchased_on' => $ledger['purchasedOn'][$id] ?? null,
                'purchased_in_period' => $ledger['boughtInPeriod'][$id] ?? false,
                'lifetime_revenue' => $earned,
                'lifetime_service_cost' => $serviceAll,
                // How much of the purchase price the vehicle has already earned back, after its service costs.
                'payback' => $purchase !== null && $purchase > 0
                    ? round(max(0, $earned - $serviceAll) / $purchase * 100, 1)
                    : null,
                'service_records' => $ledger['records'][$id] ?? [],
            ];
        }
        usort($list, fn (array $a, array $b): int => [$b['revenue'], $a['name']] <=> [$a['revenue'], $b['name']]);

        $revenue = array_sum(array_column($list, 'revenue'));
        $rentedDays = array_sum(array_column($list, 'rented_days'));
        $fleet = count(array_filter($list, fn (array $row): bool => $row['is_active'] || $row['rented_days'] > 0));
        $capacity = $fleet * $periodDays;
        $serviceCost = array_sum(array_column($list, 'service_cost'));
        $purchases = 0;
        $purchaseTotal = $earnedBack = 0;
        foreach ($list as $row) {
            if ($row['purchased_in_period']) {
                $purchases += (int) $row['purchase_price'];
            }
            if ($row['purchase_price'] !== null && $row['purchase_price'] > 0) {
                $purchaseTotal += $row['purchase_price'];
                $earnedBack += min($row['purchase_price'], max(0, $row['lifetime_revenue'] - $row['lifetime_service_cost']));
            }
        }

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $periodDays],
            'totals' => [
                'revenue' => $revenue,
                'upcoming_revenue' => array_sum(array_column($list, 'upcoming_revenue')),
                'rented_days' => $rentedDays,
                'bookings' => array_sum(array_column($list, 'bookings')),
                'maintenance_days' => array_sum(array_column($list, 'maintenance_days')),
                'incidents' => array_sum(array_column($list, 'incidents')),
                'vehicles' => $fleet,
                'utilization' => $capacity > 0 ? round($rentedDays / $capacity * 100, 1) : 0.0,
                'average_per_day' => $rentedDays > 0 ? (int) round($revenue / $rentedDays) : 0,
                'revenue_per_vehicle' => $fleet > 0 ? (int) round($revenue / $fleet) : 0,
                'service_cost' => $serviceCost,
                'purchases' => $purchases,
                'expenses' => $serviceCost + $purchases,
                'net' => $revenue - $serviceCost - $purchases,
                'purchase_total' => $purchaseTotal,
                'payback' => $purchaseTotal > 0 ? round($earnedBack / $purchaseTotal * 100, 1) : null,
            ],
            'vehicles' => $list,
            'months' => $months,
            'year' => $year,
        ];
    }

    /**
     * Owner-entered purchase and service facts plus the money each vehicle has earned so far.
     *
     * @param  list<int>  $ids
     * @return array{
     *     purchase: array<int, int|null>,
     *     purchasedOn: array<int, string|null>,
     *     boughtInPeriod: array<int, bool>,
     *     earned: array<int, float>,
     *     service: array<int, int>,
     *     serviceAll: array<int, int>,
     *     records: array<int, list<array{id:int,date:string,description:string,category:string,cost:int}>>
     * }
     */
    private function ledger(array $ids, CarbonImmutable $from, CarbonImmutable $endExclusive): array
    {
        $purchase = $purchasedOn = $boughtInPeriod = $earned = $service = $serviceAll = $records = [];

        $assets = FinanceAsset::query()->whereIn('vehicle_id', $ids)->get(['id', 'vehicle_id', 'purchase_price_thb', 'purchased_on']);
        $vehicleByAsset = [];
        foreach ($assets as $asset) {
            $id = (int) $asset->vehicle_id;
            $vehicleByAsset[(int) $asset->id] = $id;
            $price = $asset->getRawOriginal('purchase_price_thb');
            $date = $asset->getRawOriginal('purchased_on');
            $purchase[$id] = $price === null ? null : (int) $price;
            $purchasedOn[$id] = $date === null ? null : substr((string) $date, 0, 10);
            $day = $purchasedOn[$id] === null ? null : $this->day($purchasedOn[$id]);
            $boughtInPeriod[$id] = $day !== null && $purchase[$id] !== null
                && $day->greaterThanOrEqualTo($from) && $day->lessThan($endExclusive);
        }

        $lifetime = Booking::query()
            ->whereIn('vehicle_id', $ids)
            ->whereIn('status', [BookingStatus::Active->value, BookingStatus::Completed->value])
            ->with('latestPriceSnapshot')
            ->get();
        foreach ($lifetime as $booking) {
            $snapshot = $booking->getRelation('latestPriceSnapshot');
            $id = (int) $booking->vehicle_id;
            $earned[$id] = ($earned[$id] ?? 0.0)
                + ($snapshot instanceof BookingPriceSnapshot ? (float) $snapshot->getAttribute('final_total') : 0.0);
        }

        // Every typed expense of a fleet row counts here; typed income waits for the sheets of stage 3.
        $history = FinanceEntry::query()
            ->whereIn('finance_asset_id', array_keys($vehicleByAsset))
            ->where('direction', FinanceDirection::Expense->value)
            ->orderByDesc('entry_on')->orderByDesc('id')
            ->get(['id', 'finance_asset_id', 'entry_on', 'category', 'amount_thb', 'note']);
        foreach ($history as $record) {
            $id = $vehicleByAsset[(int) $record->finance_asset_id];
            $cost = (int) $record->getRawOriginal('amount_thb');
            $date = substr((string) $record->getRawOriginal('entry_on'), 0, 10);
            $day = $this->day($date);
            $serviceAll[$id] = ($serviceAll[$id] ?? 0) + $cost;
            if ($day->greaterThanOrEqualTo($from) && $day->lessThan($endExclusive)) {
                $service[$id] = ($service[$id] ?? 0) + $cost;
            }
            $records[$id][] = [
                'id' => (int) $record->id,
                'date' => $date,
                'description' => (string) ($record->note ?? ''),
                'category' => $record->category->value,
                'cost' => $cost,
            ];
        }

        return compact('purchase', 'purchasedOn', 'boughtInPeriod', 'earned', 'service', 'serviceAll', 'records');
    }

    /**
     * Rental income of one calendar year, month by month, with the pricing season of each month.
     *
     * @param  list<int>  $ids
     * @return list<array{month:int,revenue:int,season:string|null}>
     */
    private function months(array $ids, int $year): array
    {
        $yearStart = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $sums = array_fill(1, 12, 0.0);

        $bookings = Booking::query()
            ->whereIn('vehicle_id', $ids)
            ->whereIn('status', array_map(fn (BookingStatus $status): string => $status->value, self::REVENUE_STATUSES))
            ->whereDate('starts_on', '<', $yearEnd->toDateString())
            ->whereDate('ends_on', '>=', $yearStart->toDateString())
            ->with('latestPriceSnapshot')
            ->get();

        foreach ($bookings as $booking) {
            $start = $this->day($booking->getRawOriginal('starts_on'));
            $end = $this->day($booking->getRawOriginal('ends_on'));
            $rentalEnd = $end->greaterThan($start) ? $end : $start->addDay();
            $rentalDays = (int) $start->diffInDays($rentalEnd);
            $snapshot = $booking->getRelation('latestPriceSnapshot');
            $total = $snapshot instanceof BookingPriceSnapshot ? (float) $snapshot->getAttribute('final_total') : 0.0;

            for ($month = 1; $month <= 12; $month++) {
                $monthStart = $yearStart->addMonths($month - 1);
                $inside = $this->overlap($start, $rentalEnd, $monthStart, $monthStart->addMonth());
                $sums[$month] += $total * $inside / $rentalDays;
            }
        }

        $seasons = [];
        foreach (PricingSeasonMonth::query()->with('season')->get() as $row) {
            $seasons[(int) $row->getAttribute('month')] = (string) $row->season?->getRawOriginal('key');
        }

        $result = [];
        for ($month = 1; $month <= 12; $month++) {
            $result[] = [
                'month' => $month,
                'revenue' => (int) round($sums[$month]),
                'season' => ($seasons[$month] ?? '') === '' ? null : $seasons[$month],
            ];
        }

        return $result;
    }

    private function day(mixed $value): CarbonImmutable
    {
        return RentalSpread::day($value);
    }

    /** Whole days shared by two half-open day ranges. */
    private function overlap(CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $from, CarbonImmutable $to): int
    {
        return RentalSpread::overlap($start, $end, $from, $to);
    }
}
