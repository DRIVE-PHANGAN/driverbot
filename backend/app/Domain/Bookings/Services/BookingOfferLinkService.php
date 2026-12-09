<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Website\WebsiteSettings;
use App\Models\Booking;
use App\Models\BookingOfferLink;
use Illuminate\Support\Facades\DB;

/**
 * Links the team sends to a customer so they can confirm a booking request
 * prepared for them. The request stays an ordinary pending request: the
 * vehicle stays available to others until the customer confirms.
 */
class BookingOfferLinkService
{
    public function __construct(private readonly BookingService $bookings) {}

    /** @return array{url: string, locale: string, expires_at: string|null} */
    public function issue(Booking $booking, int $adminId, ?string $locale = null): array
    {
        app(AdminCapabilityAuthorizer::class)->assert($adminId, 'manage');
        $locale = $this->locale($locale ?? $booking->customer?->locale);

        return DB::transaction(function () use ($booking, $adminId, $locale): array {
            $locked = $this->lockBooking($booking);
            $expiresAt = $locked->pendingExpiresAt();
            if ($locked->bookingStatus() !== BookingStatus::Pending || $expiresAt === null || ! $expiresAt->isFuture()) {
                throw new BookingException('offer_link_unavailable', 'A link can be sent only for an open pending request.', 422);
            }
            // Only the newest link works, so an old message cannot confirm a changed offer.
            BookingOfferLink::query()->where('booking_id', $locked->id)->whereNull('revoked_at')->whereNull('confirmed_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $token = bin2hex(random_bytes(32));
            BookingOfferLink::query()->create([
                'booking_id' => $locked->id, 'token_hash' => hash('sha256', $token),
                'locale' => $locale, 'created_by_admin_id' => $adminId,
            ]);

            return ['url' => self::url($locale, $token), 'locale' => $locale, 'expires_at' => $expiresAt->toIso8601String()];
        });
    }

    public function find(string $token): ?BookingOfferLink
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }

        return BookingOfferLink::query()->with(['booking.vehicle', 'booking.customer', 'booking.latestPriceSnapshot'])
            ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
    }

    public function confirm(string $token, string $termsVersion, ?string $requestId = null, ?string $expectedRevision = null): Booking
    {
        return DB::transaction(function () use ($token, $termsVersion, $requestId, $expectedRevision): Booking {
            $initial = $this->find($token);
            if ($initial === null) {
                throw new BookingException('offer_link_invalid', 'The booking link is no longer valid.', 404);
            }
            // Match every other booking mutation: vehicle -> booking -> offer.
            $locked = $this->lockBooking($initial->booking);
            $link = BookingOfferLink::query()->whereKey($initial->id)
                ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->lockForUpdate()->first();
            if ($link === null) {
                throw new BookingException('offer_link_invalid', 'The booking link is no longer valid.', 404);
            }
            $link->setRelation('booking', $locked->load('latestPriceSnapshot'));
            if ($expectedRevision === null || ! hash_equals($this->revision($link), $expectedRevision)) {
                throw new BookingException('booking_offer_changed', 'The displayed booking offer changed. Review it before confirming.', 409);
            }
            $booking = $this->bookings->confirmByCustomer($locked, BookingActor::customer((int) $locked->customer_id), $termsVersion, $requestId);
            BookingOfferLink::query()->whereKey($link->id)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);

            return $booking;
        }, 3);
    }

    /** @param array<string, array<string, mixed>>|null $payments */
    public function revision(BookingOfferLink $link, ?array $payments = null): string
    {
        $booking = $link->booking;
        $snapshot = $booking->latestPriceSnapshot;
        $payments ??= $booking->paymentsSummary();
        $shownPayments = [];
        foreach (['prepayment', 'deposit'] as $type) {
            $shownPayments[$type] = [$payments[$type]['amount'], $payments[$type]['currency'], $payments[$type]['received']];
        }
        $facts = [$link->token_hash, (int) $booking->id, (int) $booking->customer_id, (int) $booking->vehicle_id,
            substr((string) $booking->getRawOriginal('starts_on'), 0, 10), substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
            $booking->pickup_time === null ? null : substr($booking->pickup_time, 0, 5),
            $booking->return_time === null ? null : substr($booking->return_time, 0, 5),
            $snapshot === null ? null : [(int) $snapshot->id, (int) $snapshot->version, (int) $snapshot->final_total, $snapshot->currency, (int) $snapshot->total_days],
            $shownPayments];

        return hash_hmac('sha256', json_encode($facts, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function lockBooking(Booking $booking): Booking
    {
        app(BookingAvailabilityService::class)->lockVehicle((int) $booking->vehicle_id);
        $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
        if ((int) $locked->vehicle_id !== (int) $booking->vehicle_id) {
            throw new BookingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', 409);
        }

        return $locked;
    }

    public static function url(string $locale, string $token): string
    {
        return WebsiteSettings::origin().'/'.$locale.'/offer/'.$token;
    }

    private function locale(?string $locale): string
    {
        $locale = $locale === 'ua' ? 'uk' : (string) $locale;
        $available = (array) config('website.locales', ['en']);

        return in_array($locale, $available, true) ? $locale : (in_array('en', $available, true) ? 'en' : (string) ($available[0] ?? 'en'));
    }
}
