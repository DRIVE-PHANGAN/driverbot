<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Queries\FinanceYearSheet;
use App\Domain\Finance\Services\FinanceLedger;
use App\Domain\Finance\Support\FinanceScope;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Spreadsheet-like year view of the private finance area; access is enforced by view_finance. */
class FinanceYearSheetController extends Controller
{
    public function __invoke(Request $request, FinanceYearSheet $sheet, FinanceLedger $ledger): Response
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'type' => ['nullable', Rule::in(['all', ...array_map(fn (VehicleType $type): string => $type->value, VehicleType::cases())])],
            'group' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array($value, [FinanceYearSheet::GROUP_OWNER, FinanceYearSheet::GROUP_ALL], true) && ! ctype_digit((string) $value)) {
                    $fail('The selected group is invalid.');
                }
            }],
        ]);
        $ledger->ensureVehicleRows();
        $today = CarbonImmutable::now((string) config('business.timezone'))->startOfDay();
        $year = (int) ($data['year'] ?? $today->year);
        $type = $data['type'] ?? 'all';
        $group = (string) ($data['group'] ?? FinanceYearSheet::GROUP_OWNER);

        return Inertia::render('finance/YearSheet', [
            'sheet' => $sheet->build($year, $type === 'all' ? null : $type, $group, FinanceScope::everything()),
            'groups' => $sheet->groups(),
            'filters' => ['year' => $year, 'type' => $type, 'group' => $group],
            'today' => $today->toDateString(),
        ]);
    }
}
