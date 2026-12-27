<?php

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\FinanceAssetKind;
use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Shared\Enums\ActorType;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\AuditLog;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\FinanceGroup;
use App\Models\FinanceRecurring;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change to the owner's finance sheets goes through here, so each one is written to
 * the audit log with the administrator who made it and the values before and after.
 */
final class FinanceLedger
{
    public function __construct(private readonly AdminAuditService $audit) {}

    /** Fleet vehicles added after the finance tables were created get a row in the default group. */
    public function ensureVehicleRows(): void
    {
        $missing = Vehicle::query()
            ->whereNotIn('id', FinanceAsset::query()->whereNotNull('vehicle_id')->select('vehicle_id'))
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'name']);
        if ($missing->isEmpty()) {
            return;
        }

        $groupId = $this->defaultGroup()->id;
        $next = (int) FinanceAsset::query()->where('finance_group_id', $groupId)->max('sort_order');
        foreach ($missing as $vehicle) {
            $next += 10;
            // A unique vehicle_id makes a parallel request harmless: the second insert is skipped.
            FinanceAsset::query()->insertOrIgnore([
                'finance_group_id' => $groupId,
                'vehicle_id' => $vehicle->id,
                'kind' => FinanceAssetKind::Vehicle->value,
                'label' => mb_substr((string) $vehicle->name, 0, 120),
                'sort_order' => $next,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function assetForVehicle(Vehicle $vehicle): FinanceAsset
    {
        $this->ensureVehicleRows();

        return FinanceAsset::query()->where('vehicle_id', $vehicle->id)->firstOrFail();
    }

    /** @param  array{name: string, in_owner_balance: bool, owner_share_percent: int, color: string|null}  $data */
    public function saveGroup(User $admin, ?FinanceGroup $group, array $data): FinanceGroup
    {
        return DB::transaction(function () use ($admin, $group, $data): FinanceGroup {
            if ($group === null) {
                $group = FinanceGroup::query()->create([
                    ...$data,
                    'sort_order' => (int) FinanceGroup::query()->max('sort_order') + 10,
                ]);
                $this->record($admin, $group, 'finance.group.created', null, $this->groupValues($group));

                return $group;
            }

            $before = $this->groupValues($group);
            $group->update($data);
            $this->record($admin, $group, 'finance.group.updated', $before, $this->groupValues($group));

            return $group;
        });
    }

    public function deleteGroup(User $admin, FinanceGroup $group): void
    {
        DB::transaction(function () use ($admin, $group): void {
            if ($group->assets()->exists()) {
                throw ValidationException::withMessages(['group' => 'Move the rows of this group to another group first.']);
            }
            if (FinanceGroup::query()->count() <= 1) {
                throw ValidationException::withMessages(['group' => 'At least one group must stay.']);
            }
            $this->record($admin, $group, 'finance.group.deleted', $this->groupValues($group), null);
            $group->delete();
        });
    }

    /**
     * A new row is never linked to a fleet vehicle here: fleet rows are created by
     * ensureVehicleRows(). New rows are sold bikes, cars outside the bot or EXTRA-type rows.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveAsset(User $admin, ?FinanceAsset $asset, array $data): FinanceAsset
    {
        return DB::transaction(function () use ($admin, $asset, $data): FinanceAsset {
            if ($asset === null) {
                $groupId = (int) $data['finance_group_id'];
                $asset = FinanceAsset::query()->create([
                    ...$data,
                    'vehicle_id' => null,
                    'sort_order' => (int) FinanceAsset::query()->where('finance_group_id', $groupId)->max('sort_order') + 10,
                ]);
                $this->record($admin, $asset, 'finance.row.created', null, $this->assetValues($asset));

                return $asset;
            }

            $before = $this->assetValues($asset);
            if ((int) $data['finance_group_id'] !== $asset->finance_group_id) {
                // A row moved to another group goes to the end of that group.
                $data['sort_order'] = (int) FinanceAsset::query()->where('finance_group_id', $data['finance_group_id'])->max('sort_order') + 10;
            }
            // A fleet row always stays a vehicle row.
            if ($asset->vehicle_id !== null) {
                $data['kind'] = FinanceAssetKind::Vehicle->value;
            }
            $asset->update($data);
            $this->record($admin, $asset, 'finance.row.updated', $before, $this->assetValues($asset));

            return $asset;
        });
    }

    public function moveAsset(User $admin, FinanceAsset $asset, int $step): void
    {
        DB::transaction(function () use ($admin, $asset, $step): void {
            $rows = FinanceAsset::query()
                ->where('finance_group_id', $asset->finance_group_id)
                ->orderBy('sort_order')->orderBy('id')
                ->lockForUpdate()
                ->get(['id', 'sort_order'])
                ->values();
            $index = $rows->search(fn (FinanceAsset $row): bool => $row->id === $asset->id);
            $target = $index === false ? null : $index + ($step < 0 ? -1 : 1);
            if ($target === null || $target < 0 || $target >= $rows->count()) {
                return;
            }

            $ordered = $rows->all();
            [$ordered[$index], $ordered[$target]] = [$ordered[$target], $ordered[$index]];
            foreach ($ordered as $position => $row) {
                FinanceAsset::query()->whereKey($row->id)->update(['sort_order' => ($position + 1) * 10]);
            }
            $this->record($admin, $asset, 'finance.row.moved', ['position' => $index + 1], ['position' => $target + 1]);
        });
    }

    public function deleteAsset(User $admin, FinanceAsset $asset): void
    {
        DB::transaction(function () use ($admin, $asset): void {
            if ($asset->vehicle_id !== null) {
                throw ValidationException::withMessages(['row' => 'A fleet vehicle row cannot be removed here.']);
            }
            if ($asset->entries()->exists()) {
                throw ValidationException::withMessages(['row' => 'This row has amounts. Remove them first.']);
            }
            if ($asset->recurring()->exists()) {
                throw ValidationException::withMessages(['row' => 'This row has monthly payments. Remove them first.']);
            }
            $this->record($admin, $asset, 'finance.row.deleted', $this->assetValues($asset), null);
            $asset->delete();
        });
    }

    public function setPurchase(User $admin, FinanceAsset $asset, ?int $price, ?string $date): void
    {
        DB::transaction(function () use ($admin, $asset, $price, $date): void {
            $before = $this->assetValues($asset);
            $asset->update(['purchase_price_thb' => $price, 'purchased_on' => $date]);
            $this->record($admin, $asset, 'finance.row.purchase_updated', $before, $this->assetValues($asset));
        });
    }

    /** @param  array{entry_on: string, category: string, amount_thb: int, odometer_km?: int|null, note?: string|null, maintenance_item?: string|null}  $data */
    public function addEntry(User $admin, FinanceAsset $asset, array $data): FinanceEntry
    {
        return DB::transaction(function () use ($admin, $asset, $data): FinanceEntry {
            $entry = FinanceEntry::query()->create([
                ...$this->entryData($data),
                'finance_asset_id' => $asset->id,
                'source' => 'manual',
                'created_by_admin_id' => $admin->id,
            ]);
            $this->record($admin, $entry, 'finance.entry.created', null, $this->entryValues($entry));

            return $entry;
        });
    }

    /** @param  array{entry_on: string, category: string, amount_thb: int, odometer_km?: int|null, note?: string|null, maintenance_item?: string|null}  $data */
    public function updateEntry(User $admin, FinanceEntry $entry, array $data): FinanceEntry
    {
        return DB::transaction(function () use ($admin, $entry, $data): FinanceEntry {
            $before = $this->entryValues($entry);
            $entry->update($this->entryData($data));
            $this->record($admin, $entry, 'finance.entry.updated', $before, $this->entryValues($entry));

            return $entry;
        });
    }

    public function deleteEntry(User $admin, FinanceEntry $entry): void
    {
        DB::transaction(function () use ($admin, $entry): void {
            $this->record($admin, $entry, 'finance.entry.deleted', $this->entryValues($entry), null);
            $entry->delete();
        });
    }

    /** @param  array{finance_asset_id: int, category: string, amount_thb: int, day_of_month: int, starts_on: string, ends_on: string|null, note: string|null}  $data */
    public function saveRecurring(User $admin, ?FinanceRecurring $plan, array $data): FinanceRecurring
    {
        $plan = DB::transaction(function () use ($admin, $plan, $data): FinanceRecurring {
            FinanceCategory::from($data['category']);
            if ($plan === null) {
                $plan = FinanceRecurring::query()->create([...$data, 'created_by_admin_id' => $admin->id]);
                $this->record($admin, $plan, 'finance.recurring.created', null, $this->recurringValues($plan));

                return $plan;
            }

            // Changing a plan only changes the payments still to come; posted entries stay as they are.
            $before = $this->recurringValues($plan);
            $plan->update($data);
            $this->record($admin, $plan, 'finance.recurring.updated', $before, $this->recurringValues($plan));

            return $plan;
        });

        $this->postDueRecurring();

        return $plan;
    }

    public function deleteRecurring(User $admin, FinanceRecurring $plan): void
    {
        DB::transaction(function () use ($admin, $plan): void {
            $this->record($admin, $plan, 'finance.recurring.deleted', $this->recurringValues($plan), null);
            $plan->delete();
        });
    }

    /**
     * Adds the entries of monthly plans that are due by today. A plan never fills months before
     * the day it was set up: that history comes from typing or the Excel import. A day past the end
     * of a short month (31 in February) falls on the month's last day.
     */
    public function postDueRecurring(?CarbonImmutable $today = null): int
    {
        $timezone = (string) config('business.timezone');
        $today = ($today ?? CarbonImmutable::now($timezone))->setTimezone($timezone)->startOfDay();
        $posted = 0;

        $plans = FinanceRecurring::query()->whereDate('starts_on', '<=', $today->toDateString())->orderBy('id')->get();
        foreach ($plans as $plan) {
            $startsOn = CarbonImmutable::parse(substr((string) $plan->getRawOriginal('starts_on'), 0, 10), $timezone);
            $createdOn = CarbonImmutable::parse((string) $plan->getRawOriginal('created_at'))->setTimezone($timezone)->startOfDay();
            $from = $startsOn->greaterThan($createdOn) ? $startsOn : $createdOn;
            $endsRaw = $plan->getRawOriginal('ends_on');
            $until = $endsRaw === null ? $today : CarbonImmutable::parse(substr((string) $endsRaw, 0, 10), $timezone);
            if ($until->greaterThan($today)) {
                $until = $today;
            }

            for ($month = $from->startOfMonth(); $month->lessThanOrEqualTo($until); $month = $month->addMonthNoOverflow()) {
                $due = $month->setDay(min($plan->day_of_month, $month->daysInMonth));
                if ($due->lessThan($from) || $due->greaterThan($until)) {
                    continue;
                }
                if ($this->postRecurringEntry($plan, $due->toDateString())) {
                    $posted++;
                }
            }
        }

        return $posted;
    }

    private function postRecurringEntry(FinanceRecurring $plan, string $date): bool
    {
        if (FinanceEntry::query()->where('recurring_id', $plan->id)->whereDate('entry_on', $date)->exists()) {
            return false;
        }

        try {
            return DB::transaction(function () use ($plan, $date): bool {
                $entry = FinanceEntry::query()->create([
                    ...$this->entryData([
                        'entry_on' => $date,
                        'category' => $plan->category->value,
                        'amount_thb' => $plan->amount_thb,
                        'note' => $plan->note,
                    ]),
                    'finance_asset_id' => $plan->finance_asset_id,
                    'source' => 'recurring',
                    'recurring_id' => $plan->id,
                    'created_by_admin_id' => null,
                ]);
                AuditLog::query()->create([
                    'actor_type' => ActorType::System,
                    'subject_type' => FinanceEntry::class,
                    'subject_id' => (string) $entry->getRouteKey(),
                    'action' => 'finance.entry.created',
                    'new_values' => [...$this->entryValues($entry), 'recurring_id' => $plan->id],
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Another run posted the same day a moment earlier.
            return false;
        }
    }

    private function defaultGroup(): FinanceGroup
    {
        return FinanceGroup::query()->where('in_owner_balance', true)->orderBy('sort_order')->orderBy('id')->first()
            ?? FinanceGroup::query()->orderBy('sort_order')->orderBy('id')->first()
            ?? FinanceGroup::query()->create(['name' => 'My fleet', 'in_owner_balance' => true, 'owner_share_percent' => 100, 'sort_order' => 0]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function entryData(array $data): array
    {
        $category = FinanceCategory::from((string) $data['category']);

        $values = [
            'entry_on' => $data['entry_on'],
            'category' => $category->value,
            'direction' => $category->direction()->value,
            'amount_thb' => (int) $data['amount_thb'],
            'odometer_km' => $data['odometer_km'] ?? null,
            'note' => $data['note'] ?? null,
        ];
        // Only the vehicle Maintenance block sends the part; edits from the finance sheets keep it.
        if (array_key_exists('maintenance_item', $data)) {
            $values['maintenance_item'] = $data['maintenance_item'];
        }

        return $values;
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

    /** @return array<string, mixed> */
    private function groupValues(FinanceGroup $group): array
    {
        return $group->only(['name', 'in_owner_balance', 'owner_share_percent', 'color']);
    }

    /** @return array<string, mixed> */
    private function assetValues(FinanceAsset $asset): array
    {
        $values = $asset->only(['finance_group_id', 'vehicle_id', 'label', 'fleet_number', 'row_color', 'purchase_price_thb', 'appraised_value_thb', 'sold_price_thb']);
        foreach (['purchased_on', 'sold_on'] as $date) {
            $raw = $asset->getAttributes()[$date] ?? null;
            $values[$date] = $raw === null ? null : substr((string) $raw, 0, 10);
        }
        $values['kind'] = $asset->kind->value;

        return $values;
    }

    /** @return array<string, mixed> */
    private function entryValues(FinanceEntry $entry): array
    {
        return [
            'finance_asset_id' => $entry->finance_asset_id,
            'entry_on' => substr((string) ($entry->getAttributes()['entry_on'] ?? ''), 0, 10),
            'category' => $entry->category->value,
            'amount_thb' => $entry->amount_thb,
            'odometer_km' => $entry->odometer_km,
            'note' => $entry->note,
            ...($entry->maintenance_item === null ? [] : ['maintenance_item' => $entry->maintenance_item]),
        ];
    }

    /** @return array<string, mixed> */
    private function recurringValues(FinanceRecurring $plan): array
    {
        $values = $plan->only(['finance_asset_id', 'amount_thb', 'day_of_month', 'note']);
        $values['category'] = $plan->category->value;
        foreach (['starts_on', 'ends_on'] as $date) {
            $raw = $plan->getAttributes()[$date] ?? null;
            $values[$date] = $raw === null ? null : substr((string) $raw, 0, 10);
        }

        return $values;
    }
}
