<?php

namespace App\Http\Controllers\Finance;

use App\Domain\Finance\Enums\FinanceCategory;
use App\Domain\Finance\Services\FinanceLedger;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The overview's quick forms per fleet vehicle. They write to the vehicle's finance row;
 * every route here requires the view_finance capability.
 */
class VehicleFinanceController extends Controller
{
    public function __construct(private readonly FinanceLedger $ledger) {}

    public function updatePurchase(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $data = $request->validate([
            'purchase_price_thb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'purchased_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $this->ledger->setPurchase(
            $this->admin($request),
            $this->ledger->assetForVehicle($vehicle),
            isset($data['purchase_price_thb']) ? (int) $data['purchase_price_thb'] : null,
            $data['purchased_on'] ?? null,
        );

        return back();
    }

    public function storeServiceRecord(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $data = $request->validate([
            'performed_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:255'],
            'cost_thb' => ['required', 'integer', 'min:0', 'max:100000000'],
        ]);

        $this->ledger->addEntry($this->admin($request), $this->ledger->assetForVehicle($vehicle), [
            'entry_on' => (string) $data['performed_on'],
            'category' => FinanceCategory::Service->value,
            'amount_thb' => (int) $data['cost_thb'],
            'note' => trim((string) $data['description']),
        ]);

        return back();
    }

    private function admin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
