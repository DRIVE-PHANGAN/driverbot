<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Notifications\Services\NotificationOutboxService;
use App\Domain\Website\WebsiteSettings;
use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\BookingOfferLink;
use Illuminate\Database\Eloquent\Collection;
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
        if ($booking->booking_group_id !== null) {
            return $this->issueForGroup($booking, $adminId, $locale);
        }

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

    /**
     * One link for every bike of a group. It is valid until the earliest request
     * of the group expires, and only when all bikes share the same rental period.
     *
     * @return array{url: string, locale: string, expires_at: string|null}
     */
    private function issueForGroup(Booking $booking, int $adminId, string $locale): array
    {
        return DB::transaction(function () use ($booking, $adminId, $locale): array {
            $members = $this->groups()->lockMembers($booking);
            $expiresAt = null;
            foreach ($members as $member) {
                $memberExpiry = $member->pendingExpiresAt();
                if ($member->bookingStatus() !== BookingStatus::Pending || $memberExpiry === null || ! $memberExpiry->isFuture()) {
                    throw new BookingException('offer_link_unavailable', 'A link can be sent only when every bike is an open pending request.', 422);
                }
                $expiresAt = $expiresAt === null || $memberExpiry->lt($expiresAt) ? $memberExpiry : $expiresAt;
            }
            if (! self::sharesPeriod($members)) {
                throw new BookingException('booking_group_dates_differ', 'All bikes in the booking must have the same dates and times.', 422);
            }
            $groupId = (int) $members->first()?->booking_group_id;
            BookingOfferLink::query()->whereNull('revoked_at')->whereNull('confirmed_at')
                ->where(fn ($query) => $query->where('booking_group_id', $groupId)->orWhereIn('booking_id', $members->pluck('id')))
                ->update(['revoked_at' => now(), 'updated_at' => now()]);
            $token = bin2hex(random_bytes(32));
            BookingOfferLink::query()->create([
                'booking_id' => $booking->id, 'booking_group_id' => $groupId, 'token_hash' => hash('sha256', $token),
                'locale' => $locale, 'created_by_admin_id' => $adminId,
            ]);

            return ['url' => self::url($locale, $token), 'locale' => $locale, 'expires_at' => $expiresAt?->toIso8601String()];
        });
    }

    /** @param iterable<Booking> $members */
    public static function sharesPeriod(iterable $members): bool
    {
        $periods = [];
        foreach ($members as $member) {
            $periods[] = implode('|', [substr((string) $member->getRawOriginal('starts_on'), 0, 10), substr((string) $member->getRawOriginal('ends_on'), 0, 10),
                substr((string) $member->getRawOriginal('pickup_time'), 0, 5), substr((string) $member->getRawOriginal('return_time'), 0, 5)]);
        }

        return count(array_unique($periods)) <= 1;
    }

    /**
     * Bikes the link covers: the whole group for a group link, otherwise the one booking.
     *
     * @return Collection<int, Booking>
     */
    public function bookingsFor(BookingOfferLink $link): Collection
    {
        if ($link->booking_group_id === null || ! $link->group instanceof BookingGroup) {
            return new Collection([$link->booking]);
        }
        $members = $link->group->members();
        $members->load('customer');

        return $members;
    }

    public function find(string $token): ?BookingOfferLink
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }

        return BookingOfferLink::query()->with(['booking.vehicle', 'booking.customer', 'booking.latestPriceSnapshot', 'group'])
            ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
    }

    public function confirm(string $token, string $termsVersion, ?string $requestId = null, ?string $expectedRevision = null): Booking
    {
        return DB::transaction(function () use ($token, $termsVersion, $requestId, $expectedRevision): Booking {
            $initial = $this->find($token);
            if ($initial === null) {
                throw new BookingException('offer_link_invalid', 'The booking link is no longer valid.', 404);
            }
            if ($initial->booking_group_id !== null) {
                return $this->confirmGroup($initial, $token, $termsVersion, $requestId, $expectedRevision);
            }
            // Match every other booking mutation: vehicle -> booking -> offer.
            $locked = $this->lockBooking($initial->booking);
            $link = $this->lockLink($initial, $token);
            $link->setRelation('booking', $locked->load('latestPriceSnapshot'));
            if ($expectedRevision === null || ! hash_equals($this->revision($link), $expectedRevision)) {
                throw new BookingException('booking_offer_changed', 'The displayed booking offer changed. Review it before confirming.', 409);
            }
            $booking = $this->bookings->confirmByCustomer($locked, BookingActor::customer((int) $locked->customer_id), $termsVersion, $requestId);
            BookingOfferLink::query()->whereKey($link->id)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);

            return $booking;
        }, 3);
    }

    /**
     * Confirms every bike of the group in one transaction. If any bike is no longer
     * free or its request closed, the exception rolls back the whole confirmation.
     */
    private function confirmGroup(BookingOfferLink $initial, string $token, string $termsVersion, ?string $requestId, ?string $expectedRevision): Booking
    {
        $members = $this->groups()->lockMembers($initial->booking);
        $link = $this->lockLink($initial, $token);
        // A repeated submit after a successful confirmation is harmless.
        if ($link->confirmed_at !== null && $members->every(fn (Booking $member): bool => $member->bookingStatus() === BookingStatus::Approved)) {
            return $initial->booking->refresh();
        }
        if ($expectedRevision === null || ! hash_equals($this->revision($link), $expectedRevision)) {
            throw new BookingException('booking_offer_changed', 'The displayed booking offer changed. Review it before confirming.', 409);
        }
        foreach ($members as $member) {
            $this->bookings->confirmByCustomer($member, BookingActor::customer((int) $member->customer_id), $termsVersion, $requestId);
        }
        BookingOfferLink::query()->whereKey($link->id)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);
        $this->notifyTeam($members->map(fn (Booking $member): Booking => $member->refresh()->load('vehicle', 'latestPriceSnapshot')), (int) $link->booking_group_id);

        return $initial->booking->refresh();
    }

    /**
     * One message to the team for the whole group instead of one per bike.
     *
     * @param  Collection<int, Booking>  $members
     */
    private function notifyTeam(Collection $members, int $groupId): void
    {
        $first = $members->first();
        if (! $first instanceof Booking) {
            return;
        }
        $currencies = $members->map(fn (Booking $member): ?string => $member->latestPriceSnapshot?->currency)->unique()->values();
        $total = $members->every(fn (Booking $member): bool => $member->latestPriceSnapshot !== null) && $currencies->count() === 1
            ? (int) $members->sum(fn (Booking $member): int => (int) $member->latestPriceSnapshot?->final_total) : null;
        app(NotificationOutboxService::class)->enqueueAdmins('booking.confirmed_by_client', "booking-group:{$groupId}:confirmed_by_client", [
            'booking_public_id' => $first->public_id, 'status' => BookingStatus::Approved->value, 'reason' => null,
            'vehicles' => $members->map(fn (Booking $member): string => (string) $member->vehicle?->name)->implode(', '),
            'bikes_count' => $members->count(),
            ...($total === null ? [] : ['final_total' => $total, 'currency' => (string) $currencies->first()]),
        ]);
    }

    private function lockLink(BookingOfferLink $initial, string $token): BookingOfferLink
    {
        $link = BookingOfferLink::query()->whereKey($initial->id)
            ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->lockForUpdate()->first();
        if ($link === null) {
            throw new BookingException('offer_link_invalid', 'The booking link is no longer valid.', 404);
        }

        return $link;
    }

    private function groups(): BookingGroupService
    {
        return app(BookingGroupService::class);
    }

    /** @param array<string, array<string, mixed>>|null $payments */
    public function revision(BookingOfferLink $link, ?array $payments = null): string
    {
        if ($link->booking_group_id !== null) {
            // Every bike, its status, price and payment terms: any change asks the customer to review again.
            $facts = [$link->token_hash, (int) $link->booking_group_id];
            foreach ($this->bookingsFor($link) as $member) {
                $facts[] = [$member->bookingStatus()->value, ...$this->bookingFacts($member, $member->paymentsSummary())];
            }

            return hash_hmac('sha256', json_encode($facts, JSON_THROW_ON_ERROR), (string) config('app.key'));
        }
        $booking = $link->booking;
        $facts = [$link->token_hash, ...$this->bookingFacts($booking, $payments ?? $booking->paymentsSummary())];

        return hash_hmac('sha256', json_encode($facts, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /**
     * @param  array<string, array<string, mixed>>  $payments
     * @return list<mixed>
     */
    private function bookingFacts(Booking $booking, array $payments): array
    {
        $snapshot = $booking->latestPriceSnapshot;
        $shownPayments = [];
        foreach (['prepayment', 'deposit'] as $type) {
            $shownPayments[$type] = [$payments[$type]['amount'], $payments[$type]['currency'], $payments[$type]['received']];
        }

        return [(int) $booking->id, (int) $booking->customer_id, (int) $booking->vehicle_id,
            substr((string) $booking->getRawOriginal('starts_on'), 0, 10), substr((string) $booking->getRawOriginal('ends_on'), 0, 10),
            $booking->pickup_time === null ? null : substr($booking->pickup_time, 0, 5),
            $booking->return_time === null ? null : substr($booking->return_time, 0, 5),
            $snapshot === null ? null : [(int) $snapshot->id, (int) $snapshot->version, (int) $snapshot->final_total, $snapshot->currency, (int) $snapshot->total_days],
            $shownPayments];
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
