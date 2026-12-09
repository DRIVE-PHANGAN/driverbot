<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BookingOfferLinkController extends Controller
{
    use HandlesBookingFailures;

    public function store(Request $request, Booking $booking, BookingOfferLinkService $links): JsonResponse
    {
        $data = $request->validate(['locale' => ['nullable', 'string', Rule::in((array) config('website.locales', ['en']))]]);
        try {
            $link = $links->issue($booking, $this->adminFrom($request)->id, $data['locale'] ?? null);
        } catch (BookingException $exception) {
            return response()->json(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage()]], $exception->httpStatus);
        }

        return response()->json(['data' => $link]);
    }
}
