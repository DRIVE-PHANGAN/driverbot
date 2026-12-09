<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleFinanceProfile;
use App\Models\VehicleServiceRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Owner-entered money facts per vehicle; every route here requires the view_finance capability. */
class VehicleFinanceController extends Controller
{
    public function updatePurchase(Request $request, Vehicle $vehicle): RedirectResponse
    {
        $data = $request->validate([
            'purchase_price_thb' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'purchased_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        VehicleFinanceProfile::query()->updateOrCreate(
            ['vehicle_id' => $vehicle->id],
            [
                'purchase_price_thb' => $data['purchase_price_thb'] ?? null,
                'purchased_on' => $data['purchased_on'] ?? null,
            ],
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

        VehicleServiceRecord::query()->create([
            ...$data,
            'vehicle_id' => $vehicle->id,
            'created_by_admin_id' => $request->user()?->id,
        ]);

        return back();
    }

    public function destroyServiceRecord(VehicleServiceRecord $record): RedirectResponse
    {
        $record->delete();

        return back();
    }
}
