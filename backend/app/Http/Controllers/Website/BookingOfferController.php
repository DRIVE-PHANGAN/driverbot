<?php

namespace App\Http\Controllers\Website;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Http\Controllers\Controller;
use App\Models\BookingOfferLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The page a customer opens from a booking link the team sent them. */
class BookingOfferController extends Controller
{
    public function show(Request $request, string $locale, string $token, BookingOfferLinkService $links): Response
    {
        $link = $links->find($token);
        abort_if($link === null, 404);

        $offer = $this->present($link);
        $offer['revision'] = $links->revision($link, $offer['payments']);

        return app(WebsiteController::class)->customerPage($request, 'offer', [
            'offer' => $offer,
            'confirmUrl' => route('website.offer.confirm', ['locale' => $locale, 'token' => $token]),
        ]);
    }

    public function confirm(Request $request, string $locale, string $token, BookingOfferLinkService $links): RedirectResponse
    {
        $request->validate(['terms_accepted' => ['required', 'accepted'], 'terms_version' => ['required', 'string', 'max:100']], [
            'terms_accepted.*' => __('website.offer_terms_required', [], $locale),
        ]);
        abort_if($links->find($token) === null, 404);
        $back = redirect()->route('website.offer', ['locale' => $locale, 'token' => $token], 303);
        if (! hash_equals((string) config('website.terms_version'), (string) $request->input('terms_version'))) {
            return $back->withErrors(['offer' => __('website.offer_terms_changed', [], $locale)]);
        }
        $revision = $request->input('offer_revision');
        if (! is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1) {
            return $back->withErrors(['offer' => __('website.offer_terms_changed', [], $locale)]);
        }
        try {
            $links->confirm($token, (string) config('website.terms_version'), $request->attributes->get('request_id'), $revision);
        } catch (BookingException $exception) {
            $key = match ($exception->errorCode) {
                'vehicle_unavailable' => 'offer_vehicle_taken',
                'booking_offer_changed', 'booking_changed' => 'offer_terms_changed',
                'booking_request_expired', 'invalid_booking_transition' => 'offer_closed',
                default => 'offer_failed',
            };

            return $back->withErrors(['offer' => __('website.'.$key, [], $locale)]);
        }

        return $back->with('offer_confirmed', true);
    }

    /** @return array<string, mixed> */
    private function present(BookingOfferLink $link): array
    {
        $booking = $link->booking;
        $status = $booking->bookingStatus();
        $expiresAt = $booking->pendingExpiresAt();
        $snapshot = $booking->latestPriceSnapshot;
        $openUntil = $status === BookingStatus::Pending && $expiresAt !== null && $expiresAt->isFuture() ? $expiresAt->toIso8601String() : null;
        $state = match (true) {
            $openUntil !== null => 'open',
            $link->confirmed_at !== null && in_array($status, [BookingStatus::Approved, BookingStatus::Active, BookingStatus::Completed], true) => 'confirmed',
            default => 'closed',
        };

        return [
            'state' => $state,
            'reference' => $booking->public_id,
            'customer_name' => $booking->customer->name,
            'vehicle_name' => $booking->vehicle->name,
            'starts_on' => substr((string) $booking->getRawOriginal('starts_on'), 0, 10),
            'ends_on' => substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
            'pickup_time' => $booking->pickup_time === null ? null : substr($booking->pickup_time, 0, 5),
            'return_time' => $booking->return_time === null ? null : substr($booking->return_time, 0, 5),
            'price' => $snapshot === null ? null : [
                'final_total' => (int) $snapshot->final_total, 'currency' => $snapshot->currency, 'total_days' => (int) $snapshot->total_days,
            ],
            'payments' => $booking->paymentsSummary(),
            'expires_at' => $openUntil,
        ];
    }
}
