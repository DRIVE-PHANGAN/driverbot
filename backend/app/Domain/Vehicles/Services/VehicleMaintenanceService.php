<?php

namespace App\Domain\Vehicles\Services;

use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Finance\Services\FinanceLedger;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleCoverage;
use App\Models\VehicleMileageReading;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The Documents and Maintenance blocks of a fleet vehicle: registration numbers, insurance and road tax, mileage and the service log.
 *
 * Service work is stored as finance entries of the vehicle's finance row, so the owner's
 * Finance pages count every repair without typing it twice. Insurance and tax keep their
 * validity dates here and post their price to the same ledger as one linked entry.
 */
final class VehicleMaintenanceService
{
    /** Finance categories that make up the service log. */
    public const RECORD_CATEGORIES = [
        FinanceCategory::Service,
        FinanceCategory::Oil,
        FinanceCategory::Tires,
        FinanceCategory::Repair,
    ];

    /** What a service entry was about, and the finance category its cost is counted under. */
    public const ITEMS = [
        'oil' => FinanceCategory::Oil,
        'tire_front' => FinanceCategory::Tires,
        'tire_rear' => FinanceCategory::Tires,
        'brakes' => FinanceCategory::Repair,
        'battery' => FinanceCategory::Repair,
        'service' => FinanceCategory::Service,
        'repair' => FinanceCategory::Repair,
        'other' => FinanceCategory::Service,
    ];

    /** Parts whose last change the Fleet page shows on their own line. */
    public const KEY_ITEMS = ['oil', 'tire_front', 'tire_rear'];

    /** A coverage that ends within this many days is shown as "expires soon". */
    public const SOON_DAYS = 30;

    /** How many of the newest service records the Fleet list shows; the full log is on the vehicle page. */
    public const FLEET_RECENT = 3;

    public function __construct(
        private readonly FinanceLedger $ledger,
        private readonly AdminAuditService $audit,
    ) {}

    /** @return list<string> */
    public static function recordCategoryValues(): array
    {
        return array_map(fn (FinanceCategory $category): string => $category->value, self::RECORD_CATEGORIES);
    }

    /** @return array<string, mixed> */
    public function detail(Vehicle $vehicle): array
    {
        $assetId = FinanceAsset::query()->where('vehicle_id', $vehicle->id)->value('id');
        $records = $assetId === null ? collect() : FinanceEntry::query()
            ->where('finance_asset_id', $assetId)
            ->whereIn('category', self::recordCategoryValues())
            ->orderByDesc('entry_on')
            ->orderByDesc('id')
            ->get();

        $coverages = VehicleCoverage::query()
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('valid_until')
            ->orderByDesc('id')
            ->get();

        $readings = VehicleMileageReading::query()
            ->where('vehicle_id', $vehicle->id)
            ->orderByDesc('read_on')
            ->orderByDesc('odometer_km')
            ->orderByDesc('id')
            ->get();

        return [
            'plate_number' => $this->nullableString($vehicle->plate_number),
            'plate_number_th' => $this->nullableString($vehicle->plate_number_th),
            'chassis_number' => $this->nullableString($vehicle->chassis_number),
            'engine_number' => $this->nullableString($vehicle->engine_number),
            'today' => $this->today()->toDateString(),
            'mileage_readings' => $readings->map(fn (VehicleMileageReading $reading): array => [
                'id' => (int) $reading->id,
                'read_on' => $this->date($reading->getAttributes()['read_on'] ?? null),
                'odometer_km' => (int) $reading->odometer_km,
                'note' => $this->nullableString($reading->note),
            ])->values()->all(),
            'records' => $records->map(fn (FinanceEntry $entry): array => $this->recordValues($entry))->values()->all(),
            'coverages' => $coverages->map(fn (VehicleCoverage $coverage): array => $this->coverageValues($coverage))->values()->all(),
            'summary' => $this->summaries([(int) $vehicle->id])[(int) $vehicle->id],
        ];
    }

