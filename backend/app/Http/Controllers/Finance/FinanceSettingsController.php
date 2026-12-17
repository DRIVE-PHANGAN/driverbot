<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Enums\FinanceAssetKind;
use App\Domain\Finance\Services\FinanceLedger;
use App\Http\Controllers\Controller;
use App\Models\FinanceAsset;
use App\Models\FinanceGroup;
use App\Models\FinanceRecurring;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Finance groups and sheet rows, set up by the owner himself; access is enforced by view_finance. */
class FinanceSettingsController extends Controller
{
    private const COLOR = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];

    public function __construct(private readonly FinanceLedger $ledger) {}

    public function index(): Response
    {
        $this->ledger->ensureVehicleRows();

        $groups = FinanceGroup::query()->withCount('assets')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (FinanceGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'in_owner_balance' => $group->in_owner_balance,
                'owner_share_percent' => $group->owner_share_percent,
                'color' => $group->color,
                'rows' => (int) $group->getAttribute('assets_count'),
            ])->values();

        $rows = FinanceAsset::query()
            ->with('vehicle:id,name,external_code,type,is_active,archived_at')
            ->withCount(['entries', 'recurring'])
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn (FinanceAsset $asset): array => [
                'id' => $asset->id,
                'group_id' => $asset->finance_group_id,
                'vehicle' => $asset->vehicle === null ? null : [
                    'id' => $asset->vehicle->id,
                    'name' => (string) $asset->vehicle->name,
                    'code' => (string) $asset->vehicle->external_code,
                    'type' => (string) $asset->vehicle->getRawOriginal('type'),
                    'active' => (bool) $asset->vehicle->is_active && $asset->vehicle->archived_at === null,
                ],
                'kind' => $asset->kind->value,
                'label' => $asset->label,
                'fleet_number' => $asset->fleet_number,
                'row_color' => $asset->row_color,
                'appraised_value_thb' => $asset->appraised_value_thb === null ? null : (int) $asset->appraised_value_thb,
                'sold_on' => $this->date($asset->getRawOriginal('sold_on')),
                'sold_price_thb' => $asset->sold_price_thb === null ? null : (int) $asset->sold_price_thb,
                'entries' => (int) $asset->getAttribute('entries_count'),
                'plans' => (int) $asset->getAttribute('recurring_count'),
            ])->values();

        $recurring = FinanceRecurring::query()->orderBy('day_of_month')->orderBy('id')->get()
            ->map(fn (FinanceRecurring $plan): array => [
                'id' => $plan->id,
                'row_id' => $plan->finance_asset_id,
                'category' => $plan->category->value,
                'amount_thb' => $plan->amount_thb,
                'day_of_month' => $plan->day_of_month,
                'starts_on' => (string) $this->date($plan->getRawOriginal('starts_on')),
                'ends_on' => $this->date($plan->getRawOriginal('ends_on')),
                'note' => $plan->note,
            ])->values();

        return Inertia::render('finance/Settings', ['groups' => $groups, 'rows' => $rows, 'recurring' => $recurring]);
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $this->ledger->saveGroup($this->admin($request), null, $this->groupData($request));

        return back();
    }

    public function updateGroup(Request $request, FinanceGroup $group): RedirectResponse
    {
        $this->ledger->saveGroup($this->admin($request), $group, $this->groupData($request));

        return back();
    }

    public function destroyGroup(Request $request, FinanceGroup $group): RedirectResponse
    {
        $this->ledger->deleteGroup($this->admin($request), $group);

        return back();
    }

    public function storeRow(Request $request): RedirectResponse
    {
        $this->ledger->saveAsset($this->admin($request), null, $this->rowData($request));

        return back();
    }

    public function updateRow(Request $request, FinanceAsset $asset): RedirectResponse
    {
        $this->ledger->saveAsset($this->admin($request), $asset, $this->rowData($request));

        return back();
    }

    public function moveRow(Request $request, FinanceAsset $asset): RedirectResponse
    {
        $data = $request->validate(['step' => ['required', 'integer', Rule::in([-1, 1])]]);
        $this->ledger->moveAsset($this->admin($request), $asset, (int) $data['step']);

        return back();
    }

    public function destroyRow(Request $request, FinanceAsset $asset): RedirectResponse
    {
        $this->ledger->deleteAsset($this->admin($request), $asset);

        return back();
    }

    /** @return array{name: string, in_owner_balance: bool, owner_share_percent: int, color: string|null} */
    private function groupData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'in_owner_balance' => ['required', 'boolean'],
            'owner_share_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'color' => self::COLOR,
        ]);

        return [
            'name' => trim((string) $data['name']),
            'in_owner_balance' => (bool) $data['in_owner_balance'],
            'owner_share_percent' => (int) $data['owner_share_percent'],
            'color' => $data['color'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function rowData(Request $request): array
    {
        $money = ['nullable', 'integer', 'min:0', 'max:100000000'];
        $data = $request->validate([
            'finance_group_id' => ['required', 'integer', Rule::exists('finance_groups', 'id')],
            'kind' => ['required', Rule::enum(FinanceAssetKind::class)],
            'label' => ['required', 'string', 'max:120'],
            'fleet_number' => ['nullable', 'string', 'max:16'],
            'row_color' => self::COLOR,
            'appraised_value_thb' => $money,
            'sold_on' => ['nullable', 'date_format:Y-m-d'],
            'sold_price_thb' => $money,
        ]);
        $data['label'] = trim((string) $data['label']);

        return $data;
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function date(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }
}
