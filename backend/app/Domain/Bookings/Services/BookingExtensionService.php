<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\BookingPriceSnapshot;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @phpstan-type ExtensionContext array{base_snapshot: array{id: int, version: int, final_total: int, total_days: int, currency: string}, previous: array{ends_on: string, return_time: string|null, status: string}, expected_state: string}
 */
class BookingExtensionService
{
    public function __construct(
        private readonly BookingAvailabilityService $availability,
        private readonly BookingPriceSnapshotService $snapshots,
        private readonly PricingService $pricing,
        private readonly BookingEventRecorder $events,
    ) {}

    /**
     * Captured on dialog opening, never silently replaced at submission.
     *
     * @return ExtensionContext|null
     */
    public function context(Booking $booking): ?array
    {
        if (! in_array($booking->bookingStatus(), [BookingStatus::Approved, BookingStatus::Active], true)) {
            return null;
        }
        $snapshot = $booking->priceSnapshots()->first();
        if (! $snapshot instanceof BookingPriceSnapshot) {
            return null;
        }

        return [
            'base_snapshot' => ['id' => (int) $snapshot->id, 'version' => (int) $snapshot->version,
                'final_total' => (int) $snapshot->final_total, 'total_days' => (int) $snapshot->total_days, 'currency' => $snapshot->currency],
            'previous' => ['ends_on' => $this->date($booking, 'ends_on'), 'return_time' => $this->time($booking->return_time), 'status' => $booking->bookingStatus()->value],
            'expected_state' => $this->fingerprint($booking, $snapshot),
        ];
    }

