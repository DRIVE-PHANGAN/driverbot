<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Queries\FinanceYearSheet;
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
    public function __invoke(Request $request, FinanceYearSheet $sheet): Response
    {
        $data = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'type' => ['nullable', Rule::in(['all', ...array_map(fn (VehicleType $type): string => $type->value, VehicleType::cases())])],
        ]);
        $today = CarbonImmutable::now((string) config('business.timezone'))->startOfDay();
        $year = (int) ($data['year'] ?? $today->year);
        $type = $data['type'] ?? VehicleType::Scooter->value;

        return Inertia::render('finance/YearSheet', [
            'sheet' => $sheet->build($year, $type === 'all' ? null : $type),
            'filters' => ['year' => $year, 'type' => $type],
            'today' => $today->toDateString(),
        ]);
    }
}
