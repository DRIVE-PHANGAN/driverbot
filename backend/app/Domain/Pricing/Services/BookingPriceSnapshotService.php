<?php

namespace App\Domain\Pricing\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingEventRecorder;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Pricing\Enums\PricingSource;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BookingPriceSnapshotService
{
    public function __construct(
        private readonly BookingEventRecorder $bookingEvents,
        private readonly PricingService $pricing,
    ) {}

    /** Initial agreement only; does not grant access to generic existing-price edits. */
    public function createInitial(Booking $booking, PriceQuote $quote, BookingActor $actor, ?int $manualTotal = null, ?string $reason = null, ?string $requestId = null): BookingPriceSnapshot
    {
        if (! $booking->wasRecentlyCreated || $booking->statusHistory()->exists() || $booking->priceSnapshots()->exists()) {
            throw new PricingException('initial_price_already_recorded', 'Initial pricing is only available inside new booking creation.');
        }
        if ($manualTotal !== null) {
            app(AdminCapabilityAuthorizer::class)->assert($actor->adminId, 'manual_price_on_create');
            if ($actor->type !== ActorType::Admin || $manualTotal < 0 || $manualTotal > 99999999 || trim((string) $reason) === '' || mb_strlen((string) $reason) > 1000) {
                throw new PricingException('invalid_initial_manual_price', 'A valid initial total and reason are required.');
            }
        }
        $automatic = $this->createAutomatic($booking, $quote, $requestId);
        if ($manualTotal === null) {
            return $automatic;
        }
        $admin = User::query()->findOrFail($actor->adminId);
        $manual = $booking->priceSnapshots()->create([
            'version' => $this->nextVersion($booking), 'total_days' => $automatic->total_days,
            'tier_key' => $automatic->getRawOriginal('tier_key'), 'calculated_total' => $automatic->calculated_total,
            'rounded_total' => $automatic->rounded_total, 'manual_total' => $manualTotal,
            'final_total' => $manualTotal, 'currency' => $automatic->currency, 'breakdown' => $automatic->breakdown,
            'pricing_source' => PricingSource::ManualOverride, 'overridden_by_admin_id' => $admin->id,
            'override_reason' => trim((string) $reason), 'calculated_at' => now(),
        ]);
        $this->writeAudit($booking, 'booking.initial_price_agreed', $manual, ActorType::Admin, $requestId, $automatic, $admin);

        return $manual;
    }

    /** Called by the locked extension operation after its positive end advance. */
    public function appendExtension(Booking $booking, BookingPriceSnapshot $base, int $surcharge, int $totalDays, string $reason, User $admin, ?string $requestId = null): BookingPriceSnapshot
    {
        app(AdminCapabilityAuthorizer::class)->assert($admin->id, 'extend_bookings');
        if (! $booking->wasChanged(['ends_on', 'return_time']) || $base->booking_id !== $booking->id
            || ! in_array($booking->bookingStatus(), [BookingStatus::Approved, BookingStatus::Active], true)
            || $surcharge < 0 || $surcharge > 99999999 || $totalDays < 1 || trim($reason) === '' || mb_strlen($reason) > 1000
            || (int) $base->final_total + $surcharge > 99999999) {
            throw new PricingException('invalid_extension_price', 'Extension pricing requires a positive end advance, valid surcharge and reason.');
        }
        $snapshot = $booking->priceSnapshots()->create([
            'version' => $this->nextVersion($booking), 'total_days' => $totalDays,
            'tier_key' => $base->getRawOriginal('tier_key'), 'calculated_total' => $base->calculated_total,
            'rounded_total' => $base->rounded_total, 'manual_total' => null,
            'final_total' => (int) $base->final_total + $surcharge, 'currency' => $base->currency,
            'breakdown' => $base->breakdown, 'pricing_source' => PricingSource::Extension,
            'overridden_by_admin_id' => $admin->id, 'override_reason' => trim($reason), 'calculated_at' => now(),
        ]);
        $this->writeAudit($booking, 'booking.extension_price_agreed', $snapshot, ActorType::Admin, $requestId, $base, $admin);

        return $snapshot;
    }

