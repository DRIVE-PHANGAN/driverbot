<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Queries\VehicleFinanceReport;
use App\Domain\Finance\Services\FinanceLedger;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Private owner dashboard; access is enforced by the view_finance capability. */
class FinanceDashboardController extends Controller
{
    public function __invoke(Request $request, VehicleFinanceReport $report, FinanceLedger $ledger): Response
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'type' => ['nullable', Rule::in(['all', ...array_map(fn (VehicleType $type): string => $type->value, VehicleType::cases())])],
        ]);
        $ledger->ensureVehicleRows();
        $today = CarbonImmutable::now((string) config('business.timezone'))->startOfDay();
        $from = CarbonImmutable::parse($data['from'] ?? $today->startOfMonth()->toDateString(), 'UTC');
        $to = CarbonImmutable::parse($data['to'] ?? $today->endOfMonth()->toDateString(), 'UTC');
        if ($to->lessThan($from)) {
            $to = $from;
        }
        // Keep one report bounded; ten years is far beyond any real comparison.
        if ($from->diffInDays($to) > 3660) {
            $to = $from->addDays(3660);
        }
        $type = $data['type'] ?? VehicleType::Scooter->value;

        return Inertia::render('finance/Index', [
            'report' => $report->build($from, $to, $type === 'all' ? null : $type),
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'type' => $type],
            'today' => $today->toDateString(),
        ]);
    }
}
