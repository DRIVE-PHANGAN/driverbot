<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\ExtendBookingRequest;
use App\Http\Requests\Bookings\ExtensionQuoteRequest;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class BookingExtensionController extends Controller
{
    use HandlesBookingFailures;

    public function quote(ExtensionQuoteRequest $request, Booking $booking, BookingExtensionService $service): JsonResponse
    {
        $data = $request->validated();
        try {
            return response()->json(['data' => $service->quote($booking, $this->adminFrom($request), $data['ends_on'], $data['return_time'] ?? null, $data['expected_state'] ?? null)]);
        } catch (BookingException|PricingException $exception) {
            return response()->json(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage(), 'context' => $exception->context]], $exception->httpStatus);
        }
    }

    public function store(ExtendBookingRequest $request, Booking $booking, BookingExtensionService $service, AdminBookingPresenter $presenter): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $data['surcharge'] = (int) $data['surcharge'];
        try {
            $result = $service->extend($booking, $this->adminFrom($request), $data, $this->requestId($request));
        } catch (BookingException|PricingException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage(), 'context' => $exception->context]], $exception->httpStatus);
            }
            $this->throwAsValidation($exception, 'extension');
        }
        if ($request->expectsJson()) {
            return response()->json(['data' => ['booking' => $presenter->reviewerDetail($result['booking']),
                'extension' => $presenter->extension($result['extension']), 'replayed' => $result['replayed']]]);
        }

        return $this->bookingShowRedirect($request, $result['booking'])->with('success', 'Booking extended.');
    }
}
