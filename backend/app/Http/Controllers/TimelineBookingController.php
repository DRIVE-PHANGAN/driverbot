<?php

namespace App\Http\Controllers;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Booking summary for the window that opens over the timeline. The same
 * audience and projection as the booking page: operators without 'manage'
 * get the reviewer projection, which has no prices or payments.
 */
class TimelineBookingController extends Controller
{
    public function __invoke(Request $request, Booking $booking, AdminBookingPresenter $presenter): JsonResponse
    {
        $booking->load(['customer.contacts', 'vehicle', 'latestPriceSnapshot'])->loadCount('documents');
        $canManage = app(AdminCapabilityAuthorizer::class)->allows($request->user()?->id, 'manage');

        return response()->json([
            'booking' => $canManage ? $presenter->listItem($booking) : $presenter->reviewerListItem($booking),
            'can_manage' => $canManage,
        ]);
    }
}
