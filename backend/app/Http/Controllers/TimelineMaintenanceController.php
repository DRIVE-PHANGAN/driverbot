<?php

namespace App\Http\Controllers;

use App\Domain\Availability\Services\MaintenanceService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Models\VehicleOccupancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TimelineMaintenanceController extends Controller
{
    public function store(Request $request, MaintenanceService $service): RedirectResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'label' => ['required', 'string', 'max:255'],
        ]);
        try {
            $service->create((int) $data['vehicle_id'], $data['starts_on'], $data['ends_on'], $data['label'],
                BookingActor::admin($request->user()->id), $request->attributes->get('request_id'));
        } catch (BookingException $exception) {
            throw ValidationException::withMessages(['maintenance' => $exception->getMessage()])->status($exception->httpStatus);
        }

        return back();
    }

    public function destroy(Request $request, VehicleOccupancy $occupancy, MaintenanceService $service): RedirectResponse
    {
        try {
            $service->remove($occupancy, BookingActor::admin($request->user()->id), $request->attributes->get('request_id'));
        } catch (BookingException $exception) {
            throw ValidationException::withMessages(['maintenance' => $exception->getMessage()])->status($exception->httpStatus);
        }

        return back();
    }
}
