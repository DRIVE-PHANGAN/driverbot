<?php

namespace App\Http\Controllers;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\TimelineColors;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Models\Booking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Booking for the window that opens over the timeline: a short summary and the
 * same full projection as the booking page, so the window can edit the booking.
 * Same audience as the booking page: operators without 'manage' get the
 * reviewer projections, which have no prices, payments or actions.
 */
class TimelineBookingController extends Controller
{
    public function __invoke(Request $request, Booking $booking, AdminBookingPresenter $presenter): JsonResponse
    {
        $booking->load([
            'customer.contacts',
            'vehicle.photos',
            'priceSnapshots.overriddenByAdmin',
            'latestPriceSnapshot',
            'statusHistory.actorAdmin',
            'statusHistory.actorCustomer',
            'statusHistory.actorServiceClient',
            'documents',
            'createdByAdmin',
        ])->loadCount('documents');
        $canManage = app(AdminCapabilityAuthorizer::class)->allows($request->user()?->id, 'manage');

        return response()->json([
            'booking' => $canManage ? $presenter->listItem($booking) : $presenter->reviewerListItem($booking),
            'detail' => $canManage ? $presenter->detail($booking) : $presenter->reviewerDetail($booking),
            'can_manage' => $canManage,
            'status_colors' => (object) ($canManage ? app(TimelineColors::class)->overrides() : []),
        ]);
    }
}