    /**
     * A vehicle with nothing recorded yet; summaries() fills it in, newest entries first.
     *
     * @return array{items: array<string, array<string, mixed>|null>, last_other: array<string, mixed>|null, recent: list<array<string, mixed>>, records_count: int, total_cost_thb: int, last_odometer_km: int|null, mileage: array{km: int, on: string}|null, coverages: array<string, array<string, mixed>>}
     */
    private function emptySummary(): array
    {
        return [
            'items' => array_fill_keys(self::KEY_ITEMS, null),
            'last_other' => null,
            'recent' => [],
            'records_count' => 0,
            'total_cost_thb' => 0,
            'last_odometer_km' => null,
            'mileage' => null,
            'coverages' => [],
        ];
    }

    /**
     * Short facts for the Fleet list, keyed by vehicle id, read with a fixed number of queries.
     *
     * @param  array<int, int>  $vehicleIds
     * @return array<int, array<string, mixed>>
     */
    public function summaries(array $vehicleIds): array
    {
        $result = [];
        foreach ($vehicleIds as $id) {
            $result[$id] = $this->emptySummary();
        }
        if ($vehicleIds === []) {
            return $result;
        }

        $assets = FinanceAsset::query()->whereIn('vehicle_id', $vehicleIds)->pluck('vehicle_id', 'id');
        if ($assets->isNotEmpty()) {
            $entries = FinanceEntry::query()
                ->whereIn('finance_asset_id', $assets->keys())
                ->whereIn('category', self::recordCategoryValues())
                ->orderByDesc('entry_on')
                ->orderByDesc('id')
                ->get(['id', 'finance_asset_id', 'entry_on', 'category', 'maintenance_item', 'amount_thb', 'odometer_km', 'note']);

            foreach ($entries as $entry) {
                $vehicleId = (int) $assets[$entry->finance_asset_id];
                $summary = &$result[$vehicleId];
                $record = $this->recordValues($entry);
                // Entries are newest first, so the first one of a part is its last change.
                if (in_array($record['item'], self::KEY_ITEMS, true)) {
                    $summary['items'][$record['item']] ??= $record;
                } else {
                    $summary['last_other'] ??= $record;
                }
                if (count($summary['recent']) < self::FLEET_RECENT) {
                    $summary['recent'][] = $record;
                }
                $summary['records_count']++;
                $summary['total_cost_thb'] += (int) $entry->amount_thb;
                if ($entry->odometer_km !== null) {
                    $summary['last_odometer_km'] = max((int) $summary['last_odometer_km'], (int) $entry->odometer_km);
                    $summary['mileage'] = $this->newerMileage($summary['mileage'], (int) $entry->odometer_km, (string) $record['entry_on']);
                }
                unset($summary);
            }
        }

        $readings = VehicleMileageReading::query()
            ->whereIn('vehicle_id', $vehicleIds)
            ->get(['vehicle_id', 'read_on', 'odometer_km']);
        foreach ($readings as $reading) {
            $summary = &$result[$reading->vehicle_id];
            $summary['mileage'] = $this->newerMileage(
                $summary['mileage'],
                (int) $reading->odometer_km,
                (string) $this->date($reading->getAttributes()['read_on'] ?? null),
            );
            unset($summary);
        }

        // The newest period of every kind decides whether the vehicle is covered today.
        $coverages = VehicleCoverage::query()
            ->whereIn('vehicle_id', $vehicleIds)
            ->orderByDesc('valid_until')
            ->orderByDesc('id')
            ->get(['id', 'vehicle_id', 'kind', 'valid_until']);
        foreach ($coverages as $coverage) {
            $kind = (string) $coverage->kind;
            if (! isset($result[$coverage->vehicle_id]['coverages'][$kind])) {
                $result[$coverage->vehicle_id]['coverages'][$kind] = [
                    'kind' => $kind,
                    'valid_until' => $this->date($coverage->getAttributes()['valid_until'] ?? null),
                    ...$this->status($coverage),
                ];
            }
        }
        foreach ($result as &$summary) {
            $order = array_flip(VehicleCoverage::KINDS);
            uksort($summary['coverages'], fn (string $a, string $b): int => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));
            $summary['coverages'] = array_values($summary['coverages']);
        }
        unset($summary);

