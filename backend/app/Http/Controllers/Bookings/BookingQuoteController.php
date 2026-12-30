<?php

namespace App\Http\Controllers\Bookings;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Bookings\BookingQuoteRequest;
use App\Models\Booking;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class BookingQuoteController extends Controller
{
    public function create(
        BookingQuoteRequest $request,
        PricingService $pricing,
        BookingAvailabilityService $availability,
    ): JsonResponse {
        $vehicle = Vehicle::query()->findOrFail((int) $request->validated('vehicle_id'));

        return $this->quote($request, $vehicle, $pricing, $availability);
    }

    public function booking(
        BookingQuoteRequest $request,
        Booking $booking,
        PricingService $pricing,
        BookingAvailabilityService $availability,
    ): JsonResponse {
        return $this->quote($request, $booking->vehicle()->firstOrFail(), $pricing, $availability, $booking->id);
    }

    private function quote(
        BookingQuoteRequest $request,
        Vehicle $vehicle,
        PricingService $pricing,
        BookingAvailabilityService $availability,
        ?int $excludeBookingId = null,
    ): JsonResponse {
        $startsOn = (string) $request->validated('starts_on');
        $endsOn = (string) $request->validated('ends_on');

        try {
            $quote = $pricing->quoteForPolicyOverride(
                $vehicle,
                RentalPeriod::fromStrings($startsOn, $endsOn, (string) config('business.timezone')),
                (int) $request->user()->id,
            );

            $pickupTime = $request->validated('pickup_time');
            $returnTime = $request->validated('return_time');
            // A start in the past, or a rental marked as already handed over, is
            // saved as an issued rental and checked against real returns too;
            // show the same answer here.
            $timezone = (string) config('business.timezone');
            if ($request->validated('entry_mode') === 'historical'
                || $startsOn < CarbonImmutable::now($timezone)->toDateString()) {
                $conflicts = $availability->historicalConflicts(
                    $vehicle,
                    RentalInterval::fromDates($startsOn, $endsOn, $pickupTime, $returnTime),
                    $excludeBookingId,
                );

                return response()->json(['quote' => $quote->toArray(), 'available' => $conflicts === [], 'conflicts' => $conflicts]);
            }
            $available = $availability->isAvailable($vehicle, $startsOn, $endsOn, $excludeBookingId, $pickupTime, $returnTime);

            return response()->json([
                'quote' => $quote->toArray(),
                'available' => $available,
                // Who is in the way, so the admin does not have to search the timeline.
                'conflicts' => $available ? [] : $availability->conflicts($vehicle, $startsOn, $endsOn, $excludeBookingId, $pickupTime, $returnTime),
            ]);
        } catch (BookingException|PricingException $exception) {
            return response()->json([
                'error' => [
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                ],
            ], $exception->httpStatus);
        }
    }
}
