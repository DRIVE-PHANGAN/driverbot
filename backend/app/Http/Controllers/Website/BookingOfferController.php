<?php

namespace App\Http\Controllers\Website;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Domain\Customers\Services\ManualCustomerService;
use App\Domain\Vehicles\Services\VehiclePhotoService;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingOfferLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** The page a customer opens from a booking link the team sent them. */
class BookingOfferController extends Controller
{
    public function show(Request $request, string $locale, string $token, BookingOfferLinkService $links): Response
    {
        $link = $links->find($token);
        abort_if($link === null, 404);

        $offer = $this->present($link);
        $offer['revision'] = $links->revision($link, $link->booking_group_id === null ? $offer['payments'] : null);

        return app(WebsiteController::class)->customerPage($request, 'offer', [
            'offer' => $offer,
            'confirmUrl' => route('website.offer.confirm', ['locale' => $locale, 'token' => $token]),
            'offer_preview' => $this->preview($link, $offer, $locale),
        ]);
    }

    /**
     * What a messenger shows under the link: vehicle photo, booking number, dates and price.
     * No customer name: the link preview can be seen by anyone the link is forwarded to.
     *
     * @param  array<string, mixed>  $offer
     * @return array{title: string, description: string, image: ?string}
     */
    private function preview(BookingOfferLink $link, array $offer, string $locale): array
    {
        $booking = app(BookingOfferLinkService::class)->bookingsFor($link)->first() ?? $link->booking;
        $names = array_values(array_unique(array_map(fn (array $vehicle): string => $vehicle['name'], $offer['vehicles'])));
        $vehicle = $names === [] ? (string) $offer['vehicle_name'] : implode(' + ', $names);
        $reference = strtoupper(substr(str_replace('-', '', (string) $offer['reference']), 0, 8));
        $date = fn (string $value, string $format): string => CarbonImmutable::parse($value)->format($format);
        $period = $date((string) $offer['starts_on'], 'd.m').'–'.$date((string) $offer['ends_on'], 'd.m.Y');
        $parts = [$period];
        $price = $offer['price'] ?? null;
        if (is_array($price)) {
            $days = (int) ($price['total_days'] ?? 0);
            $money = fn (float|int $amount): string => number_format($amount, 0, '.', ' ').' '.($price['currency'] === 'THB' ? '฿' : $price['currency']);
            if ($days > 0) {
                $parts[] = __('website.days', ['count' => $days], $locale);
                $parts[] = __('website.offer_preview_price', ['total' => $money((int) $price['final_total']), 'per_day' => $money(round((int) $price['final_total'] / $days))], $locale);
            } else {
                $parts[] = $money((int) $price['final_total']);
            }
        }
        $photo = $booking->vehicle->photos->sortBy(fn ($photo): array => [! $photo->is_primary, (int) $photo->sort_order, (int) $photo->id])->first();
        $image = null;
        if ($photo !== null) {
            $service = app(VehiclePhotoService::class);
            $image = $service->telegramUrl($photo) ?? $service->url($photo);
        }

        return [
            'title' => __('website.offer_preview_title', ['reference' => $reference, 'vehicle' => $vehicle], $locale),
            'description' => implode(' · ', $parts),
            'image' => $image,
        ];
    }