    /** Bike swap: the agreed total is split between the two pieces. Internal, so no customer message. */
    public function appendSwapSplit(Booking $booking, int $total, string $reason, User $admin, ?string $requestId = null): BookingPriceSnapshot
    {
        $reason = trim($reason);
        if ($total < 0 || $total > 99999999 || $reason === '' || mb_strlen($reason) > 1000) {
            throw new PricingException('invalid_swap_price', 'A swap needs a valid split total and reason.');
        }
        $previous = $booking->priceSnapshots()->first();
        if (! $previous instanceof BookingPriceSnapshot) {
            throw new PricingException('price_snapshot_missing', 'Cannot split the price of a booking without a calculated price.', [
                'booking_id' => $booking->id,
            ]);
        }
        $snapshot = $booking->priceSnapshots()->create([
            'version' => $this->nextVersion($booking), 'total_days' => $previous->total_days,
            'tier_key' => $previous->getRawOriginal('tier_key'), 'calculated_total' => $previous->calculated_total,
            'rounded_total' => $previous->rounded_total, 'manual_total' => $total,
            'final_total' => $total, 'currency' => $previous->currency, 'breakdown' => $previous->breakdown,
            'pricing_source' => PricingSource::ManualOverride, 'overridden_by_admin_id' => $admin->id,
            'override_reason' => $reason, 'calculated_at' => now(),
        ]);
        $this->writeAudit($booking, 'booking.swap_price_split', $snapshot, ActorType::Admin, $requestId, $previous, $admin);

        return $snapshot;
    }

    public function createAutomatic(Booking $booking, PriceQuote $quote, ?string $requestId = null): BookingPriceSnapshot
    {
        if ($booking->vehicle_id !== $quote->vehicleId) {
            throw new InvalidArgumentException('The quote belongs to a different vehicle.');
        }

        return DB::transaction(function () use ($booking, $quote, $requestId): BookingPriceSnapshot {
            [$lockedBooking] = $this->lockBooking($booking);
            $previous = $lockedBooking->priceSnapshots()->first();
            $snapshot = $this->storeAutomaticSnapshot($lockedBooking, $quote);

            $this->writeAudit(
                booking: $lockedBooking,
                action: 'booking.price_calculated',
                snapshot: $snapshot,
                actorType: ActorType::System,
                requestId: $requestId,
                previous: $previous,
            );

            return $snapshot;
        });
    }

    public function recalculate(
        Booking $booking,
        User $admin,
        ?string $requestId = null,
    ): BookingPriceSnapshot {
        return DB::transaction(function () use ($booking, $admin, $requestId): BookingPriceSnapshot {
            app(AdminCapabilityAuthorizer::class)->assert($admin->id);
            [$lockedBooking, $vehicle] = $this->lockBooking($booking);
            $this->assertPriceCanChange($lockedBooking);
            $startsOn = substr((string) $lockedBooking->getRawOriginal('starts_on'), 0, 10);
            $endsOn = substr((string) $lockedBooking->getRawOriginal('ends_on'), 0, 10);
            $period = RentalPeriod::fromStrings(
                $startsOn,
                $endsOn,
                (string) config('business.timezone', 'Asia/Bangkok'),
            );
            $quote = $this->pricing->quoteForPolicyOverride($vehicle, $period, (int) $admin->id);
            $previous = $lockedBooking->priceSnapshots()->first();
            $snapshot = $this->storeAutomaticSnapshot($lockedBooking, $quote);

            $this->writeAudit(
                booking: $lockedBooking,
                action: 'booking.price_recalculated',
                snapshot: $snapshot,
                actorType: ActorType::Admin,
                requestId: $requestId,
                previous: $previous,
                admin: $admin,
            );
            $this->bookingEvents->recordPriceChanged($lockedBooking, $snapshot);

            return $snapshot;
        });
    }

    public function override(
        Booking $booking,
        int $manualTotal,
        string $reason,
        User $admin,
        ?string $requestId = null,
    ): BookingPriceSnapshot {
        $reason = trim($reason);

        if ($manualTotal < 0) {
            throw new InvalidArgumentException('Manual total cannot be negative.');
        }

        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required for a manual price override.');
        }

