<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Http\Controllers\Bookings\Concerns\HandlesBookingFailures;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\UpdateBookingReturnTimeRequest;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** Corrects when a completed rental actually came back (business time zone). */
class BookingReturnTimeController extends Controller
{
    use HandlesBookingFailures;

    public function update(
        UpdateBookingReturnTimeRequest $request,
        Booking $booking,
        BookingService $bookings,
    ): RedirectResponse|JsonResponse {
        $timezone = (string) config('business.timezone');
        $returnedAt = CarbonImmutable::createFromFormat(
            'Y-m-d H:i',
            $request->validated('returned_on').' '.$request->validated('returned_time'),
            $timezone,
        );

        try {
            $updated = $bookings->correctReturnTime(
                $booking,
                $returnedAt instanceof CarbonImmutable ? $returnedAt : CarbonImmutable::now(),
                BookingActor::admin($this->adminFrom($request)->id),
                $this->requestId($request),
            );
        } catch (BookingException $exception) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage()]], 422);
            }
            $this->throwAsValidation($exception, 'returned_time');
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'completed_at' => $updated->completed_at?->setTimezone($timezone)->toIso8601String(),
            ]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Return time updated.']);

        return $this->bookingShowRedirect($request, $booking);
    }
}
