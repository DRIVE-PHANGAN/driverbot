<?php

namespace App\Domain\CustomerAuth\Presenters;

use App\Domain\Bookings\Services\CustomerCancellationPolicy;
use App\Models\Booking;
use App\Models\CustomerAccount;

class CustomerAccountPresenter
{
    /** @return array<string,mixed> */
    public function account(CustomerAccount $account, string $locale, int $page): array
    {
        $account->load(['customer', 'identities']);
        $bookings = $account->bookings()->with(['vehicle', 'latestPriceSnapshot'])->orderByDesc('bookings.created_at')
            ->simplePaginate(20, ['bookings.*'], 'page', $page);

        return [
            'profile' => ['name' => (string) $account->customer->name,
                'providers' => $account->identities->pluck('provider')->values()->all(),
                'verified_phone' => $account->identities->first(fn ($identity) => $identity->phone_verified_at !== null)?->phone_e164],
            'requests' => array_map(fn (Booking $booking): array => $this->booking($booking, $locale), $bookings->items()),
            'pagination' => ['page' => $bookings->currentPage(), 'has_more' => $bookings->hasMorePages()],
        ];
    }

    /** @return array<string,mixed> */
    private function booking(Booking $booking, string $locale): array
    {
        $price = $booking->latestPriceSnapshot;

        return ['reference' => (string) $booking->public_id, 'status' => $booking->bookingStatus()->value,
            'starts_on' => substr((string) $booking->getRawOriginal('starts_on'), 0, 10), 'ends_on' => substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
            'pickup_time' => $booking->pickup_time === null ? null : substr($booking->pickup_time, 0, 5),
            'return_time' => $booking->return_time === null ? null : substr($booking->return_time, 0, 5),
            'vehicle' => ['name' => (string) $booking->vehicle->name, 'type' => (string) $booking->vehicle->getRawOriginal('type')],
            'price' => $price === null ? null : ['final_total' => (int) $price->final_total, 'currency' => (string) $price->currency,
                'total_days' => (int) $price->total_days, 'daily_average' => $price->total_days > 0 ? number_format((int) $price->final_total / (int) $price->total_days, 2, '.', '') : null],
            'status_url' => route('website.status', ['locale' => $locale, 'reference' => $booking->public_id], false),
            'cancel_url' => route('website.booking.cancel', ['locale' => $locale, 'reference' => $booking->public_id], false),
            'cancellation' => app(CustomerCancellationPolicy::class)->describe($booking)];
    }
}
