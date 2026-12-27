<?php

namespace App\Http\Controllers\Vehicles;

use App\Domain\Vehicles\Services\VehicleMaintenanceService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Models\FinanceEntry;
use App\Models\Vehicle;
use App\Models\VehicleCoverage;
use App\Models\VehicleMileageReading;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Maintenance block on the vehicle page: plate, service log, insurance and road tax.
 * Fleet routes need the 'manage' capability; deletions also need delete_records (EnsureAdminMayDelete).
 */
class VehicleMaintenanceController extends Controller
{
    use HandlesAdminContext;

    public function __construct(private readonly VehicleMaintenanceService $maintenance) {}

    public function updatePlate(Request $request, Vehicle $vehicle): RedirectResponse
    {
        /** @var array<string, string|null> $data */
        $data = $request->validate([
            'plate_number' => ['nullable', 'string', 'max:40'],
            'plate_number_th' => ['nullable', 'string', 'max:80'],
            'chassis_number' => ['nullable', 'string', 'max:40'],
            'engine_number' => ['nullable', 'string', 'max:40'],
        ]);
        $this->maintenance->setRegistration($this->admin($request), $vehicle, $data);

        return back();
    }

    public function storeMileage(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->maintenance->saveMileage($this->admin($request), $vehicle, null, $this->mileageData($request));

        return back();
    }

    public function updateMileage(Request $request, Vehicle $vehicle, VehicleMileageReading $reading): RedirectResponse
    {
        $this->maintenance->saveMileage($this->admin($request), $vehicle, $reading, $this->mileageData($request));

        return back();
    }

    public function destroyMileage(Request $request, Vehicle $vehicle, VehicleMileageReading $reading): RedirectResponse
    {
        $this->maintenance->deleteMileage($this->admin($request), $vehicle, $reading);

        return back();
    }

    /** @return array{read_on: string, odometer_km: int, note: string|null} */
    private function mileageData(Request $request): array
    {
        $data = $request->validate([
            'read_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
            'odometer_km' => ['required', 'integer', 'min:0', 'max:2000000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return [
            'read_on' => (string) $data['read_on'],
            'odometer_km' => (int) $data['odometer_km'],
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
        ];
    }

    public function storeRecord(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->maintenance->addRecord($this->admin($request), $vehicle, $this->recordData($request));

        return back();
    }

    public function updateRecord(Request $request, Vehicle $vehicle, FinanceEntry $entry): RedirectResponse
    {
        $this->maintenance->updateRecord($this->admin($request), $vehicle, $entry, $this->recordData($request));

        return back();
    }

    public function destroyRecord(Request $request, Vehicle $vehicle, FinanceEntry $entry): RedirectResponse
    {
        $this->maintenance->deleteRecord($this->admin($request), $vehicle, $entry);

        return back();
    }

    public function storeCoverage(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $this->maintenance->saveCoverage($this->admin($request), $vehicle, null, $this->coverageData($request));

        return back();
    }

    public function updateCoverage(Request $request, Vehicle $vehicle, VehicleCoverage $coverage): RedirectResponse
    {
        $this->maintenance->saveCoverage($this->admin($request), $vehicle, $coverage, $this->coverageData($request));

        return back();
    }

    public function destroyCoverage(Request $request, Vehicle $vehicle, VehicleCoverage $coverage): RedirectResponse
    {
        $this->maintenance->deleteCoverage($this->admin($request), $vehicle, $coverage);

        return back();
    }

    /** @return array{entry_on: string, item: string, amount_thb: int, odometer_km: int|null, note: string|null} */
    private function recordData(Request $request): array
    {
        $data = $request->validate([
            'entry_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
            'item' => ['required', Rule::in(array_keys(VehicleMaintenanceService::ITEMS))],
            'amount_thb' => ['required', 'integer', 'min:0', 'max:100000000'],
            'odometer_km' => ['nullable', 'integer', 'min:0', 'max:2000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return [
            'entry_on' => (string) $data['entry_on'],
            'item' => (string) $data['item'],
            'amount_thb' => (int) $data['amount_thb'],
            'odometer_km' => isset($data['odometer_km']) ? (int) $data['odometer_km'] : null,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
        ];
    }

    /** @return array{kind: string, provider: string|null, policy_number: string|null, starts_on: string|null, valid_until: string, cost_thb: int, note: string|null} */
    private function coverageData(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(VehicleCoverage::KINDS)],
            'provider' => ['nullable', 'string', 'max:120'],
            'policy_number' => ['nullable', 'string', 'max:80'],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01'],
            'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2101-01-01', ...($request->filled('starts_on') ? ['after_or_equal:starts_on'] : [])],
            'cost_thb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $text = fn (string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        return [
            'kind' => (string) $data['kind'],
            'provider' => $text('provider'),
            'policy_number' => $text('policy_number'),
            'starts_on' => $data['starts_on'] ?? null,
            'valid_until' => (string) $data['valid_until'],
            'cost_thb' => (int) ($data['cost_thb'] ?? 0),
            'note' => $text('note'),
        ];
    }
}