        return DB::transaction(function () use ($booking, $manualTotal, $reason, $admin, $requestId): BookingPriceSnapshot {
            app(AdminCapabilityAuthorizer::class)->assert($admin->id);
            [$lockedBooking] = $this->lockBooking($booking);
            $previous = $lockedBooking->priceSnapshots()->first();
            $this->assertPriceCanChange($lockedBooking);

            if (! $previous instanceof BookingPriceSnapshot) {
                throw new PricingException('price_snapshot_missing', 'Cannot override a booking without a calculated price.', [
                    'booking_id' => $lockedBooking->id,
                ]);
            }

            $snapshot = $lockedBooking->priceSnapshots()->create([
                'version' => $this->nextVersion($lockedBooking),
                'total_days' => $previous->total_days,
                'tier_key' => $previous->tier_key,
                'calculated_total' => $previous->calculated_total,
                'rounded_total' => $previous->rounded_total,
                'manual_total' => $manualTotal,
                'final_total' => $manualTotal,
                'currency' => $previous->currency,
                'breakdown' => $previous->breakdown,
                'pricing_source' => PricingSource::ManualOverride,
                'overridden_by_admin_id' => $admin->id,
                'override_reason' => $reason,
                'calculated_at' => now(),
            ]);

            $this->writeAudit(
                booking: $lockedBooking,
                action: 'booking.price_overridden',
                snapshot: $snapshot,
                actorType: ActorType::Admin,
                requestId: $requestId,
                previous: $previous,
                admin: $admin,
            );
            $this->bookingEvents->recordPriceChanged($lockedBooking, $snapshot);

            return $snapshot;
        });
    }

    private function assertPriceCanChange(Booking $booking): void
    {
        if (! in_array($booking->bookingStatus(), [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true)) {
            throw new PricingException('booking_price_locked', 'Price cannot be changed in the current booking status.', [
                'status' => $booking->bookingStatus()->value,
            ]);
        }
    }

    /**
     * Booking writes consistently serialize by vehicle, then booking.
     *
     * @return array{Booking, Vehicle}
     */
    private function lockBooking(Booking $booking): array
    {
        $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($booking->vehicle_id);
        $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
        if ($locked->vehicle_id !== $vehicle->id) {
            throw new PricingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', httpStatus: 409);
        }

        return [$locked, $vehicle];
    }

    private function storeAutomaticSnapshot(Booking $booking, PriceQuote $quote): BookingPriceSnapshot
    {
        return $booking->priceSnapshots()->create([
            'version' => $this->nextVersion($booking),
            'total_days' => $quote->totalDays,
            'tier_key' => $quote->tier,
            'calculated_total' => $quote->calculatedTotal,
            'rounded_total' => $quote->roundedTotal,
            'manual_total' => null,
            'final_total' => $quote->finalTotal,
            'currency' => $quote->currency,
            'breakdown' => array_map(fn ($item): array => $item->toArray(), $quote->breakdown),
            'pricing_source' => PricingSource::Automatic,
            'overridden_by_admin_id' => null,
            'override_reason' => null,
            'calculated_at' => now(),
        ]);
    }

    private function nextVersion(Booking $booking): int
    {
        return ((int) $booking->priceSnapshots()->max('version')) + 1;
    }

    private function writeAudit(
        Booking $booking,
        string $action,
        BookingPriceSnapshot $snapshot,
        ActorType $actorType,
        ?string $requestId,
        ?BookingPriceSnapshot $previous = null,
        ?User $admin = null,
    ): void {
        AuditLog::query()->create([
            'actor_type' => $actorType,
            'actor_admin_id' => $admin?->id,
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => $action,
            'old_values' => $previous === null ? null : $this->snapshotValues($previous),
            'new_values' => $this->snapshotValues($snapshot),
            'request_id' => $requestId,
        ]);
    }

    /** @return array<string, int|string|null> */
    private function snapshotValues(BookingPriceSnapshot $snapshot): array
    {
        $manualTotal = $snapshot->getAttribute('manual_total');
        $overrideReason = $snapshot->getAttribute('override_reason');

        return [
            'snapshot_id' => (int) $snapshot->id,
            'version' => (int) $snapshot->version,
            'calculated_total' => (string) $snapshot->calculated_total,
            'rounded_total' => (int) $snapshot->rounded_total,
            'manual_total' => is_numeric($manualTotal) ? (int) $manualTotal : null,
            'final_total' => (int) $snapshot->final_total,
            'currency' => (string) $snapshot->currency,
            'pricing_source' => $snapshot->pricingSource()->value,
            'override_reason' => is_string($overrideReason) ? $overrideReason : null,
        ];
    }
}
