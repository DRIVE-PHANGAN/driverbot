<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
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
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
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
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return BookingOfferLink::query()->with(['booking.vehicle', 'booking.customer', 'booking.latestPriceSnapshot'])
            ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
    }

    public function confirm(string $token, string $termsVersion, ?string $requestId = null): Booking
    {
        return DB::transaction(function () use ($token, $termsVersion, $requestId): Booking {
            $link = $this->find($token);
            if ($link === null) {
                throw new BookingException('offer_link_invalid', 'The booking link is no longer valid.', 404);
            }
            $booking = $this->bookings->confirmByCustomer($link->booking, BookingActor::customer((int) $link->booking->customer_id), $termsVersion, $requestId);
            BookingOfferLink::query()->whereKey($link->id)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);

            return $booking;
        }, 3);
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
