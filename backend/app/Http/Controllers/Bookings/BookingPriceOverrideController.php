<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\OverrideBookingPriceRequest;
use App\Models\Booking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

class BookingPriceOverrideController extends Controller
{
    use HandlesBookingFailures;

    public function store(
        OverrideBookingPriceRequest $request,
        Booking $booking,
        BookingPriceSnapshotService $snapshots,
    ): RedirectResponse {
        try {
            $snapshots->override(
                $booking,
                (int) $request->validated('manual_total'),
                (string) $request->validated('reason'),
                $this->adminFrom($request),
                $this->requestId($request),
            );
        } catch (PricingException $exception) {
            $this->throwAsValidation($exception, 'price');
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['price' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Final price updated.']);

        // A bike of a swap priced from another piece's page: stay on that page.
        $from = Booking::query()->where('public_id', (string) $request->query('from_booking'))->first();
        if ($from instanceof Booking && app(BookingSwapChain::class)->pieces($from)->contains('id', $booking->id)) {
            return $this->bookingShowRedirect($request, $from);
        }

        return $this->bookingShowRedirect($request, $booking);
    }
}
