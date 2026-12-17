<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingGroupService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Several bikes for one customer: add a bike to a pending request, confirm all bikes at once. */
class BookingGroupController extends Controller
{
    use HandlesBookingFailures;

    public function store(Request $request, Booking $booking, BookingGroupService $groups): RedirectResponse
    {
        $data = $request->validate(['vehicle_id' => ['required', 'integer', 'exists:vehicles,id']]);

        try {
            $groups->addVehicle($booking, (int) $data['vehicle_id'], BookingActor::admin($this->adminFrom($request)->id), $this->requestId($request));
        } catch (BookingException|PricingException $exception) {
            $this->throwAsValidation($exception, 'vehicle');
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Bike added to the booking.']);

        return $this->bookingShowRedirect($request, $booking);
    }

    public function approve(Request $request, Booking $booking, BookingGroupService $groups): RedirectResponse
    {
        try {
            $groups->approve($booking, BookingActor::admin($this->adminFrom($request)->id), $this->requestId($request));
        } catch (BookingException $exception) {
            $this->throwAsValidation($exception, 'action');
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'All bikes in the booking approved.']);

        return $this->bookingActionRedirect($request, $booking);
    }
}
