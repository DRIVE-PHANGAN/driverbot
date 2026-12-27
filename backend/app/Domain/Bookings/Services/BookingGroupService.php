<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Several bikes for one customer on the same dates. Every bike stays an ordinary
 * booking, so availability, the no-overlap guard, pricing and calendar sync are
 * unchanged; the group adds one offer link and one all-or-nothing confirmation.
 */
class BookingGroupService
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly BookingAvailabilityService $availability,
    ) {}

    /** Adds another free bike to a pending request: same customer, dates and details. */
    public function addVehicle(Booking $anchor, int $vehicleId, BookingActor $actor, ?string $requestId = null): Booking
    {
        $this->assertAdmin($actor);

        return DB::transaction(function () use ($anchor, $vehicleId, $actor, $requestId): Booking {
            // Vehicles first, in id order, then bookings: the order every booking mutation uses.
            foreach (array_unique([min((int) $anchor->vehicle_id, $vehicleId), max((int) $anchor->vehicle_id, $vehicleId)]) as $id) {
                $this->availability->lockVehicle($id);
            }
            $locked = Booking::query()->lockForUpdate()->find($anchor->id);
            if (! $locked instanceof Booking) {
                throw new BookingException('booking_not_found', 'Booking was not found.', 404);
            }
            if ((int) $locked->vehicle_id !== (int) $anchor->vehicle_id) {
                throw new BookingException('booking_changed', 'The booking vehicle changed. Refresh before retrying.', 409);
            }
            $expiresAt = $locked->pendingExpiresAt();
            if ($locked->bookingStatus() !== BookingStatus::Pending || $expiresAt === null || ! $expiresAt->isFuture()) {
                throw new BookingException('booking_group_closed', 'A bike can be added only to an open pending request.', 409);
            }
            $group = $locked->booking_group_id === null ? null : BookingGroup::query()->lockForUpdate()->find($locked->booking_group_id);
            $members = $group?->members() ?? new Collection([$locked]);
            if ($members->contains(fn (Booking $member): bool => (int) $member->vehicle_id === $vehicleId)) {
                throw new BookingException('booking_group_vehicle_duplicate', 'This bike is already in the booking.', 422);
            }

            $added = $this->bookings->create(new CreateBookingData(
                customerId: (int) $locked->customer_id,
                vehicleId: $vehicleId,
                startsOn: $this->date($locked, 'starts_on'),
                endsOn: $this->date($locked, 'ends_on'),
                source: $locked->source,
                pickupTime: $this->time($locked, 'pickup_time'),
                returnTime: $this->time($locked, 'return_time'),
                clientComment: $locked->client_comment,
                helmetsQuantity: (int) $locked->helmets_quantity,
                deliveryRequired: (bool) $locked->delivery_required,
                deliveryAddress: $locked->delivery_address,
            ), $actor, $requestId);

            if (! $group instanceof BookingGroup) {
                $group = BookingGroup::query()->create([
                    'customer_id' => $locked->customer_id, 'created_by_admin_id' => $actor->adminId,
                ]);
                $locked->forceFill(['booking_group_id' => $group->id])->save();
            }
            $added->forceFill(['booking_group_id' => $group->id])->save();
            AuditLog::query()->create([
                'actor_type' => ActorType::Admin, 'actor_admin_id' => $actor->adminId,
                'subject_type' => Booking::class, 'subject_id' => (string) $locked->public_id,
                'action' => 'booking.group_vehicle_added', 'new_values' => [
                    'group_public_id' => $group->public_id, 'booking_public_id' => $added->public_id,
                    'vehicle_id' => $vehicleId,
                ], 'request_id' => $requestId,
            ]);

            return $added->refresh();
        }, 3);
    }

    /** The team confirms every bike of the group at once: all of them or none. */
    public function approve(Booking $booking, BookingActor $actor, ?string $requestId = null): Booking
    {
        $this->assertAdmin($actor);

        try {
            return DB::transaction(function () use ($booking, $actor, $requestId): Booking {
                $members = $this->lockMembers($booking);
                foreach ($members as $member) {
                    if ($member->bookingStatus() !== BookingStatus::Pending) {
                        throw new BookingException('booking_group_not_pending', 'Every bike in the booking must still be a pending request.', 409);
                    }
                }
                foreach ($members as $member) {
                    $this->bookings->approve($member, $actor, $requestId, closeOnConflict: false);
                }

                return $booking->refresh();
            }, 3);
        } catch (BookingException $exception) {
            if ($exception->errorCode !== 'vehicle_unavailable') {
                throw $exception;
            }
            // All bikes or none: one bike is taken, so the whole request is closed.
            $groupId = Booking::query()->whereKey($booking->id)->value('booking_group_id');
            $members = Booking::query()->where('booking_group_id', $groupId)->orderBy('id')->get();
            $this->bookings->closeUnavailableRequests($members, $requestId);

            throw BookingService::closedUnavailable($exception);
        }
    }

    /**
     * Locks the vehicles of every current member in id order, then the bookings.
     * Fails if a member changed vehicle or the group changed meanwhile.
     *
     * @return Collection<int, Booking>
     */
    public function lockMembers(Booking $booking): Collection
    {
        $groupId = $booking->booking_group_id ?? Booking::query()->whereKey($booking->id)->value('booking_group_id');
        if ($groupId === null) {
            throw new BookingException('booking_group_missing', 'This booking has only one bike.', 409);
        }
        $group = BookingGroup::query()->lockForUpdate()->find($groupId);
        if (! $group instanceof BookingGroup) {
            throw new BookingException('booking_group_missing', 'This booking has only one bike.', 409);
        }
        $expected = $group->members();
        $vehicleIds = $expected->pluck('vehicle_id')->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values();
        foreach ($vehicleIds as $vehicleId) {
            $this->availability->lockVehicle($vehicleId);
        }
        $locked = Booking::query()->whereIn('id', $expected->pluck('id'))->orderBy('id')->lockForUpdate()->get();
        $current = $group->members();
        if ($current->pluck('id')->all() !== $expected->pluck('id')->all()
            || $locked->contains(fn (Booking $member): bool => (int) $member->vehicle_id !== (int) $expected->firstWhere('id', $member->id)?->vehicle_id)) {
            throw new BookingException('booking_changed', 'The booking changed. Refresh before retrying.', 409);
        }

        return $current;
    }

    private function assertAdmin(BookingActor $actor): void
    {
        if ($actor->type !== ActorType::Admin) {
            throw new BookingException('booking_actor_forbidden', 'Actor cannot perform this booking action.', 403);
        }
        app(AdminCapabilityAuthorizer::class)->assert($actor->adminId, 'manage');
    }

    private function date(Booking $booking, string $attribute): string
    {
        return substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }

    private function time(Booking $booking, string $attribute): ?string
    {
        $value = $booking->getRawOriginal($attribute);

        return is_string($value) && $value !== '' ? substr($value, 0, 5) : null;
    }
}