    /** @return array{base_snapshot: array{id: int, version: int, final_total: int, total_days: int, currency: string}, previous: array{ends_on: string, return_time: string|null, status: string}, expected_state: string, booking_public_id: string, proposed: array{ends_on: string, return_time: string|null, total_days: int, added_days: int}, available: bool, suggested_surcharge: int|null} */
    public function quote(Booking $booking, User $admin, string $endsOn, ?string $returnTime, ?string $expectedState = null): array
    {
        return DB::transaction(function () use ($booking, $admin, $endsOn, $returnTime, $expectedState): array {
            app(AdminCapabilityAuthorizer::class)->assert($admin->id, 'extend_bookings');
            $vehicle = $this->availability->lockVehicle((int) $booking->vehicle_id);
            $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            if ($locked->vehicle_id !== $vehicle->id) {
                throw $this->stale();
            }
            $context = $this->requiredContext($locked);
            if ($expectedState !== null && ! hash_equals($context['expected_state'], $expectedState)) {
                throw $this->stale();
            }
            [$interval, $totalDays] = $this->proposed($locked, $endsOn, $returnTime);
            $suggestion = null;
            if ($endsOn > $this->date($locked, 'ends_on')) {
                $suggestion = $this->pricing->quoteForPolicyOverride($vehicle,
                    RentalPeriod::fromStrings($this->date($locked, 'ends_on'), $endsOn), $admin->id)->finalTotal;
            }

            return [...$context, 'booking_public_id' => $locked->public_id,
                'proposed' => ['ends_on' => $endsOn, 'return_time' => $this->time($returnTime), 'total_days' => $totalDays,
                    'added_days' => max(0, $totalDays - $context['base_snapshot']['total_days'])],
                'available' => $this->availability->isAvailable($vehicle, $this->date($locked, 'starts_on'), $endsOn, $locked->id, $locked->pickup_time, $returnTime),
                'suggested_surcharge' => $suggestion];
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{booking:Booking,extension:BookingExtension,replayed:bool}
     */
    public function extend(Booking $booking, User $admin, array $input, ?string $requestId = null): array
    {
        app(AdminCapabilityAuthorizer::class)->assert($admin->id, 'extend_bookings');
        $reason = trim((string) ($input['reason'] ?? ''));
        $key = (string) ($input['idempotency_key'] ?? '');
        $surcharge = $input['surcharge'] ?? null;
        if (! Str::isUuid($key) || ! is_int($surcharge) || $surcharge < 0 || $surcharge > 99999999 || $reason === '' || mb_strlen($reason) > 1000) {
            throw new BookingException('invalid_extension', 'An operation key, explicit nonnegative surcharge and reason are required.', 422);
        }
        $key = strtolower($key);
        $endsOn = (string) ($input['ends_on'] ?? '');
        $returnTime = $input['return_time'] ?? null;
        if ($returnTime !== null && (! is_string($returnTime) || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $returnTime) !== 1)) {
            throw new BookingException('invalid_extension_period', 'Return time must use HH:mm.', 422);
        }
        $canonical = [
            'expected_state' => (string) ($input['expected_state'] ?? ''),
            'expected_price_snapshot_id' => (int) ($input['expected_price_snapshot_id'] ?? 0),
            'expected_price_snapshot_version' => (int) ($input['expected_price_snapshot_version'] ?? 0),
            'ends_on' => $endsOn, 'return_time' => $returnTime, 'surcharge' => $surcharge, 'reason' => $reason,
        ];
        $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
        try {
            return DB::transaction(function () use ($booking, $admin, $key, $reason, $surcharge, $endsOn, $returnTime, $canonical, $requestHash, $requestId): array {
                app(AdminCapabilityAuthorizer::class)->assert($admin->id, 'extend_bookings');
                $vehicle = $this->availability->lockVehicle((int) $booking->vehicle_id);
                $locked = Booking::query()->lockForUpdate()->findOrFail($booking->id);
                if ($locked->vehicle_id !== $vehicle->id) {
                    throw $this->stale();
                }
                $prior = $locked->extensions()->where('idempotency_key', $key)->first();
                if ($prior !== null) {
                    if (! hash_equals($prior->request_hash, $requestHash)) {
                        throw new BookingException('idempotency_key_reused', 'This operation key was already used for another extension.', 409);
                    }

                    return ['booking' => $locked, 'extension' => $prior, 'replayed' => true];
                }
                $context = $this->requiredContext($locked);
                if (! hash_equals($context['expected_state'], $canonical['expected_state'])
                    || $context['base_snapshot']['id'] !== $canonical['expected_price_snapshot_id']
                    || $context['base_snapshot']['version'] !== $canonical['expected_price_snapshot_version']) {
                    throw $this->stale();
                }
                [, $totalDays] = $this->proposed($locked, $endsOn, $returnTime);
                $this->availability->assertAvailable($vehicle, $this->date($locked, 'starts_on'), $endsOn, $locked->id, $locked->pickup_time, $returnTime);
                $base = $locked->priceSnapshots()->firstOrFail();
                $oldValues = $this->dateValues($locked);
                $locked->forceFill(['ends_on' => $endsOn, 'return_time' => $returnTime, 'reminder_version' => (int) $locked->reminder_version + 1])->save();
                $snapshot = $this->snapshots->appendExtension($locked, $base, $surcharge, $totalDays, $reason, $admin, $requestId);
                $extension = $locked->extensions()->create([
                    'idempotency_key' => $key, 'request_hash' => $requestHash, 'base_price_snapshot_id' => $base->id,
                    'result_price_snapshot_id' => $snapshot->id, 'previous_ends_on' => $oldValues['ends_on'],
                    'previous_return_time' => $oldValues['return_time'], 'ends_on' => $endsOn, 'return_time' => $this->preciseTime($returnTime),
                    'surcharge' => $surcharge, 'reason' => $reason, 'actor_admin_id' => $admin->id, 'actor_name' => $admin->name,
                ]);
                $this->availability->syncBookingOccupancy($locked);
                AuditLog::query()->create(['actor_type' => ActorType::Admin, 'actor_admin_id' => $admin->id,
                    'subject_type' => Booking::class, 'subject_id' => $locked->public_id, 'action' => 'booking.extended',
                    'old_values' => [...$oldValues, 'price_snapshot_id' => $base->id, 'final_total' => $base->final_total],
                    'new_values' => [...$this->dateValues($locked), 'extension_id' => $extension->id, 'price_snapshot_id' => $snapshot->id,
                        'surcharge' => $surcharge, 'final_total' => $snapshot->final_total, 'reason' => $reason], 'request_id' => $requestId]);
                $this->events->recordDatesChanged($locked, BookingActor::admin($admin->id), $oldValues, $this->dateValues($locked), $requestId);
                app(BookingService::class)->closeCompetingRequests($locked, $requestId);

                return ['booking' => $locked->fresh() ?? $locked, 'extension' => $extension, 'replayed' => false];
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, (int) $booking->vehicle_id, $this->date($booking, 'starts_on'), $endsOn);
        }
    }

    /** @return ExtensionContext */
    private function requiredContext(Booking $booking): array
    {
        return $this->context($booking) ?? throw new BookingException('invalid_booking_transition', 'Only approved or active rentals with an agreed price can be extended.', 409);
    }

    /** @return array{RentalInterval, int} */
    private function proposed(Booking $booking, string $endsOn, ?string $returnTime): array
    {
        try {
            if ($returnTime !== null && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $returnTime) !== 1) {
                throw new InvalidArgumentException('Invalid return time.');
            }
            $interval = RentalInterval::fromDates($this->date($booking, 'starts_on'), $endsOn, $booking->pickup_time, $returnTime);
            $old = $this->availability->bookingInterval($booking, false);
            if (! $interval->endsAt->isAfter($old->endsAt)) {
                throw new InvalidArgumentException('The new return must be after the current return.');
            }

            return [$interval, RentalPeriod::fromStrings($this->date($booking, 'starts_on'), $endsOn)->totalDays()];
        } catch (InvalidArgumentException $exception) {
            throw new BookingException('invalid_extension_period', $exception->getMessage(), 422);
        }
    }

    private function fingerprint(Booking $booking, BookingPriceSnapshot $snapshot): string
    {
        return hash('sha256', json_encode([$booking->id, $booking->vehicle_id, $this->dateValues($booking),
            $this->preciseTime($booking->pickup_time), $this->preciseTime($booking->return_time),
            $booking->bookingStatus()->value, $snapshot->id, $snapshot->version, $snapshot->final_total,
            $snapshot->total_days, $snapshot->currency], JSON_THROW_ON_ERROR));
    }

    private function stale(): BookingException
    {
        return new BookingException('booking_extension_stale', 'The rental or its price changed. Review the latest details before extending it.', 409);
    }

    /** @return array{starts_on: string, ends_on: string, pickup_time: string|null, return_time: string|null} */
    private function dateValues(Booking $booking): array
    {
        return ['starts_on' => $this->date($booking, 'starts_on'), 'ends_on' => $this->date($booking, 'ends_on'),
            'pickup_time' => $this->preciseTime($booking->pickup_time), 'return_time' => $this->preciseTime($booking->return_time)];
    }

    private function date(Booking $booking, string $key): string
    {
        return $booking->getAttribute($key)->format('Y-m-d');
    }

    private function time(?string $value): ?string
    {
        return $value === null || $value === '' ? null : substr($value, 0, 5);
    }

    private function preciseTime(?string $value): ?string
    {
        return $value === null || $value === '' ? null : (strlen($value) === 5 ? $value.':00' : $value);
    }
}
