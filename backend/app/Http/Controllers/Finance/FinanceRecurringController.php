<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Finance\Services\FinanceLedger;
use App\Http\Controllers\Controller;
use App\Models\FinanceRecurring;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Monthly payments such as instalments; access is enforced by view_finance. */
class FinanceRecurringController extends Controller
{
    public function __construct(private readonly FinanceLedger $ledger) {}

    public function store(Request $request): RedirectResponse
    {
        $this->ledger->saveRecurring($this->admin($request), null, $this->data($request));

        return back();
    }

    public function update(Request $request, FinanceRecurring $plan): RedirectResponse
    {
        $this->ledger->saveRecurring($this->admin($request), $plan, $this->data($request));

        return back();
    }

    public function destroy(Request $request, FinanceRecurring $plan): RedirectResponse
    {
        $this->ledger->deleteRecurring($this->admin($request), $plan);

        return back();
    }

    /** @return array{finance_asset_id: int, category: string, amount_thb: int, day_of_month: int, starts_on: string, ends_on: string|null, note: string|null} */
    private function data(Request $request): array
    {
        $data = $request->validate([
            'finance_asset_id' => ['required', 'integer', Rule::exists('finance_assets', 'id')],
            'category' => ['required', Rule::in(FinanceCategory::values())],
            'amount_thb' => ['required', 'integer', 'min:1', 'max:100000000'],
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before:2101-01-01'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return [
            'finance_asset_id' => (int) $data['finance_asset_id'],
            'category' => (string) $data['category'],
            'amount_thb' => (int) $data['amount_thb'],
            'day_of_month' => (int) $data['day_of_month'],
            'starts_on' => (string) $data['starts_on'],
            'ends_on' => isset($data['ends_on']) ? (string) $data['ends_on'] : null,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
        ];
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