        return $result;
    }

    /** @param  array{read_on: string, odometer_km: int, note: string|null}  $data */
    public function saveMileage(User $admin, Vehicle $vehicle, ?VehicleMileageReading $reading, array $data): VehicleMileageReading
    {
        if ($reading !== null) {
            abort_unless($reading->vehicle_id === (int) $vehicle->id, 404);
        }

        return DB::transaction(function () use ($admin, $vehicle, $reading, $data): VehicleMileageReading {
            $before = $reading === null ? null : $this->mileageAudit($reading);
            $reading ??= new VehicleMileageReading(['vehicle_id' => $vehicle->id, 'created_by_admin_id' => $admin->id]);
            $reading->fill($data)->save();
            $this->record($admin, $reading, $before === null ? 'vehicle.mileage.created' : 'vehicle.mileage.updated', $before, $this->mileageAudit($reading));

            return $reading;
        });
    }

    public function deleteMileage(User $admin, Vehicle $vehicle, VehicleMileageReading $reading): void
    {
        abort_unless($reading->vehicle_id === (int) $vehicle->id, 404);

        DB::transaction(function () use ($admin, $reading): void {
            $this->record($admin, $reading, 'vehicle.mileage.deleted', $this->mileageAudit($reading), null);
            $reading->delete();
        });
    }

    /**
     * The newest reading wins; on the same day the higher number does (it was taken later).
     *
     * @param  array{km: int, on: string}|null  $current
     * @return array{km: int, on: string}
     */
    private function newerMileage(?array $current, int $km, string $on): array
    {
        if ($current === null || $on > $current['on'] || ($on === $current['on'] && $km > $current['km'])) {
            return ['km' => $km, 'on' => $on];
        }

        return $current;
    }

    /** @return array<string, mixed> */
    private function mileageAudit(VehicleMileageReading $reading): array
    {
        return [
            'vehicle_id' => $reading->vehicle_id,
            'read_on' => $this->date($reading->getAttributes()['read_on'] ?? null),
            'odometer_km' => $reading->odometer_km,
            'note' => $reading->note,
        ];
    }

    public const REGISTRATION_FIELDS = ['plate_number', 'plate_number_th', 'chassis_number', 'engine_number'];

    /**
     * Saves the registration: the Latin plate (lists, search), the original Thai-script plate with its
     * province, and the chassis and engine numbers from the green book (stored upper case, no spaces).
     *
     * @param  array<string, string|null>  $data
     */
    public function setRegistration(User $admin, Vehicle $vehicle, array $data): void
    {
        $new = [];
        $old = [];
        foreach (self::REGISTRATION_FIELDS as $field) {
            $value = $this->cleanPlate($data[$field] ?? null);
            if ($value !== null && in_array($field, ['chassis_number', 'engine_number'], true)) {
                $value = mb_strtoupper(str_replace(' ', '', $value));
            }
            $new[$field] = $value;
            $old[$field] = $this->nullableString($vehicle->getAttribute($field));
        }
        if ($new === $old) {
            return;
        }

        DB::transaction(function () use ($admin, $vehicle, $new, $old): void {
            $vehicle->forceFill($new)->save();
            $this->record($admin, $vehicle, 'vehicle.registration_updated', $old, $new);
        });
    }

    private function cleanPlate(?string $plate): ?string
    {
        return $this->nullableString($plate === null ? null : trim(preg_replace('/\s+/u', ' ', $plate) ?? ''));
    }

    /** @param  array{entry_on: string, item: string, amount_thb: int, odometer_km: int|null, note: string|null}  $data */
    public function addRecord(User $admin, Vehicle $vehicle, array $data): FinanceEntry
    {
        return $this->ledger->addEntry($admin, $this->ledger->assetForVehicle($vehicle), $this->ledgerData($data));
    }

    /** @param  array{entry_on: string, item: string, amount_thb: int, odometer_km: int|null, note: string|null}  $data */
    public function updateRecord(User $admin, Vehicle $vehicle, FinanceEntry $entry, array $data): FinanceEntry
    {
        $this->assertRecordOf($vehicle, $entry);

        return $this->ledger->updateEntry($admin, $entry, $this->ledgerData($data));
    }

    /**
     * @param  array{entry_on: string, item: string, amount_thb: int, odometer_km: int|null, note: string|null}  $data
     * @return array{entry_on: string, category: string, amount_thb: int, odometer_km: int|null, note: string|null, maintenance_item: string}
     */
    private function ledgerData(array $data): array
    {
        return [
            'entry_on' => $data['entry_on'],
            'category' => self::ITEMS[$data['item']]->value,
            'amount_thb' => $data['amount_thb'],
            'odometer_km' => $data['odometer_km'],
            'note' => $data['note'],
            'maintenance_item' => $data['item'],
        ];
    }

    public function deleteRecord(User $admin, Vehicle $vehicle, FinanceEntry $entry): void
    {
        $this->assertRecordOf($vehicle, $entry);
        $this->ledger->deleteEntry($admin, $entry);
    }

    /** @param  array{kind: string, provider: string|null, policy_number: string|null, starts_on: string|null, valid_until: string, cost_thb: int, note: string|null}  $data */
    public function saveCoverage(User $admin, Vehicle $vehicle, ?VehicleCoverage $coverage, array $data): VehicleCoverage
    {
        if ($coverage !== null) {
            abort_unless($coverage->vehicle_id === (int) $vehicle->id, 404);
        }

        return DB::transaction(function () use ($admin, $vehicle, $coverage, $data): VehicleCoverage {
            $before = $coverage === null ? null : $this->coverageAudit($coverage);
            $coverage ??= new VehicleCoverage(['vehicle_id' => $vehicle->id, 'created_by_admin_id' => $admin->id]);
            $coverage->fill($data)->save();

            $this->syncCoverageEntry($admin, $vehicle, $coverage);
            $this->record($admin, $coverage, $before === null ? 'vehicle.coverage.created' : 'vehicle.coverage.updated', $before, $this->coverageAudit($coverage));

            return $coverage;
        });
    }

    public function deleteCoverage(User $admin, Vehicle $vehicle, VehicleCoverage $coverage): void
    {
        abort_unless($coverage->vehicle_id === (int) $vehicle->id, 404);

        DB::transaction(function () use ($admin, $coverage): void {
            $entry = $coverage->financeEntry;
            $this->record($admin, $coverage, 'vehicle.coverage.deleted', $this->coverageAudit($coverage), null);
            $coverage->delete();
            if ($entry !== null) {
                $this->ledger->deleteEntry($admin, $entry);
            }
        });
    }

    /** The price of a coverage lives in the ledger as one insurance_tax entry; no price, no entry. */
    private function syncCoverageEntry(User $admin, Vehicle $vehicle, VehicleCoverage $coverage): void
    {
        $entry = $coverage->financeEntry;
        if ($coverage->cost_thb <= 0) {
            if ($entry !== null) {
                $coverage->forceFill(['finance_entry_id' => null])->save();
                $this->ledger->deleteEntry($admin, $entry);
            }

            return;
        }

        $attributes = $coverage->getAttributes();
        $data = [
            'entry_on' => $this->date($attributes['starts_on'] ?? null) ?? $this->today()->toDateString(),
            'category' => FinanceCategory::InsuranceTax->value,
            'amount_thb' => (int) $coverage->cost_thb,
            'odometer_km' => null,
            'note' => mb_substr($this->coverageNote($coverage), 0, 500),
        ];

        if ($entry === null) {
            $entry = $this->ledger->addEntry($admin, $this->ledger->assetForVehicle($vehicle), $data);
            $coverage->forceFill(['finance_entry_id' => $entry->id])->save();
        } else {
            $this->ledger->updateEntry($admin, $entry, $data);
        }
    }

    private function coverageNote(VehicleCoverage $coverage): string
    {
        $label = match ($coverage->kind) {
            'insurance' => 'Insurance',
            'compulsory' => 'Compulsory insurance',
            'tax' => 'Road tax',
            default => 'Coverage',
        };
        $until = $this->date($coverage->getAttributes()['valid_until'] ?? null);

        return implode(' · ', array_filter([
            $label,
            $this->nullableString($coverage->provider),
            $this->nullableString($coverage->policy_number),
            $until === null ? null : "until {$until}",
        ]));
    }

    private function assertRecordOf(Vehicle $vehicle, FinanceEntry $entry): void
    {
        $assetId = FinanceAsset::query()->where('vehicle_id', $vehicle->id)->value('id');
        abort_unless(
            $assetId !== null
                && $entry->finance_asset_id === (int) $assetId
                && in_array($entry->category, self::RECORD_CATEGORIES, true),
            404,
        );
    }

    /** @return array<string, mixed> */
    private function recordValues(FinanceEntry $entry): array
    {
        return [
            'id' => (int) $entry->id,
            'entry_on' => $this->date($entry->getAttributes()['entry_on'] ?? null),
            'category' => $entry->category->value,
            // Entries typed on the Finance pages have no part; their category stands in (oil, tires, service, repair).
            'item' => $this->nullableString($entry->maintenance_item) ?? $entry->category->value,
            'amount_thb' => (int) $entry->amount_thb,
            'odometer_km' => $entry->odometer_km === null ? null : (int) $entry->odometer_km,
            'note' => $this->nullableString($entry->note),
        ];
    }

    /** @return array<string, mixed> */
    private function coverageValues(VehicleCoverage $coverage): array
    {
        $attributes = $coverage->getAttributes();

        return [
            'id' => (int) $coverage->id,
            'kind' => (string) $coverage->kind,
            'provider' => $this->nullableString($coverage->provider),
            'policy_number' => $this->nullableString($coverage->policy_number),
            'starts_on' => $this->date($attributes['starts_on'] ?? null),
            'valid_until' => $this->date($attributes['valid_until'] ?? null),
            'cost_thb' => (int) $coverage->cost_thb,
            'note' => $this->nullableString($coverage->note),
            'in_finance' => $coverage->finance_entry_id !== null,
            ...$this->status($coverage),
        ];
    }

    /** @return array{status: string, days_left: int} */
    private function status(VehicleCoverage $coverage): array
    {
        $until = CarbonImmutable::parse((string) $this->date($coverage->getAttributes()['valid_until'] ?? null), $this->today()->getTimezone())->startOfDay();
        $days = (int) $this->today()->diffInDays($until, false);

        return [
            'status' => $days < 0 ? 'expired' : ($days <= self::SOON_DAYS ? 'soon' : 'ok'),
            'days_left' => $days,
        ];
    }

    /** @return array<string, mixed> */
    private function coverageAudit(VehicleCoverage $coverage): array
    {
        $values = $coverage->only(['vehicle_id', 'kind', 'provider', 'policy_number', 'cost_thb', 'note', 'finance_entry_id']);
        foreach (['starts_on', 'valid_until'] as $date) {
            $values[$date] = $this->date($coverage->getAttributes()[$date] ?? null);
        }

        return $values;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('business.timezone', 'Asia/Bangkok'))->startOfDay();
    }

    private function date(mixed $raw): ?string
    {
        return $raw === null || $raw === '' ? null : substr((string) $raw, 0, 10);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function record(User $admin, Model $subject, string $action, ?array $before, ?array $after): void
    {
        $request = request();
        $this->audit->record(
            $admin,
            $subject,
            $action,
            $before,
            $after,
            null,
            $request->ip(),
            mb_substr((string) $request->userAgent(), 0, 255),
        );
    }
}
