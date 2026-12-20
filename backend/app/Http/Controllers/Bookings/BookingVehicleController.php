<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingVehicleData;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\UpdateBookingVehicleRequest;
use App\Models\Booking;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BookingVehicleController extends Controller
{
    use HandlesBookingFailures;

    /** Only vehicles in service and free for the booking's own period, each with a fresh quote. */
    public function options(Request $request, Booking $booking, BookingAvailabilityService $availability, PricingService $pricing): JsonResponse
    {
        $startsOn = $booking->starts_on->format('Y-m-d');
        $endsOn = $booking->ends_on->format('Y-m-d');
        $pickupTime = $booking->getRawOriginal('pickup_time');
        $returnTime = $booking->getRawOriginal('return_time');
        $period = RentalPeriod::fromStrings($startsOn, $endsOn, (string) config('business.timezone'));
        $adminId = (int) $request->user()?->id;

        $vehicles = Vehicle::query()
            ->where('is_active', true)->whereNull('archived_at')->whereKeyNot($booking->vehicle_id)
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(function (Vehicle $vehicle) use ($availability, $pricing, $booking, $startsOn, $endsOn, $pickupTime, $returnTime, $period, $adminId): array {
                $available = $availability->isAvailable($vehicle, $startsOn, $endsOn, $booking->id,
                    is_string($pickupTime) ? $pickupTime : null, is_string($returnTime) ? $returnTime : null);
                $quote = null;
                if ($available) {
                    try {
                        $quote = $pricing->quoteForPolicyOverride($vehicle, $period, $adminId);
                    } catch (BookingException|PricingException) {
                        $quote = null;
                    }
                }

                return [
                    'id' => (int) $vehicle->id,
                    'name' => (string) $vehicle->name,
                    'type' => (string) $vehicle->getRawOriginal('type'),
                    'inventory_code' => $vehicle->inventory_code,
                    'icon_url' => app(VehicleIconService::class)->url($vehicle),
                    'available' => $available,
                    'quote' => $quote === null ? null : [
                        'final_total' => $quote->finalTotal,
                        'currency' => $quote->currency,
                        'total_days' => $quote->totalDays,
                    ],
                ];
            })
            ->filter(fn (array $vehicle): bool => $vehicle['available'])
            ->values();

        return response()->json(['data' => $vehicles]);
    }

    public function update(UpdateBookingVehicleRequest $request, Booking $booking, BookingService $bookings): RedirectResponse
    {
        $data = $request->validated();

        try {
            $bookings->changeVehicle(
                $booking,
                new ChangeBookingVehicleData((int) $data['vehicle_id'], $data['price_mode'] === 'new'),
                BookingActor::admin($this->adminFrom($request)->id),
                $this->requestId($request),
            );
        } catch (BookingException|PricingException $exception) {
            $this->throwAsValidation($exception, 'vehicle');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Booking vehicle changed.']);

        return $this->bookingShowRedirect($request, $booking);
    }

    /** A closed request gets a new pending request with another free vehicle; the admin lands on it. */
    public function reoffer(UpdateBookingVehicleRequest $request, Booking $booking, BookingService $bookings): RedirectResponse
    {
        $data = $request->validated();

        try {
            $offer = $bookings->reofferWithVehicle(
                $booking,
                new ChangeBookingVehicleData((int) $data['vehicle_id'], $data['price_mode'] === 'new'),
                BookingActor::admin($this->adminFrom($request)->id),
                $this->requestId($request),
            );
        } catch (BookingException|PricingException $exception) {
            $this->throwAsValidation($exception, 'vehicle');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'New request created. Send the client a link to confirm it.']);

        return redirect()->route('bookings.show', $offer);
    }
}
