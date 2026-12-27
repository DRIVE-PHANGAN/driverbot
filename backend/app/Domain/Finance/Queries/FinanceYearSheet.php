<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Enums\FinanceAssetKind;
use App\Domain\Finance\Enums\FinanceDirection;
use App\Domain\Finance\Support\FinanceScope;
use App\Domain\Finance\Support\RentalSpread;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Models\Booking;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\FinanceGroup;
use App\Models\PricingSeasonMonth;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * One calendar year laid out like the owner's spreadsheet: sheet rows down the side,
 * twelve months across, income and expenses in every cell.
 *
 * Income = rentals from bookings (same rule as the overview, see RentalSpread) plus typed
 * income entries. Expenses = typed expense entries plus the purchase price in the month of
 * purchase. Every cell is rounded to whole baht first and all totals are sums of the shown
 * cells, so the sheet always adds up on screen.
 */
final class FinanceYearSheet
{
    /** Group filter: the owner's balance (default), every group, or one group id. */
    public const GROUP_OWNER = 'owner';

    public const GROUP_ALL = 'all';

    /**
     * @return array{
     *     year: int,
     *     months: list<array{month: int, season: string|null}>,
     *     rows: list<array<string, mixed>>,
     *     totals: array{months: list<array{income: int, service: int, net: int}>, income: int, service: int, net: int}
     * }
     */
    public function build(int $year, ?string $type = null, string $group = self::GROUP_OWNER, ?FinanceScope $scope = null): array
    {
        $scope ??= FinanceScope::everything();
        $yearStart = CarbonImmutable::create($year, 1, 1, 0, 0, 0, 'UTC');
        $yearEnd = $yearStart->addYear();
        $monthStarts = [];
        for ($month = 1; $month <= 12; $month++) {
            $monthStarts[$month] = $yearStart->addMonths($month - 1);
        }

        $assets = $this->assets($type, $group, $scope);
        $assetByVehicle = [];
        foreach ($assets as $asset) {
            if ($asset->vehicle_id !== null) {
                $assetByVehicle[(int) $asset->vehicle_id] = (int) $asset->id;
            }
        }

        /** @var array<int, array<int, array<string, mixed>>> $cells */
        $cells = [];
        $blank = fn (): array => ['income' => 0.0, 'bookings' => [], 'income_entries' => [], 'service' => 0, 'records' => []];

        $bookings = Booking::query()
            ->whereIn('vehicle_id', array_keys($assetByVehicle))
            ->whereIn('status', RentalSpread::revenueStatusValues())
            ->whereDate('starts_on', '<', $yearEnd->toDateString())
            ->whereDate('ends_on', '>=', $yearStart->toDateString())
            ->with('latestPriceSnapshot')
            ->orderBy('starts_on')->orderBy('id')
            ->get(['id', 'vehicle_id', 'starts_on', 'ends_on', 'status', ...RentalSpread::TOTAL_COLUMNS]);

        foreach ($bookings as $booking) {
            $id = $assetByVehicle[(int) $booking->vehicle_id];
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
                    'delivery' => RentalSpread::delivery($booking),
                    'share' => (int) round($share),
                ];
            }
        }

        $entries = FinanceEntry::query()
            ->whereIn('finance_asset_id', $assets->modelKeys())
            ->whereDate('entry_on', '>=', $yearStart->toDateString())
            ->whereDate('entry_on', '<', $yearEnd->toDateString())
            ->orderBy('entry_on')->orderBy('id')
            ->get(['id', 'finance_asset_id', 'entry_on', 'direction', 'category', 'amount_thb', 'odometer_km', 'note', 'recurring_id']);

        foreach ($entries as $entry) {
            $id = (int) $entry->finance_asset_id;
            $date = substr((string) $entry->getRawOriginal('entry_on'), 0, 10);
            $month = (int) substr($date, 5, 2);
            $amount = (int) $entry->getRawOriginal('amount_thb');
            $line = [
                'id' => (int) $entry->id,
                'date' => $date,
                'category' => $entry->category->value,
                'description' => (string) ($entry->note ?? ''),
                'km' => $entry->odometer_km === null ? null : (int) $entry->odometer_km,
                'cost' => $amount,
                'recurring' => $entry->recurring_id !== null,
            ];
            $cells[$id][$month] ??= $blank();
            if ($entry->direction === FinanceDirection::Income) {
                $cells[$id][$month]['income'] += $amount;
                $cells[$id][$month]['income_entries'][] = $line;
            } else {
                $cells[$id][$month]['service'] += $amount;
                $cells[$id][$month]['records'][] = $line;
            }
        }

        foreach ($assets as $asset) {
            // In the owner's workbook a purchase is an expense of the row in the month it was bought.
            $bought = $asset->getRawOriginal('purchased_on');
            $price = $asset->getRawOriginal('purchase_price_thb');
            if ($bought === null || $price === null || (int) $price === 0 || (int) substr((string) $bought, 0, 4) !== $year) {
                continue;
            }
            $id = (int) $asset->id;
            $month = (int) substr((string) $bought, 5, 2);
            $cells[$id][$month] ??= $blank();
            $cells[$id][$month]['service'] += (int) $price;
            $cells[$id][$month]['records'][] = [
                'id' => null,
                'date' => substr((string) $bought, 0, 10),
                'category' => 'purchase',
                'description' => '',
                'km' => null,
                'cost' => (int) $price,
                'recurring' => false,
            ];
        }

        $monthTotals = array_fill(1, 12, ['income' => 0, 'service' => 0, 'net' => 0]);
        $rows = [];
        foreach ($assets as $asset) {
            $id = (int) $asset->id;
            if (! $this->belongsToYear($asset, $yearStart, isset($cells[$id]))) {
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
                    'income_entries' => $cell['income_entries'],
                    'records' => $cell['records'],
                ];
                $income += $cellIncome;
                $service += $cell['service'];
                $monthTotals[$month]['income'] += $cellIncome;
                $monthTotals[$month]['service'] += $cell['service'];
            }

            $vehicle = $asset->vehicle;
            $rows[] = [
                'id' => $id,
                'vehicle_id' => $vehicle?->id,
                'name' => $asset->label,
                // Only the owner's own fleet number, like column B of his workbook.
                'code' => (string) ($asset->fleet_number ?? ''),
                'icon_url' => $vehicle === null ? null : app(VehicleIconService::class)->url($vehicle),
                'type' => $vehicle === null ? $asset->kind->value : (string) $vehicle->getRawOriginal('type'),
                'kind' => $asset->kind->value,
                'is_active' => $this->isActive($asset),
                'sold_on' => $this->date($asset->getRawOriginal('sold_on')),
                'row_color' => $asset->row_color,
                'group_id' => $asset->finance_group_id,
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

    /** @return list<array{id: int, name: string, in_owner_balance: bool}> */
    public function groups(): array
    {
        $groups = [];
        foreach (FinanceGroup::query()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'in_owner_balance']) as $group) {
            $groups[] = ['id' => $group->id, 'name' => $group->name, 'in_owner_balance' => $group->in_owner_balance];
        }

        return $groups;
    }

    /** @return Collection<int, FinanceAsset> */
    private function assets(?string $type, string $group, FinanceScope $scope)
    {
        $query = FinanceAsset::query()
            ->select('finance_assets.*')
            ->join('finance_groups', 'finance_groups.id', '=', 'finance_assets.finance_group_id')
            ->with('vehicle:id,name,external_code,type,is_active,archived_at,icon_path')
            ->orderBy('finance_groups.sort_order')->orderBy('finance_groups.id')
            ->orderBy('finance_assets.sort_order')->orderBy('finance_assets.id');

        if ($group === self::GROUP_OWNER) {
            $query->where('finance_groups.in_owner_balance', true);
        } elseif ($group !== self::GROUP_ALL) {
            $query->where('finance_assets.finance_group_id', (int) $group);
        }

        // Rows without a fleet vehicle (sold bikes, EXTRA) have no type and show only under "all".
        if ($type !== null) {
            $query->whereHas('vehicle', fn (Builder $vehicles) => $vehicles->where('type', $type));
        }

        return $scope->constrain($query)->get();
    }

    private function isActive(FinanceAsset $asset): bool
    {
        $vehicle = $asset->vehicle;
        if ($vehicle instanceof Vehicle) {
            return (bool) $vehicle->is_active && $vehicle->archived_at === null && $asset->getRawOriginal('sold_on') === null;
        }

        return $asset->kind === FinanceAssetKind::General || $asset->getRawOriginal('sold_on') === null;
    }

    /** Retired and sold rows stay only in the years in which they still earned or cost money. */
    private function belongsToYear(FinanceAsset $asset, CarbonImmutable $yearStart, bool $hasData): bool
    {
        if ($hasData || $asset->kind === FinanceAssetKind::General) {
            return true;
        }
        $sold = $this->date($asset->getRawOriginal('sold_on'));
        if ($sold !== null) {
            return $sold >= $yearStart->toDateString();
        }

        return $this->isActive($asset);
    }

    private function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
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
