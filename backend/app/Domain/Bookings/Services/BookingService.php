<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\RentalInterval;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingDatesData;
use App\Domain\Bookings\Data\ChangeBookingVehicleData;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Data\SwapBookingVehicleData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Shared\Enums\ActorType;
use App\Jobs\ExpireBookingRequest;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BookingService
{
    /** Closed requests that can be offered again with another vehicle. */
    public const REOFFERABLE_STATUSES = [BookingStatus::CancelledUnavailable, BookingStatus::Expired];

    public function __construct(
        private readonly BookingStateMachine $stateMachine,
        private readonly BookingStatusMutationGuard $statusGuard,
        private readonly BookingAvailabilityService $availability,
        private readonly PricingService $pricing,
        private readonly BookingPriceSnapshotService $snapshots,
        private readonly BookingEventRecorder $events,
        private readonly PendingRequestPolicy $pendingPolicy,
    ) {}

    public function create(CreateBookingData $data, BookingActor $actor, ?string $requestId = null): Booking
    {
        if ($actor->type === ActorType::Admin) {
            $this->assertActor($actor, ActorType::Admin, 'create_bookings');
            if (trim((string) $data->depositNote) !== '') {
                $this->assertActor($actor, ActorType::Admin);
            }
        }
        $this->assertOverride($actor, $data->rentalPolicyOverride, $data->rentalPolicyOverrideReason);
        $historical = $data->entryMode === 'historical';
        $allowedStatuses = $historical ? [BookingStatus::Active, BookingStatus::Completed] : [BookingStatus::Pending, BookingStatus::Approved];
        if (! in_array($data->entryMode, ['standard', 'historical'], true) || ! in_array($data->initialStatus, $allowedStatuses, true)) {
            throw new BookingException('invalid_initial_booking_status', 'The initial status does not match the selected entry mode.', 422);
        }
        if ($historical || $data->manualTotal !== null || $data->initialStatus === BookingStatus::Approved) {
            $this->assertActor($actor, ActorType::Admin, 'create_bookings');
        }

        if ($data->helmetsQuantity < 0 || $data->helmetsQuantity > 4) {
            throw new BookingException('invalid_helmets_quantity', 'Helmets quantity must be between 0 and 4.', 422);
        }

        $deliveryAddress = trim((string) $data->deliveryAddress);

        if ($data->deliveryRequired && $deliveryAddress === '') {
            throw new BookingException('delivery_address_required', 'A delivery address is required when delivery is requested.', 422);
        }

        $this->assertCustomerOwnership($actor, $data->customerId);

        if (in_array($data->source, [BookingSource::Telegram, BookingSource::Website], true)
            && $actor->type !== ActorType::Admin
            && ($data->termsAcceptedAt === null || trim((string) $data->termsVersion) === '')) {
            throw new BookingException('terms_acceptance_required', 'Current rental terms must be accepted.', 422);
        }

        $period = $this->period($data->startsOn, $data->endsOn);
        $pickupTime = $this->normalizeTime($data->pickupTime);
        $returnTime = $this->normalizeTime($data->returnTime);
        $this->assertRentalTimeRange($data->startsOn, $data->endsOn, $pickupTime, $returnTime);
        $this->assertHistoricalEntry($data, $actor, $pickupTime, $returnTime);

        try {
            return DB::transaction(function () use ($data, $actor, $requestId, $period, $pickupTime, $returnTime, $deliveryAddress, $historical): Booking {
                if (! Customer::query()->whereKey($data->customerId)->exists()) {
                    throw new BookingException('customer_not_found', 'Customer was not found.', 404, [
                        'customer_id' => $data->customerId,
                    ]);
                }

                $vehicle = $this->availability->lockVehicle($data->vehicleId);
                $this->assertAdmission($vehicle, $period, $actor, $data->rentalPolicyOverride, $pickupTime, $returnTime);
                if ($historical) {
                    $this->availability->assertHistoricalAvailable($vehicle, RentalInterval::fromDates($data->startsOn, $data->endsOn, $pickupTime, $returnTime));
                } else {
                    $this->availability->assertAvailable($vehicle, $data->startsOn, $data->endsOn, pickupTime: $pickupTime, returnTime: $returnTime);
                }
                $quote = $actor->type === ActorType::Admin
                    ? $this->pricing->quoteForPolicyOverride($vehicle, $period, (int) $actor->adminId)
                    : $this->pricing->quote($vehicle, $period);
                $now = CarbonImmutable::now();
                $deadline = $data->initialStatus === BookingStatus::Pending
                    ? $this->pendingPolicy->deadline($now, $data->startsOn, $pickupTime) : null;
                if ($deadline !== null) {
                    $this->pendingPolicy->assertOpen($deadline);
                }

                $booking = $this->statusGuard->run(fn (): Booking => Booking::query()->create([
                    'customer_id' => $data->customerId,
                    'vehicle_id' => $vehicle->id,
                    'starts_on' => $data->startsOn,
                    'ends_on' => $data->endsOn,
                    'pickup_time' => $pickupTime,
                    'return_time' => $returnTime,
                    'status' => $data->initialStatus,
                    'source' => $data->source,
                    'historical_entry' => $historical,
                    'historical_recorded_at' => $historical ? $now : null,
                    'client_comment' => $data->clientComment,
                    'admin_note' => $data->adminNote,
                    'deposit_note' => $data->depositNote,
                    'helmets_quantity' => $data->helmetsQuantity,
                    'delivery_required' => $data->deliveryRequired,
                    'delivery_address' => $data->deliveryRequired ? $deliveryAddress : null,
                    'terms_accepted_at' => $data->termsAcceptedAt,
                    'terms_version' => $data->termsVersion,
                    'created_by_admin_id' => $actor->adminId,
                    'request_policy_version' => PendingRequestPolicy::VERSION,
                    'submitted_at' => $now,
                    'pending_expires_at' => $deadline,
                    'prepayment_amount' => null,
                    'prepayment_currency' => 'THB',
                    'reminder_version' => $data->initialStatus === BookingStatus::Approved ? 1 : 0,
                    'approved_at' => $data->initialStatus === BookingStatus::Approved ? $now : null,
                ]));

                $this->snapshots->createInitial($booking, $quote, $actor, $data->manualTotal, $data->manualPriceReason, $requestId);
                $this->availability->syncBookingOccupancy($booking);
                $this->events->recordInitialStatus($booking, $actor, [
                    'source' => $data->source->value, 'historical_entry' => $historical,
                    ...($historical ? ['reason' => trim((string) $data->historicalReason), 'recorded_at' => $now->toIso8601String(), 'confirmed' => true] : []),
                ], $requestId);
                $this->recordOverride($booking, $actor, $data->rentalPolicyOverride, $data->rentalPolicyOverrideReason, $requestId);
                if ($deadline !== null) {
                    $this->scheduleExpiry($booking);
                } elseif (! $historical) {
                    $this->closeCompetingRequests($booking, $requestId);
                }

                return $booking->fresh(['priceSnapshots', 'occupancy']) ?? $booking;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, $data->vehicleId, $data->startsOn, $data->endsOn);
        }
    }

    public function submitProcess(Booking $booking, BookingActor $actor, ?string $requestId = null): Booking
    {
        $this->assertActorIn($actor, [ActorType::Customer, ActorType::Service, ActorType::Admin]);

        try {
            return DB::transaction(function () use ($booking, $actor, $requestId): Booking {
                $locked = $this->lockBooking($booking);
                $this->assertCustomerOwnership($actor, (int) $locked->customer_id);
                $from = $locked->bookingStatus();
                $this->stateMachine->assertCanTransition($from, BookingStatus::Pending);
                $startsOn = $this->dateValue($locked, 'starts_on');
                $endsOn = $this->dateValue($locked, 'ends_on');
                $vehicle = $this->availability->lockVehicle((int) $locked->vehicle_id);
                $this->assertAdmission($vehicle, $this->period($startsOn, $endsOn), $actor, false, $locked->pickup_time, $locked->return_time);
                $this->availability->assertAvailable($vehicle, $startsOn, $endsOn, $locked->id, $locked->pickup_time, $locked->return_time);
                $quote = $actor->type === ActorType::Admin
                    ? $this->pricing->quoteForPolicyOverride($vehicle, $this->period($startsOn, $endsOn), (int) $actor->adminId)
                    : $this->pricing->quote($vehicle, $this->period($startsOn, $endsOn));

                $submittedAt = CarbonImmutable::now();
                $deadline = $this->pendingPolicy->deadline($submittedAt, $startsOn, $locked->pickup_time);
                $this->pendingPolicy->assertOpen($deadline);
                $this->saveStatus($locked, BookingStatus::Pending, [
                    'request_policy_version' => PendingRequestPolicy::VERSION,
                    'submitted_at' => $submittedAt,
                    'pending_expires_at' => $deadline,
                ]);
                $this->snapshots->createAutomatic($locked, $quote, $requestId);
                $this->availability->syncBookingOccupancy($locked);
                $this->events->recordStatus($locked, $from, BookingStatus::Pending, $actor, requestId: $requestId);
                $this->scheduleExpiry($locked);

                return $locked->fresh(['priceSnapshots', 'occupancy']) ?? $locked;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict(
                $exception,
                (int) $booking->vehicle_id,
                $this->dateValue($booking, 'starts_on'),
                $this->dateValue($booking, 'ends_on'),
            );
        }
    }

    /** @param bool $closeOnConflict false when a larger operation (a group approval) decides what to close */
    public function approve(Booking $booking, BookingActor $actor, ?string $requestId = null, bool $closeOnConflict = true): Booking
    {
        $this->assertActor($actor, ActorType::Admin);

        try {
            // The vehicle is re-checked and pinned to this booking in the same locked transaction.
            return $this->transition($booking, BookingStatus::Approved, $actor, [
                'approved_at' => now(),
                'pending_expires_at' => null,
            ], requestId: $requestId);
        } catch (BookingException $exception) {
            if ($exception->errorCode !== 'vehicle_unavailable' || ! $closeOnConflict) {
                throw $exception;
            }
            $this->closeUnavailableRequests([$booking], $requestId);

            throw self::closedUnavailable($exception);
        }
    }

    /**
     * Another confirmed booking already holds the vehicle: the open request cannot be confirmed,
     * so it is closed and the customer is told to pick other dates or another vehicle.
     *
     * @param  iterable<Booking>  $bookings
     */
    public function closeUnavailableRequests(iterable $bookings, ?string $requestId = null): void
    {
        DB::transaction(function () use ($bookings, $requestId): void {
            foreach ($bookings as $booking) {
                $locked = $this->lockBooking($booking);
                if ($locked->bookingStatus() !== BookingStatus::Pending) {
                    continue;
                }
                $this->transitionLocked($locked, BookingStatus::CancelledUnavailable, BookingActor::system(), [
                    'cancelled_at' => now(), 'cancellation_reason' => 'vehicle_unavailable',
                ], context: ['closed_on_approval' => true], requestId: $requestId);
            }
        }, 3);
    }

    public static function closedUnavailable(BookingException $previous): BookingException
    {
        return new BookingException('booking_closed_vehicle_unavailable',
            'The vehicle is already confirmed for another booking on these dates. The request was closed and the customer was offered other dates or another vehicle.',
            409, $previous->context, $previous);
    }

    /**
     * The customer confirms a request the team prepared and sent as a link.
     * Same checks as an admin approval: the request must still be open and the vehicle free.
     */
    public function confirmByCustomer(Booking $booking, BookingActor $actor, string $termsVersion, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Customer);

        try {
            return DB::transaction(function () use ($booking, $actor, $termsVersion, $requestId): Booking {
                $locked = $this->lockBooking($booking);
                if ($actor->customerId !== (int) $locked->customer_id) {
                    throw new BookingException('booking_customer_mismatch', 'The booking belongs to another customer.', 403);
                }
                if ($locked->bookingStatus() === BookingStatus::Approved) {
                    return $locked;
                }

                return $this->transitionLocked($locked, BookingStatus::Approved, $actor, [
                    'approved_at' => now(),
                    'pending_expires_at' => null,
                    'terms_accepted_at' => now(),
                    'terms_version' => $termsVersion,
                ], requestId: $requestId);
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict(
                $exception,
                (int) $booking->vehicle_id,
                $this->dateValue($booking, 'starts_on'),
                $this->dateValue($booking, 'ends_on'),
            );
        }
    }

    public function activate(Booking $booking, BookingActor $actor, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Admin);

        return $this->transition($booking, BookingStatus::Active, $actor, [
            'activated_at' => now(),
        ], requestId: $requestId);
    }

    public function complete(Booking $booking, BookingActor $actor, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Admin, 'complete_rentals');

        return $this->transition($booking, BookingStatus::Completed, $actor, [
            'completed_at' => now(),
        ], requestId: $requestId);
    }

    public function restoreCompletion(Booking $booking, BookingActor $actor, string $reason, int $completionHistoryId, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Admin);
        $reason = $this->requiredReason($reason);

        try {
            return DB::transaction(function () use ($booking, $actor, $reason, $completionHistoryId, $requestId): Booking {
                $locked = $this->lockBooking($booking);
                $this->assertActor($actor, ActorType::Admin);
                $latest = $locked->statusHistory()->reorder('id', 'desc')->first();
                if ($locked->bookingStatus() === BookingStatus::Active
                    && ($latest?->contextValues()['action'] ?? null) === 'restored_completion'
                    && (int) ($latest->contextValues()['completion_history_id'] ?? 0) === $completionHistoryId) {
                    return $locked;
                }
                $this->stateMachine->assertCanRestoreCompletion($locked->bookingStatus());
                if ($latest === null || $latest->id !== $completionHistoryId
                    || $latest->from_status !== BookingStatus::Active || $latest->to_status !== BookingStatus::Completed
                    || $latest->actor_type !== ActorType::Admin || $latest->actor_admin_id === null
                    || $locked->completed_at === null) {
                    throw new BookingException('completion_history_missing', 'The completed rental has no matching administrator completion record. Review its history before restoring it.', 409);
                }
                $vehicle = $this->availability->lockVehicle((int) $locked->vehicle_id);
                $startsOn = $this->dateValue($locked, 'starts_on');
                $endsOn = $this->dateValue($locked, 'ends_on');
                $this->availability->assertAvailable($vehicle, $startsOn, $endsOn, $locked->id, $locked->pickup_time, $locked->return_time);
                // Also fail closed if a legacy/corrupt booking has lost its occupancy row.
                $overlaps = Booking::query()->where('vehicle_id', $locked->vehicle_id)->whereKeyNot($locked->id)
                    ->whereDate('starts_on', '<=', $endsOn)->whereDate('ends_on', '>=', $startsOn)->get();
                if ($overlaps->contains(fn (Booking $other): bool => $other->blocksAvailability()
                    && $this->availability->bookingInterval($other, false)->overlaps($this->availability->bookingInterval($locked, false)))) {
                    throw new BookingException('vehicle_unavailable', 'Another booking occupies these rental dates.', 409);
                }
                $completedAt = $locked->completed_at->toIso8601String();
                $this->saveStatus($locked, BookingStatus::Active, ['completed_at' => null]);
                $this->availability->syncBookingOccupancy($locked);
                $this->events->recordStatus($locked, BookingStatus::Completed, BookingStatus::Active, $actor, $reason,
                    ['action' => 'restored_completion', 'completion_history_id' => $completionHistoryId, 'completed_at' => $completedAt], $requestId);
                $this->closeCompetingRequests($locked, $requestId);

                return $locked->fresh(['occupancy']) ?? $locked;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, (int) $booking->vehicle_id, $this->dateValue($booking, 'starts_on'), $this->dateValue($booking, 'ends_on'));
        }
    }

    public function cancelByAdmin(Booking $booking, BookingActor $actor, string $reason, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Admin);

        return $this->transition($booking, BookingStatus::Cancelled, $actor, [
            'cancelled_at' => now(),
            'cancellation_reason' => $this->requiredReason($reason),
        ], $reason, requestId: $requestId);
    }

    public function rejectPending(Booking $booking, BookingActor $actor, string $reason, ?string $requestId = null): Booking
    {
        $this->assertActor($actor, ActorType::Admin);
        $reason = $this->requiredReason($reason);

        return DB::transaction(function () use ($booking, $actor, $reason, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            if ($locked->bookingStatus() !== BookingStatus::Pending) {
                throw new BookingException('booking_not_pending', 'Only pending requests can be rejected.', 409);
            }
            if ($locked->pendingExpiresAt() !== null) {
                $this->pendingPolicy->assertOpen($locked->pendingExpiresAt());
            }

            return $this->transitionLocked($locked, BookingStatus::Cancelled, $actor,
                ['cancelled_at' => now(), 'cancellation_reason' => $reason], $reason,
                ['action' => 'reject_pending'], $requestId);
        }, 3);
    }

    public function cancelByClient(
        Booking $booking,
        BookingActor $actor,
        ?string $reason = null,
        ?DateTimeInterface $at = null,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Customer);

        return DB::transaction(function () use ($booking, $actor, $reason, $at, $requestId): Booking {
            $locked = $this->lockBooking($booking);

            if ($actor->customerId !== (int) $locked->customer_id) {
                throw new BookingException('booking_customer_mismatch', 'The booking belongs to another customer.', 403);
            }

            if ($locked->bookingStatus() === BookingStatus::CancelledByClient) {
                return $locked;
            }
            app(CustomerCancellationPolicy::class)->assertAllowed($locked, $at);

            return $this->transitionLocked($locked, BookingStatus::CancelledByClient, $actor, [
                'cancelled_at' => now(),
                'cancellation_reason' => $this->optionalReason($reason),
            ], $this->optionalReason($reason), requestId: $requestId);
        }, 3);
    }

    public function expire(Booking $booking, ?DateTimeInterface $at = null, ?string $requestId = null): Booking
    {
        return DB::transaction(function () use ($booking, $at, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            $expiresAt = $locked->pendingExpiresAt();
            $now = CarbonImmutable::instance($at ?? now());

            if ($locked->bookingStatus() !== BookingStatus::Pending || $expiresAt === null || $expiresAt->isAfter($now)) {
                throw new BookingException('booking_not_due_for_expiry', 'Booking is not due for expiry.', 409);
            }

            return $this->transitionLocked($locked, BookingStatus::Expired, BookingActor::system(), [
                'expired_at' => $now,
            ], requestId: $requestId);
        }, 3);
    }

    public function markNoShow(
        Booking $booking,
        BookingActor $actor,
        ?string $reason = null,
        ?DateTimeInterface $at = null,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);

        return DB::transaction(function () use ($booking, $actor, $reason, $at, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            $this->stateMachine->assertCanTransition($locked->bookingStatus(), BookingStatus::NoShow);
            $this->assertRentalStarted($locked, $at);

            return $this->transitionLocked($locked, BookingStatus::NoShow, $actor, [
                'no_show_at' => CarbonImmutable::instance($at ?? now()),
                'no_show_reason' => $this->optionalReason($reason),
            ], $this->optionalReason($reason), requestId: $requestId);
        }, 3);
    }

    public function changeDates(
        Booking $booking,
        ChangeBookingDatesData $data,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);
        $this->assertOverride($actor, $data->rentalPolicyOverride, $data->rentalPolicyOverrideReason);
        $period = $this->period($data->startsOn, $data->endsOn);
        $pickupTime = $this->normalizeTime($data->pickupTime);
        $returnTime = $this->normalizeTime($data->returnTime);
        $this->assertRentalTimeRange($data->startsOn, $data->endsOn, $pickupTime, $returnTime);

        try {
            return DB::transaction(function () use ($booking, $data, $actor, $requestId, $period, $pickupTime, $returnTime): Booking {
                $locked = $this->lockBooking($booking);

                if (! in_array($locked->bookingStatus(), [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true)) {
                    throw new BookingException('booking_dates_locked', 'Dates cannot be changed in the current booking status.', 409, [
                        'status' => $locked->bookingStatus()->value,
                    ]);
                }

                $vehicle = $this->availability->lockVehicle((int) $locked->vehicle_id);
                $this->assertAdmission($vehicle, $period, $actor, $data->rentalPolicyOverride, $pickupTime, $returnTime);
                $this->availability->assertAvailable($vehicle, $data->startsOn, $data->endsOn, $locked->id, $pickupTime, $returnTime);
                $quote = $this->pricing->quoteForPolicyOverride($vehicle, $period, (int) $actor->adminId);
                $oldValues = $this->bookingDateValues($locked);

                $dateAttributes = [
                    'starts_on' => $data->startsOn,
                    'ends_on' => $data->endsOn,
                    'pickup_time' => $pickupTime,
                    'return_time' => $returnTime,
                ];

                if ($locked->bookingStatus() === BookingStatus::Approved) {
                    $dateAttributes['reminder_version'] = (int) $locked->reminder_version + 1;
                }
                if ($locked->bookingStatus() === BookingStatus::Pending && (int) $locked->request_policy_version >= PendingRequestPolicy::VERSION) {
                    $this->pendingPolicy->assertOpen($locked->pendingExpiresAt() ?? CarbonImmutable::now());
                    $submittedAt = $locked->submittedAt();
                    if ($submittedAt === null) {
                        throw new BookingException('invalid_request_timestamp', 'Request submission timestamp is missing.', 500);
                    }
                    $deadline = $this->pendingPolicy->deadline($submittedAt, $data->startsOn, $pickupTime);
                    $this->pendingPolicy->assertOpen($deadline);
                    $dateAttributes['pending_expires_at'] = $deadline;
                }

                $locked->forceFill($dateAttributes)->save();

                $this->availability->syncBookingOccupancy($locked);
                $this->snapshots->createAutomatic($locked, $quote, $requestId);
                $this->events->recordDatesChanged($locked, $actor, $oldValues, $this->bookingDateValues($locked), $requestId);
                $this->recordOverride($locked, $actor, $data->rentalPolicyOverride, $data->rentalPolicyOverrideReason, $requestId);
                if ($locked->bookingStatus() === BookingStatus::Pending) {
                    $this->scheduleExpiry($locked);
                } else {
                    $this->closeCompetingRequests($locked, $requestId);
                }

                return $locked->fresh(['priceSnapshots', 'occupancy']) ?? $locked;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, (int) $booking->vehicle_id, $data->startsOn, $data->endsOn);
        }
    }

    /**
     * The customer moves their own booking to new dates on the same bike, with one time for pickup
     * and return. Allowed on the same terms as cancelling it themselves. With $preview nothing is
     * saved: the checks run and the new price comes back for the customer to confirm.
     *
     * @return array{booking: Booking, quote: PriceQuote}
     */
    public function changeDatesByClient(
        Booking $booking,
        string $startsOn,
        string $endsOn,
        string $time,
        BookingActor $actor,
        bool $preview = false,
        ?string $requestId = null,
    ): array {
        $this->assertActor($actor, ActorType::Customer);
        $period = $this->period($startsOn, $endsOn);
        $pickupTime = $this->normalizeTime($time);
        $this->assertRentalTimeRange($startsOn, $endsOn, $pickupTime, $pickupTime);

        try {
            return DB::transaction(function () use ($booking, $startsOn, $endsOn, $actor, $preview, $requestId, $period, $pickupTime): array {
                $locked = $this->lockBooking($booking);
                if ($actor->customerId !== (int) $locked->customer_id) {
                    throw new BookingException('booking_customer_mismatch', 'The booking belongs to another customer.', 403);
                }
                app(CustomerCancellationPolicy::class)->assertDatesChangeAllowed($locked);

                $vehicle = $this->availability->lockVehicle((int) $locked->vehicle_id);
                $this->assertAdmission($vehicle, $period, $actor, false, $pickupTime, $pickupTime);
                $this->availability->assertAvailable($vehicle, $startsOn, $endsOn, $locked->id, $pickupTime, $pickupTime);
                $quote = $this->pricing->quote($vehicle, $period);
                if ($preview) {
                    return ['booking' => $locked, 'quote' => $quote];
                }

                $oldValues = $this->bookingDateValues($locked);
                $attributes = ['starts_on' => $startsOn, 'ends_on' => $endsOn, 'pickup_time' => $pickupTime, 'return_time' => $pickupTime];
                if ($locked->bookingStatus() === BookingStatus::Approved) {
                    $attributes['reminder_version'] = (int) $locked->reminder_version + 1;
                }
                if ($locked->bookingStatus() === BookingStatus::Pending && (int) $locked->request_policy_version >= PendingRequestPolicy::VERSION) {
                    $submittedAt = $locked->submittedAt();
                    if ($submittedAt === null) {
                        throw new BookingException('invalid_request_timestamp', 'Request submission timestamp is missing.', 500);
                    }
                    $deadline = $this->pendingPolicy->deadline($submittedAt, $startsOn, $pickupTime);
                    $this->pendingPolicy->assertOpen($deadline);
                    $attributes['pending_expires_at'] = $deadline;
                }

                $locked->forceFill($attributes)->save();
                $this->availability->syncBookingOccupancy($locked);
                $this->snapshots->createAutomatic($locked, $quote, $requestId);
                $this->events->recordDatesChanged($locked, $actor, $oldValues, $this->bookingDateValues($locked), $requestId);
                if ($locked->bookingStatus() === BookingStatus::Pending) {
                    $this->scheduleExpiry($locked);
                } else {
                    $this->closeCompetingRequests($locked, $requestId);
                }

                return ['booking' => $locked->fresh(['priceSnapshots', 'occupancy']) ?? $locked, 'quote' => $quote];
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, (int) $booking->vehicle_id, $startsOn, $endsOn);
        }
    }

    /** The customer changes helmets or delivery of their own booking; the team is told. */
    public function updateOptionsByClient(
        Booking $booking,
        int $helmetsQuantity,
        bool $deliveryRequired,
        ?string $deliveryAddress,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Customer);
        if ($helmetsQuantity < 0 || $helmetsQuantity > 4) {
            throw new BookingException('invalid_helmets_quantity', 'Helmets quantity must be between 0 and 4.', 422);
        }
        $address = $this->nullableString($deliveryAddress);
        if ($deliveryRequired && $address === null) {
            throw new BookingException('delivery_address_required', 'A delivery address is required when delivery is requested.', 422);
        }

        return DB::transaction(function () use ($booking, $helmetsQuantity, $deliveryRequired, $address, $actor, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            if ($actor->customerId !== (int) $locked->customer_id) {
                throw new BookingException('booking_customer_mismatch', 'The booking belongs to another customer.', 403);
            }
            if (! app(CustomerCancellationPolicy::class)->describeChanges($locked)['can_change_options']) {
                throw new BookingException('booking_options_locked', 'Options cannot be changed in the current booking status.', 409, [
                    'status' => $locked->bookingStatus()->value,
                ]);
            }
            $old = ['helmets_quantity' => (int) $locked->helmets_quantity, 'delivery_required' => (bool) $locked->delivery_required,
                'delivery_address' => $this->nullableString($locked->delivery_address)];
            $new = ['helmets_quantity' => $helmetsQuantity, 'delivery_required' => $deliveryRequired,
                'delivery_address' => $deliveryRequired ? $address : null];
            if ($old === $new) {
                return $locked;
            }
            $locked->forceFill($new)->save();
            $this->events->recordOptionsChangedByClient($locked, $actor, $old, $new, $requestId);

            return $locked;
        }, 3);
    }

    /** Moves a live booking to another vehicle that is free for the same period. */
    public function changeVehicle(
        Booking $booking,
        ChangeBookingVehicleData $data,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);

        try {
            return DB::transaction(function () use ($booking, $data, $actor, $requestId): Booking {
                $oldVehicleId = (int) $booking->vehicle_id;
                if ($data->vehicleId === $oldVehicleId) {
                    throw new BookingException('booking_vehicle_unchanged', 'Choose a different vehicle.', 422);
                }
                // Same vehicle -> booking lock order as every other mutation; both
                // vehicles are taken in id order so two swaps cannot deadlock.
                $vehicles = [];
                foreach ([min($oldVehicleId, $data->vehicleId), max($oldVehicleId, $data->vehicleId)] as $vehicleId) {
                    $vehicles[$vehicleId] = $this->availability->lockVehicle($vehicleId);
                }
                $locked = Booking::query()->lockForUpdate()->find($booking->id);
                if (! $locked instanceof Booking) {
                    throw new BookingException('booking_not_found', 'Booking was not found.', 404);
                }
                if ((int) $locked->vehicle_id !== $oldVehicleId) {
                    throw new BookingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', 409);
                }
                if (! in_array($locked->bookingStatus(), [BookingStatus::Pending, BookingStatus::Approved, BookingStatus::Active], true)) {
                    throw new BookingException('booking_vehicle_locked', 'The vehicle cannot be changed in the current booking status.', 409, [
                        'status' => $locked->bookingStatus()->value,
                    ]);
                }

                if ($locked->booking_group_id !== null && Booking::query()->where('booking_group_id', $locked->booking_group_id)
                    ->whereKeyNot($locked->id)->where('vehicle_id', $data->vehicleId)
                    ->whereNotIn('status', [BookingStatus::Cancelled->value, BookingStatus::CancelledByClient->value])->exists()) {
                    throw new BookingException('booking_group_vehicle_duplicate', 'This bike is already in the booking.', 422);
                }

                $oldVehicle = $vehicles[$oldVehicleId];
                $newVehicle = $vehicles[$data->vehicleId];
                if ($newVehicle->archived_at !== null || ! $newVehicle->is_active) {
                    throw new BookingException('vehicle_not_bookable', 'This vehicle is not in service.', 422);
                }
                $dates = $this->bookingDateValues($locked);
                $this->availability->assertAvailable($newVehicle, $dates['starts_on'], $dates['ends_on'], $locked->id,
                    $dates['pickup_time'], $dates['return_time']);
                $quote = $data->acceptNewPrice
                    ? $this->pricing->quoteForPolicyOverride($newVehicle, $this->period($dates['starts_on'], $dates['ends_on']), (int) $actor->adminId)
                    : null;
                $previousPrice = $locked->priceSnapshots()->first();

                // Pickup reminders read the vehicle when they are sent, so they stay scheduled.
                $locked->forceFill(['vehicle_id' => $newVehicle->id])->save();
                $locked->setRelation('vehicle', $newVehicle);

                $this->availability->syncBookingOccupancy($locked);
                if ($quote !== null) {
                    $this->snapshots->createAutomatic($locked, $quote, $requestId);
                }
                $currentPrice = $locked->priceSnapshots()->first();
                $this->events->recordVehicleChanged($locked, $actor, [
                    'vehicle_id' => $oldVehicle->id, 'vehicle_name' => (string) $oldVehicle->name,
                    'final_total' => $previousPrice === null ? null : (int) $previousPrice->final_total,
                ], [
                    'vehicle_id' => $newVehicle->id, 'vehicle_name' => (string) $newVehicle->name,
                    'price_mode' => $data->acceptNewPrice ? 'new' : 'keep',
                    'final_total' => $currentPrice === null ? null : (int) $currentPrice->final_total,
                ], $requestId);
                if ($locked->bookingStatus() !== BookingStatus::Pending) {
                    $this->closeCompetingRequests($locked, $requestId);
                }

                return $locked->fresh(['priceSnapshots', 'occupancy', 'vehicle']) ?? $locked;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, $data->vehicleId,
                $this->dateValue($booking, 'starts_on'), $this->dateValue($booking, 'ends_on'));
        }
    }

    /**
     * The customer moves to another bike in the middle of the rental. The booking
     * is cut at the swap moment and a linked booking on the new bike continues it
     * to the same end. The agreed total is split between the pieces by rental
     * days; payments, deposit and documents stay on the first piece.
     */
    public function swapVehicleFromDate(
        Booking $booking,
        SwapBookingVehicleData $data,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);
        $this->assertActor($actor, ActorType::Admin, 'create_bookings');
        $swapTime = $this->normalizeTime($data->swapTime);
        if ($swapTime === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data->swapOn) !== 1) {
            throw new BookingException('invalid_swap_moment', 'Choose the swap date and time.', 422);
        }

        try {
            return DB::transaction(function () use ($booking, $data, $actor, $requestId, $swapTime): Booking {
                $oldVehicleId = (int) $booking->vehicle_id;
                if ($data->vehicleId === $oldVehicleId) {
                    throw new BookingException('booking_vehicle_unchanged', 'Choose a different vehicle.', 422);
                }
                // Both vehicles in id order, then the booking: the lock order of every other mutation.
                $vehicles = [];
                foreach ([min($oldVehicleId, $data->vehicleId), max($oldVehicleId, $data->vehicleId)] as $vehicleId) {
                    $vehicles[$vehicleId] = $this->availability->lockVehicle($vehicleId);
                }
                $locked = Booking::query()->lockForUpdate()->find($booking->id);
                if (! $locked instanceof Booking) {
                    throw new BookingException('booking_not_found', 'Booking was not found.', 404);
                }
                if ((int) $locked->vehicle_id !== $oldVehicleId) {
                    throw new BookingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', 409);
                }
                $status = $locked->bookingStatus();
                if (! in_array($status, [BookingStatus::Approved, BookingStatus::Active], true)) {
                    throw new BookingException('booking_swap_locked', 'A bike can be swapped from a date only in a confirmed or active booking.', 409, [
                        'status' => $status->value,
                    ]);
                }
                $oldVehicle = $vehicles[$oldVehicleId];
                $newVehicle = $vehicles[$data->vehicleId];
                if ($newVehicle->archived_at !== null || ! $newVehicle->is_active) {
                    throw new BookingException('vehicle_not_bookable', 'This vehicle is not in service.', 422);
                }
                $dates = $this->bookingDateValues($locked);
                if ($data->swapOn <= $dates['starts_on'] || $data->swapOn >= $dates['ends_on']) {
                    throw new BookingException('invalid_swap_date', 'The swap date must be after the pickup day and before the return day.', 422);
                }
                $timezone = $this->businessTimezone();
                $swapAt = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', "{$data->swapOn} {$swapTime}", $timezone);
                $alreadyHappened = $swapAt instanceof CarbonImmutable && $swapAt->lte(CarbonImmutable::now($timezone));
                if ($alreadyHappened && $status !== BookingStatus::Active) {
                    throw new BookingException('booking_swap_not_started', 'Mark the bike as handed over before recording a swap in the past.', 409);
                }
                $this->availability->assertAvailable($newVehicle, $data->swapOn, $dates['ends_on'], null, $swapTime, $dates['return_time']);

                $admin = User::query()->findOrFail($actor->adminId);
                $previous = $locked->priceSnapshots()->first();
                $firstDays = $this->period($dates['starts_on'], $data->swapOn)->totalDays();
                $secondDays = $this->period($data->swapOn, $dates['ends_on'])->totalDays();
                // [first piece, second piece]; together exactly the agreed total.
                $split = null;
                if ($previous !== null) {
                    $total = (int) $previous->final_total;
                    $first = (int) round($total * $firstDays / max(1, $firstDays + $secondDays));
                    $split = [$first, $total - $first];
                }
                $reason = "Bike swap on {$data->swapOn}: the agreed total is split by days";

                // 1. The current booking now ends at the swap moment on the old bike.
                $attributes = ['ends_on' => $data->swapOn, 'return_time' => $swapTime];
                if ($status === BookingStatus::Approved) {
                    $attributes['reminder_version'] = (int) $locked->reminder_version + 1;
                }
                $locked->forceFill($attributes)->save();
                $this->availability->syncBookingOccupancy($locked);
                $this->snapshots->createAutomatic($locked,
                    $this->pricing->quoteForPolicyOverride($oldVehicle, $this->period($dates['starts_on'], $data->swapOn), (int) $actor->adminId), $requestId);
                if ($split !== null) {
                    $this->snapshots->appendSwapSplit($locked, $split[0], $reason, $admin, $requestId);
                }

                // 2. The rest of the rental on the new bike, linked to the first piece.
                $next = $this->create(new CreateBookingData(
                    customerId: (int) $locked->customer_id,
                    vehicleId: (int) $newVehicle->id,
                    startsOn: $data->swapOn,
                    endsOn: $dates['ends_on'],
                    source: $locked->source,
                    initialStatus: $alreadyHappened ? BookingStatus::Active : BookingStatus::Approved,
                    pickupTime: $swapTime,
                    returnTime: $dates['return_time'],
                    helmetsQuantity: (int) $locked->helmets_quantity,
                    entryMode: $alreadyHappened ? 'historical' : 'standard',
                    historicalReason: $alreadyHappened ? 'Bike swap from booking #'.$this->shortPublicId((string) $locked->public_id) : null,
                    historicalConfirmed: $alreadyHappened,
                ), $actor, $requestId);
                $next->forceFill([
                    'swapped_from_booking_id' => $locked->id,
                    'contact_name' => $locked->contact_name,
                    'contact_phone' => $locked->contact_phone,
                    'contact_telegram' => $locked->contact_telegram,
                    'contact_snapshot' => $locked->getAttribute('contact_snapshot'),
                ])->save();
                if ($split !== null) {
                    $this->snapshots->appendSwapSplit($next, $split[1], $reason, $admin, $requestId);
                }

                $this->events->recordVehicleSwapped($locked, $next, $actor, $dates, $this->bookingDateValues($locked), [
                    'from_vehicle' => (string) $oldVehicle->name, 'to_vehicle' => (string) $newVehicle->name,
                ], $requestId);

                return $next->fresh(['priceSnapshots', 'occupancy', 'vehicle']) ?? $next;
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict($exception, $data->vehicleId, $data->swapOn, $this->dateValue($booking, 'ends_on'));
        }
    }

    /**
     * A request closed because its vehicle was taken gets a new pending request
     * for the same client, dates and delivery with another free vehicle. The
     * closed request keeps its history; the new one can be sent as an offer link.
     */
    public function reofferWithVehicle(
        Booking $closed,
        ChangeBookingVehicleData $data,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);
        $this->assertActor($actor, ActorType::Admin, 'create_bookings');

        return DB::transaction(function () use ($closed, $data, $actor, $requestId): Booking {
            $locked = $this->lockBooking($closed);
            if (! in_array($locked->bookingStatus(), self::REOFFERABLE_STATUSES, true)) {
                throw new BookingException('booking_reoffer_unavailable', 'Another vehicle can be offered only for a request closed as unavailable or expired.', 409, [
                    'status' => $locked->bookingStatus()->value,
                ]);
            }
            if ($data->vehicleId === (int) $locked->vehicle_id) {
                throw new BookingException('booking_vehicle_unchanged', 'Choose a different vehicle.', 422);
            }
            $newVehicle = Vehicle::query()->find($data->vehicleId);
            if (! $newVehicle instanceof Vehicle || $newVehicle->archived_at !== null || ! $newVehicle->is_active) {
                throw new BookingException('vehicle_not_bookable', 'This vehicle is not in service.', 422);
            }
            $previousPrice = $locked->priceSnapshots()->first();
            $keepPrice = ! $data->acceptNewPrice && $previousPrice !== null;
            $dates = $this->bookingDateValues($locked);
            $deliveryAddress = $this->nullableString($locked->delivery_address);

            $offer = $this->create(new CreateBookingData(
                customerId: (int) $locked->customer_id,
                vehicleId: (int) $newVehicle->id,
                startsOn: $dates['starts_on'],
                endsOn: $dates['ends_on'],
                source: $locked->source,
                initialStatus: BookingStatus::Pending,
                pickupTime: $dates['pickup_time'],
                returnTime: $dates['return_time'],
                clientComment: $this->nullableString($locked->client_comment),
                helmetsQuantity: (int) $locked->helmets_quantity,
                deliveryRequired: (bool) $locked->delivery_required && $deliveryAddress !== null,
                deliveryAddress: $deliveryAddress,
                manualTotal: $keepPrice ? (int) $previousPrice->final_total : null,
                manualPriceReason: $keepPrice ? 'Same price as the closed request #'.$this->shortPublicId((string) $locked->public_id) : null,
            ), $actor, $requestId);

            $offer->forceFill([
                'contact_name' => $locked->contact_name,
                'contact_phone' => $locked->contact_phone,
                'contact_telegram' => $locked->contact_telegram,
                'contact_snapshot' => $locked->getAttribute('contact_snapshot'),
            ])->save();

            $currentPrice = $offer->priceSnapshots()->first();
            AuditLog::query()->create([
                'actor_type' => ActorType::Admin, 'actor_admin_id' => $actor->adminId,
                'subject_type' => Booking::class, 'subject_id' => (string) $locked->public_id,
                'action' => 'booking.reoffered',
                'old_values' => [
                    'vehicle_id' => (int) $locked->vehicle_id, 'vehicle_name' => (string) $locked->vehicle?->name,
                    'final_total' => $previousPrice === null ? null : (int) $previousPrice->final_total,
                ],
                'new_values' => [
                    'booking_public_id' => (string) $offer->public_id,
                    'vehicle_id' => (int) $newVehicle->id, 'vehicle_name' => (string) $newVehicle->name,
                    'price_mode' => $keepPrice ? 'keep' : 'new',
                    'final_total' => $currentPrice === null ? null : (int) $currentPrice->final_total,
                ],
                'request_id' => $requestId,
            ]);

            return $offer->fresh(['priceSnapshots', 'occupancy', 'vehicle']) ?? $offer;
        }, 3);
    }

    private function shortPublicId(string $publicId): string
    {
        return strtoupper(substr(str_replace('-', '', $publicId), -12));
    }

    /**
     * Sets when a completed rental actually came back. The completion button is
     * often pressed later than the bike returned (say after midnight), and that
     * moment is what frees the bike, so the admin can move it to the real return.
     */
    public function correctReturnTime(
        Booking $booking,
        CarbonImmutable $returnedAt,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin, 'complete_rentals');

        return DB::transaction(function () use ($booking, $returnedAt, $actor, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            $this->assertActor($actor, ActorType::Admin, 'complete_rentals');
            if ($locked->bookingStatus() !== BookingStatus::Completed || $locked->completed_at === null) {
                throw new BookingException('booking_not_completed', 'Only a completed rental has a return time to correct.', 422);
            }
            $timezone = (string) config('business.timezone');
            $startsAt = CarbonImmutable::instance($this->availability->bookingInterval($locked, false)->startsAt);
            if ($returnedAt->lte($startsAt)) {
                throw new BookingException('return_before_pickup', 'The return must be after the pickup ('.$startsAt->setTimezone($timezone)->format('Y-m-d H:i').').', 422);
            }
            if ($returnedAt->gt(CarbonImmutable::now()->addMinutes(5))) {
                throw new BookingException('return_in_future', 'The return time cannot be in the future.', 422);
            }
            $old = CarbonImmutable::instance($locked->completed_at);
            if ($old->equalTo($returnedAt)) {
                return $locked;
            }
            $locked->forceFill(['completed_at' => $returnedAt])->save();
            AuditLog::query()->create([
                'actor_type' => $actor->type,
                'actor_admin_id' => $actor->adminId,
                'actor_customer_id' => $actor->customerId,
                'actor_service_client_id' => $actor->serviceClientId,
                'subject_type' => Booking::class,
                'subject_id' => (string) $locked->public_id,
                'action' => 'booking.return_time_corrected',
                'old_values' => ['completed_at' => $old->toIso8601String()],
                'new_values' => ['completed_at' => $returnedAt->toIso8601String()],
                'request_id' => $requestId,
            ]);

            return $locked->refresh();
        }, 3);
    }

    public function updateAdminNote(
        Booking $booking,
        ?string $note,
        BookingActor $actor,
        ?string $requestId = null,
    ): Booking {
        $this->assertActor($actor, ActorType::Admin);
        $note = $this->optionalReason($note);

        if ($note !== null && mb_strlen($note) > 5000) {
            throw new BookingException('booking_admin_note_too_long', 'The internal note cannot exceed 5000 characters.', 422);
        }

        return DB::transaction(function () use ($booking, $note, $actor, $requestId): Booking {
            $locked = $this->lockBooking($booking);
            $this->assertActor($actor, ActorType::Admin);
            $oldNote = $this->nullableString($locked->getRawOriginal('admin_note'));

            if ($oldNote === $note) {
                return $locked;
            }

            $locked->forceFill(['admin_note' => $note])->save();
            $this->events->recordAdminNoteChanged($locked, $actor, $oldNote, $note, $requestId);

            return $locked->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $context
     */
    private function transition(
        Booking $booking,
        BookingStatus $to,
        BookingActor $actor,
        array $attributes = [],
        ?string $reason = null,
        array $context = [],
        ?string $requestId = null,
    ): Booking {
        try {
            return DB::transaction(function () use ($booking, $to, $actor, $attributes, $reason, $context, $requestId): Booking {
                return $this->transitionLocked($this->lockBooking($booking), $to, $actor, $attributes, $reason, $context, $requestId);
            }, 3);
        } catch (QueryException $exception) {
            $this->availability->rethrowAsBookingConflict(
                $exception,
                (int) $booking->vehicle_id,
                $this->dateValue($booking, 'starts_on'),
                $this->dateValue($booking, 'ends_on'),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $context
     */
    private function transitionLocked(
        Booking $booking,
        BookingStatus $to,
        BookingActor $actor,
        array $attributes = [],
        ?string $reason = null,
        array $context = [],
        ?string $requestId = null,
    ): Booking {
        $from = $booking->bookingStatus();
        if ($actor->type === ActorType::Admin) {
            // Recheck current authority after locking; operators may only finish an active rental.
            $completion = $from === BookingStatus::Active && $to === BookingStatus::Completed;
            $this->assertActor($actor, ActorType::Admin, $completion ? 'complete_rentals' : 'manage');
        }
        $this->stateMachine->assertCanTransition($from, $to);

        if ($to === BookingStatus::Approved) {
            if ($booking->pendingExpiresAt() !== null) {
                $this->pendingPolicy->assertOpen($booking->pendingExpiresAt());
            }
            $vehicle = $this->availability->lockVehicle((int) $booking->vehicle_id);
            $this->availability->assertAvailable($vehicle, $this->dateValue($booking, 'starts_on'), $this->dateValue($booking, 'ends_on'), $booking->id, $booking->pickup_time, $booking->return_time);
            $attributes['reminder_version'] = (int) $booking->reminder_version + 1;
        }

        $this->saveStatus($booking, $to, $attributes);
        $this->availability->syncBookingOccupancy($booking);
        $this->events->recordStatus($booking, $from, $to, $actor, $reason, $context, $requestId);
        if ($to === BookingStatus::Approved) {
            $this->closeCompetingRequests($booking, $requestId);
        }

        return $booking->fresh(['occupancy']) ?? $booking;
    }

    /** @param array<string, mixed> $attributes */
    private function saveStatus(Booking $booking, BookingStatus $status, array $attributes): void
    {
        $this->statusGuard->run(function () use ($booking, $status, $attributes): void {
            $booking->forceFill(['status' => $status, ...$attributes])->save();
        });
    }

    private function lockBooking(Booking $booking): Booking
    {
        // Every booking mutation uses the same vehicle -> booking lock order.
        $this->availability->lockVehicle((int) $booking->vehicle_id);
        $locked = Booking::query()->lockForUpdate()->find($booking->id);

        if (! $locked instanceof Booking) {
            throw new BookingException('booking_not_found', 'Booking was not found.', 404);
        }
        if ($locked->vehicle_id !== $booking->vehicle_id) {
            throw new BookingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', 409);
        }

        return $locked;
    }

    private function assertActor(BookingActor $actor, ActorType $required, string $capability = 'manage'): void
    {
        if ($actor->type !== $required) {
            throw new BookingException('booking_actor_forbidden', 'Actor cannot perform this booking action.', 403, [
                'required_actor' => $required->value,
                'actual_actor' => $actor->type->value,
            ]);
        }
        if ($required === ActorType::Admin) {
            app(AdminCapabilityAuthorizer::class)->assert($actor->adminId, $capability);
        }
    }

    /** @param list<ActorType> $allowed */
    private function assertActorIn(BookingActor $actor, array $allowed): void
    {
        if (! in_array($actor->type, $allowed, true)) {
            throw new BookingException('booking_actor_forbidden', 'Actor cannot perform this booking action.', 403);
        }
        if ($actor->type === ActorType::Admin) {
            $this->assertActor($actor, ActorType::Admin);
        }
    }

    private function assertOverride(BookingActor $actor, bool $override, ?string $reason): void
    {
        if (! $override) {
            return;
        }
        $this->assertActor($actor, ActorType::Admin);
        if (trim((string) $reason) === '' || mb_strlen((string) $reason) > 1000) {
            throw new BookingException('rental_policy_override_reason_required', 'A reason of up to 1000 characters is required for a rental-policy exception.', 422);
        }
    }

    private function assertAdmission(Vehicle $vehicle, RentalPeriod $period, BookingActor $actor, bool $override, ?string $pickupTime, ?string $returnTime): void
    {
        if ($actor->type === ActorType::Admin) {
            // Admin admission is separate from customer tomorrow/minimum rules.
            $this->assertActor($actor, ActorType::Admin, 'quote_for_admin');

            return;
        }
        if (! $override) {
            app(CustomerRentalPolicy::class)->assertAllowed($vehicle, $period, $pickupTime, $returnTime);
        }
    }

    private function assertHistoricalEntry(CreateBookingData $data, BookingActor $actor, ?string $pickupTime, ?string $returnTime): void
    {
        if ($actor->type !== ActorType::Admin) {
            return;
        }
        $now = CarbonImmutable::now($this->businessTimezone());
        $start = CarbonImmutable::parse($data->startsOn.' '.($pickupTime ?? '00:00:00'), $this->businessTimezone());
        if ($data->entryMode !== 'historical') {
            if ($pickupTime === null ? $data->startsOn < $now->toDateString() : $start->lt($now)) {
                throw new BookingException('historical_entry_required', 'Choose historical entry for an already-started rental.', 422);
            }

            return;
        }
        if (! $data->historicalConfirmed) {
            throw new BookingException('historical_confirmation_required', 'Confirm that the rental has actually started or finished.', 422);
        }
        if (trim((string) $data->historicalReason) === '' || mb_strlen((string) $data->historicalReason) > 1000) {
            throw new BookingException('historical_reason_required', 'A historical-entry reason is required.', 422);
        }
        if ($start->gt($now)) {
            throw new BookingException('historical_start_in_future', 'An historical rental must already have started.', 422);
        }
        if ($data->initialStatus === BookingStatus::Completed) {
            if ($data->endsOn === $now->toDateString() && $returnTime === null) {
                throw new BookingException('historical_end_time_required', 'Enter the actual return time for a rental completed today.', 422);
            }
            $end = CarbonImmutable::parse($data->endsOn.' '.($returnTime ?? '23:59:59'), $this->businessTimezone());
            if ($end->gt($now)) {
                throw new BookingException('historical_end_in_future', 'A completed historical rental must already have ended.', 422);
            }
        }
    }

    private function recordOverride(Booking $booking, BookingActor $actor, bool $override, ?string $reason, ?string $requestId): void
    {
        if ($override) {
            AuditLog::query()->create([
                'actor_type' => ActorType::Admin, 'actor_admin_id' => $actor->adminId,
                'subject_type' => Booking::class, 'subject_id' => (string) $booking->public_id,
                'action' => 'booking.rental_policy_overridden', 'new_values' => [
                    ...$this->bookingDateValues($booking), 'reason' => trim((string) $reason),
                    'minimum_days' => app(CustomerRentalPolicy::class)->minimumDays($booking->vehicle->category_id),
                    'earliest_start_date' => CustomerRentalPolicy::earliest()->toDateString(),
                ], 'request_id' => $requestId,
            ]);
        }
    }

    private function assertCustomerOwnership(BookingActor $actor, int $customerId): void
    {
        if ($actor->type === ActorType::Customer && $actor->customerId !== $customerId) {
            throw new BookingException('booking_customer_mismatch', 'The booking belongs to another customer.', 403);
        }
    }

    private function assertRentalStarted(Booking $booking, ?DateTimeInterface $at): void
    {
        $now = CarbonImmutable::instance($at ?? now())->setTimezone($this->businessTimezone());

        if ($now->isBefore($this->bookingStartsAt($booking))) {
            throw new BookingException('no_show_too_early', 'No-show can only be recorded after rental start.', 409);
        }
    }

    private function bookingStartsAt(Booking $booking): CarbonImmutable
    {
        $time = (string) ($booking->getRawOriginal('pickup_time') ?: '00:00:00');

        if (strlen($time) === 5) {
            $time .= ':00';
        }
        $startsAt = CarbonImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $this->dateValue($booking, 'starts_on').' '.$time,
            $this->businessTimezone(),
        );

        if (! $startsAt instanceof CarbonImmutable) {
            throw new BookingException('invalid_booking_start', 'Booking start date or time is invalid.', 500);
        }

        return $startsAt;
    }

    private function period(string $startsOn, string $endsOn): RentalPeriod
    {
        try {
            return RentalPeriod::fromStrings($startsOn, $endsOn, $this->businessTimezone());
        } catch (InvalidArgumentException $exception) {
            throw new BookingException('invalid_rental_period', $exception->getMessage(), 422, previous: $exception);
        }
    }

    private function normalizeTime(?string $time): ?string
    {
        if ($time === null || trim($time) === '') {
            return null;
        }

        $time = trim($time);

        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time) === 1) {
            return strlen($time) === 5 ? "{$time}:00" : $time;
        }

        throw new BookingException('invalid_booking_time', 'Booking time must use HH:MM or HH:MM:SS format.', 422);
    }

    private function assertRentalTimeRange(
        string $startsOn,
        string $endsOn,
        ?string $pickupTime,
        ?string $returnTime,
    ): void {
        if ($pickupTime === null || $returnTime === null) {
            return;
        }

        $startsAt = CarbonImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            "{$startsOn} {$pickupTime}",
            $this->businessTimezone(),
        );
        $endsAt = CarbonImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            "{$endsOn} {$returnTime}",
            $this->businessTimezone(),
        );

        if (! $startsAt instanceof CarbonImmutable
            || ! $endsAt instanceof CarbonImmutable
            || $endsAt->lt($startsAt->addHour())) {
            throw new BookingException(
                'invalid_booking_time_range',
                'Rental return must be at least one hour after pickup.',
                422,
            );
        }
    }

    private function requiredReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw new BookingException('booking_reason_required', 'A reason is required for this booking action.', 422);
        }

        return $reason;
    }

    private function optionalReason(?string $reason): ?string
    {
        $reason = $reason === null ? null : trim($reason);

        return $reason === '' ? null : $reason;
    }

    /** @return array{starts_on: string, ends_on: string, pickup_time: string|null, return_time: string|null} */
    private function bookingDateValues(Booking $booking): array
    {
        return [
            'starts_on' => $this->dateValue($booking, 'starts_on'),
            'ends_on' => $this->dateValue($booking, 'ends_on'),
            'pickup_time' => $this->nullableString($booking->getRawOriginal('pickup_time')),
            'return_time' => $this->nullableString($booking->getRawOriginal('return_time')),
        ];
    }

    private function dateValue(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $raw = (string) $booking->getRawOriginal($attribute);

        return substr($raw, 0, 10);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function scheduleExpiry(Booking $booking): void
    {
        if ($booking->pendingExpiresAt() !== null) {
            ExpireBookingRequest::dispatch((int) $booking->id)->delay($booking->pendingExpiresAt())->afterCommit();
        }
    }

    public function closeCompetingRequests(Booking $confirmed, ?string $requestId): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($confirmed->bookingStatus(), [BookingStatus::Approved, BookingStatus::Active], true)) {
            throw new \LogicException('Competing requests are closed only inside a locked confirmed-rental operation.');
        }
        $competitors = Booking::query()->where('vehicle_id', $confirmed->vehicle_id)
            ->where('id', '!=', $confirmed->id)->where('status', BookingStatus::Pending->value)
            ->where('request_policy_version', '>=', PendingRequestPolicy::VERSION)
            ->whereDate('starts_on', '<=', $this->dateValue($confirmed, 'ends_on'))
            ->whereDate('ends_on', '>=', $this->dateValue($confirmed, 'starts_on'))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($competitors as $competitor) {
            if (! $this->availability->bookingInterval($competitor, false)->overlaps($this->availability->bookingInterval($confirmed, false))) {
                continue;
            }
            $expired = $competitor->pendingExpiresAt()?->lessThanOrEqualTo(now()) ?? false;
            $this->transitionLocked($competitor, $expired ? BookingStatus::Expired : BookingStatus::CancelledUnavailable,
                BookingActor::system(), $expired ? ['expired_at' => now()] : [
                    'cancelled_at' => now(), 'cancellation_reason' => 'vehicle_unavailable',
                ], context: ['confirmed_booking_public_id' => $confirmed->public_id], requestId: $requestId);
        }
    }

    private function businessTimezone(): string
    {
        return (string) config('business.timezone', 'Asia/Bangkok');
    }
}
