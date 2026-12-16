<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Finance\Services\FinanceLedger;
use App\Http\Controllers\Controller;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Amounts in the cells of the finance sheets; access is enforced by view_finance. */
class FinanceEntryController extends Controller
{
    public function __construct(private readonly FinanceLedger $ledger) {}

    public function store(Request $request, FinanceAsset $asset): RedirectResponse
    {
        $this->ledger->addEntry($this->admin($request), $asset, $this->data($request));

        return back();
    }

    public function update(Request $request, FinanceEntry $entry): RedirectResponse
    {
        $this->ledger->updateEntry($this->admin($request), $entry, $this->data($request));

        return back();
    }

    public function destroy(Request $request, FinanceEntry $entry): RedirectResponse
    {
        $this->ledger->deleteEntry($this->admin($request), $entry);

        return back();
    }

    /** @return array{entry_on: string, category: string, amount_thb: int, odometer_km: int|null, note: string|null} */
    private function data(Request $request): array
    {
        $data = $request->validate([
            'entry_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
            'category' => ['required', Rule::in(FinanceCategory::values())],
            'amount_thb' => ['required', 'integer', 'min:0', 'max:100000000'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:2000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return [
            'entry_on' => (string) $data['entry_on'],
            'category' => (string) $data['category'],
            'amount_thb' => (int) $data['amount_thb'],
            'odometer_km' => isset($data['odometer_km']) ? (int) $data['odometer_km'] : null,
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