    public function confirm(Request $request, string $locale, string $token, BookingOfferLinkService $links): RedirectResponse
    {
        $request->validate(['terms_accepted' => ['required', 'accepted'], 'terms_version' => ['required', 'string', 'max:100']], [
            'terms_accepted.*' => __('website.offer_terms_required', [], $locale),
        ]);
        $found = $links->find($token);
        abort_if($found === null, 404);
        // A booking made without a name: the customer gives their name and phone here.
        $customer = $found->booking->customer;
        $details = null;
        if (ManualCustomerService::awaitsDetails($customer)) {
            $details = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'phone' => ['required', 'string', 'max:40', 'regex:/\A\+?[0-9][0-9 ()\-]{5,30}\z/'],
                'telegram_username' => ['nullable', 'string', 'max:64', 'regex:/\A@?[A-Za-z0-9_]{5,32}\z/'],
            ], [
                'phone.regex' => __('website.offer_phone_invalid', [], $locale),
            ]);
        }
        $back = redirect()->route('website.offer', ['locale' => $locale, 'token' => $token], 303);
        if (! hash_equals((string) config('website.terms_version'), (string) $request->input('terms_version'))) {
            return $back->withErrors(['offer' => __('website.offer_terms_changed', [], $locale)]);
        }
        $revision = $request->input('offer_revision');
        if (! is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1) {
            return $back->withErrors(['offer' => __('website.offer_terms_changed', [], $locale)]);
        }
        try {
            DB::transaction(function () use ($links, $token, $request, $revision, $customer, $details): void {
                if ($details !== null) {
                    app(ManualCustomerService::class)->completeFromLink($customer, (string) $details['name'], (string) $details['phone'],
                        isset($details['telegram_username']) ? (string) $details['telegram_username'] : null);
                }
                $links->confirm($token, (string) config('website.terms_version'), $request->attributes->get('request_id'), $revision);
            });
        } catch (BookingException $exception) {
            $key = match ($exception->errorCode) {
                'vehicle_unavailable' => $found->booking_group_id === null ? 'offer_vehicle_taken' : 'offer_group_vehicle_taken',
                'booking_offer_changed', 'booking_changed' => 'offer_terms_changed',
                'booking_request_expired', 'invalid_booking_transition', 'booking_group_not_pending' => 'offer_closed',
                default => 'offer_failed',
            };

            return $back->withErrors(['offer' => __('website.'.$key, [], $locale)]);
        }

        return $back->with('offer_confirmed', true);
    }

    /** @return array<string, mixed> */
    private function present(BookingOfferLink $link): array
    {
        $bookings = app(BookingOfferLinkService::class)->bookingsFor($link);
        $booking = $bookings->first() ?? $link->booking;
        $expiresAt = null;
        $open = $bookings->isNotEmpty();
        foreach ($bookings as $member) {
            $memberExpiry = $member->pendingExpiresAt();
            $open = $open && $member->bookingStatus() === BookingStatus::Pending && $memberExpiry !== null && $memberExpiry->isFuture();
            $expiresAt = $memberExpiry !== null && ($expiresAt === null || $memberExpiry->lt($expiresAt)) ? $memberExpiry : $expiresAt;
        }
        $open = $open && BookingOfferLinkService::sharesPeriod($bookings);
        $confirmed = $bookings->isNotEmpty() && $bookings->every(fn (Booking $member): bool => in_array($member->bookingStatus(),
            [BookingStatus::Approved, BookingStatus::Active, BookingStatus::Completed], true));
        $state = match (true) {
            $open => 'open',
            $link->confirmed_at !== null && $confirmed => 'confirmed',
            default => 'closed',
        };
        $vehicles = $bookings->map(fn (Booking $member): array => [
            'name' => (string) $member->vehicle->name,
            'reference' => (string) $member->public_id,
            'price' => $member->latestPriceSnapshot === null ? null : [
                'final_total' => (int) $member->latestPriceSnapshot->final_total, 'currency' => $member->latestPriceSnapshot->currency,
                'total_days' => (int) $member->latestPriceSnapshot->total_days,
            ],
        ])->values()->all();
        $currencies = array_unique(array_map(fn (array $vehicle): ?string => $vehicle['price']['currency'] ?? null, $vehicles));
        $price = count($currencies) !== 1 || in_array(null, $currencies, true) ? null : [
            'final_total' => array_sum(array_map(fn (array $vehicle): int => (int) $vehicle['price']['final_total'], $vehicles)),
            'currency' => (string) reset($currencies), 'total_days' => (int) ($vehicles[0]['price']['total_days'] ?? 0),
        ];

        return [
            'state' => $state,
            'reference' => $booking->public_id,
            'customer_name' => $booking->customer->name,
            'needs_details' => $state === 'open' && ManualCustomerService::awaitsDetails($booking->customer),
            'vehicle_name' => $booking->vehicle->name,
            'vehicles' => $vehicles,
            'starts_on' => substr((string) $booking->getRawOriginal('starts_on'), 0, 10),
            'ends_on' => substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
            'pickup_time' => $booking->pickup_time === null ? null : substr($booking->pickup_time, 0, 5),
            'return_time' => $booking->return_time === null ? null : substr($booking->return_time, 0, 5),
            'price' => $price,
            'payments' => $this->payments($bookings),
            'expires_at' => $state === 'open' ? $expiresAt?->toIso8601String() : null,
        ];
    }

    /**
     * Prepayment and deposit shown for the whole offer: summed across bikes when every
     * bike has an amount in the same currency.
     *
     * @param  iterable<Booking>  $bookings
     * @return array<string, array{amount: string|null, currency: string|null, received: bool}>
     */
    private function payments(iterable $bookings): array
    {
        $summaries = [];
        foreach ($bookings as $member) {
            $summaries[] = $member->paymentsSummary();
        }
        if (count($summaries) === 1) {
            return $summaries[0];
        }
        $result = [];
        foreach (['prepayment', 'deposit'] as $type) {
            $amounts = array_column(array_column($summaries, $type), 'amount');
            $currencies = array_unique(array_column(array_column($summaries, $type), 'currency'));
            $complete = $amounts !== [] && ! in_array(null, $amounts, true) && count($currencies) === 1;
            $result[$type] = [
                'amount' => $complete ? number_format(array_sum(array_map('floatval', $amounts)), 2, '.', '') : null,
                'currency' => $complete ? (string) reset($currencies) : null,
                'received' => $complete && ! in_array(false, array_column(array_column($summaries, $type), 'received'), true),
            ];
        }

        return $result;
    }
}
