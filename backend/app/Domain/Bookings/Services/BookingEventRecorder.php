<?php

namespace App\Domain\Bookings\Services;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarBookingSyncService;
use App\Domain\Notifications\Services\NotificationOutboxService;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\BookingStatusHistory;

class BookingEventRecorder
{
    public function __construct(
        private readonly NotificationOutboxService $outbox,
        private readonly GoogleCalendarBookingSyncService $calendarSync,
    ) {}

    /** @param array<string, mixed> $context */
    public function recordInitialStatus(
        Booking $booking,
        BookingActor $actor,
        array $context = [],
        ?string $requestId = null,
    ): void {
        $this->recordStatus($booking, null, $booking->bookingStatus(), $actor,
            $booking->historical_entry ? ($context['reason'] ?? null) : null, $context, $requestId);
    }

    /** @param array<string, mixed> $context */
    public function recordStatus(
        Booking $booking,
        ?BookingStatus $from,
        BookingStatus $to,
        BookingActor $actor,
        ?string $reason = null,
        array $context = [],
        ?string $requestId = null,
    ): void {
        $history = BookingStatusHistory::query()->create([
            'booking_id' => $booking->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => $actor->type,
            'actor_admin_id' => $actor->adminId,
            'actor_customer_id' => $actor->customerId,
            'actor_service_client_id' => $actor->serviceClientId,
            'reason' => $reason,
            'context' => $context === [] ? null : $context,
            'request_id' => $requestId,
            'created_at' => now(),
        ]);

        AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => 'booking.status_changed',
            'old_values' => $from === null ? null : ['status' => $from->value],
            'new_values' => ['status' => $to->value, ...$context],
            'request_id' => $requestId,
        ]);

        if (! ($from === null && $booking->historical_entry)) {
            $this->enqueueStatusNotifications($booking, $history, $to, $actor, $reason);
        }
        $this->calendarSync->recordStatusChange($booking, $from, $to, $requestId);
    }

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function recordDatesChanged(
        Booking $booking,
        BookingActor $actor,
        array $oldValues,
        array $newValues,
        ?string $requestId = null,
    ): void {
        $snapshot = $booking->priceSnapshots()->first();
        $audit = AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => 'booking.dates_changed',
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'request_id' => $requestId,
        ]);

        $payload = [
            'old_dates' => $oldValues,
            'new_dates' => $newValues,
            'final_total' => $snapshot instanceof BookingPriceSnapshot ? (int) $snapshot->final_total : null,
            'currency' => $snapshot instanceof BookingPriceSnapshot ? (string) $snapshot->currency : null,
        ];
        if ($actor->type === ActorType::Customer) {
            // The customer changed it themselves and saw the result in the bot: tell the team.
            $this->outbox->enqueueAdmins('booking.dates_changed_by_client', "booking:{$booking->public_id}:dates:{$audit->id}:admin",
                ['booking_public_id' => (string) $booking->public_id, ...$payload]);
        } else {
            $this->outbox->enqueueCustomer($booking, 'booking.dates_changed', "booking:{$booking->public_id}:dates:{$audit->id}", $payload);
        }

        if ($booking->bookingStatus() === BookingStatus::Approved) {
            $this->outbox->schedulePickupReminders($booking);
        } else {
            $this->outbox->discardPickupReminders($booking, 'Booking dates changed outside the approved status.');
        }
        $this->outbox->schedulePendingReminders($booking);
        $this->calendarSync->recordDateChanges($booking, $oldValues, $newValues, $requestId);
    }

    /**
     * Internal swap: audit plus calendar refresh. Customer messages are not sent
     * for it yet, so the bot wording can be agreed separately.
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function recordVehicleChanged(
        Booking $booking,
        BookingActor $actor,
        array $oldValues,
        array $newValues,
        ?string $requestId = null,
    ): void {
        AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => 'booking.vehicle_changed',
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'request_id' => $requestId,
            'created_at' => now(),
        ]);
        $this->calendarSync->recordVehicleChange($booking, $requestId);
    }

    /**
     * Bike swap: the first piece got a new end, the next piece continues on another
     * bike. Audit and calendar only; the next piece's own status messages were sent
     * when it was created, and the cut end is not sent as a "dates changed" message.
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     * @param  array<string, string>  $vehicles
     */
    public function recordVehicleSwapped(
        Booking $first,
        Booking $next,
        BookingActor $actor,
        array $oldValues,
        array $newValues,
        array $vehicles,
        ?string $requestId = null,
    ): void {
        AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $first->public_id,
            'action' => 'booking.vehicle_swapped',
            'old_values' => [...$oldValues, 'vehicle_name' => $vehicles['from_vehicle'] ?? null],
            'new_values' => [...$newValues, 'next_booking_public_id' => (string) $next->public_id, 'next_vehicle_name' => $vehicles['to_vehicle'] ?? null],
            'request_id' => $requestId,
        ]);

        if ($first->bookingStatus() === BookingStatus::Approved) {
            $this->outbox->schedulePickupReminders($first);
        }
        $this->calendarSync->recordDateChanges($first, $oldValues, $newValues, $requestId);
    }

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    public function recordOptionsChangedByClient(Booking $booking, BookingActor $actor, array $oldValues, array $newValues, ?string $requestId = null): void
    {
        $audit = AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => 'booking.options_changed',
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'request_id' => $requestId,
        ]);
        $this->outbox->enqueueAdmins('booking.options_changed_by_client', "booking:{$booking->public_id}:options:{$audit->id}:admin", [
            'booking_public_id' => (string) $booking->public_id,
            'old_options' => $oldValues,
        ]);
        $this->calendarSync->recordBookingContactNameChange($booking, $requestId);
    }

    public function recordPriceChanged(Booking $booking, BookingPriceSnapshot $snapshot): void
    {
        $this->outbox->enqueueCustomer(
            $booking,
            'booking.price_changed',
            "booking:{$booking->public_id}:price:{$snapshot->id}",
            [
                'snapshot_version' => (int) $snapshot->version,
                'final_total' => (int) $snapshot->final_total,
                'currency' => (string) $snapshot->currency,
            ],
        );
    }

    public function recordAdminNoteChanged(
        Booking $booking,
        BookingActor $actor,
        ?string $oldNote,
        ?string $newNote,
        ?string $requestId = null,
    ): void {
        AuditLog::query()->create([
            ...$this->auditActor($actor),
            'subject_type' => Booking::class,
            'subject_id' => (string) $booking->public_id,
            'action' => 'booking.admin_note_changed',
            'old_values' => ['admin_note' => $oldNote],
            'new_values' => ['admin_note' => $newNote],
            'request_id' => $requestId,
        ]);
    }

    /** @return array<string, mixed> */
    private function auditActor(BookingActor $actor): array
    {
        return [
            'actor_type' => $actor->type,
            'actor_admin_id' => $actor->adminId,
            'actor_customer_id' => $actor->customerId,
            'actor_service_client_id' => $actor->serviceClientId,
        ];
    }

    private function enqueueStatusNotifications(
        Booking $booking,
        BookingStatusHistory $history,
        BookingStatus $status,
        BookingActor $actor,
        ?string $reason,
    ): void {
        $customerEvents = [
            BookingStatus::Pending,
            BookingStatus::Approved,
            BookingStatus::Cancelled,
            BookingStatus::CancelledUnavailable,
            BookingStatus::Expired,
        ];

        if (in_array($status, $customerEvents, true)) {
            $this->outbox->enqueueCustomer($booking, "booking.{$status->value}", "booking:{$booking->public_id}:status:{$history->id}:customer", [
                'status' => $status->value,
                'reason' => $reason,
            ]);
        }

        $adminEvents = [
            BookingStatus::Pending,
            BookingStatus::CancelledByClient,
            BookingStatus::Expired,
        ];

        if (in_array($status, $adminEvents, true)) {
            $this->outbox->enqueueAdmins(
                "booking.{$status->value}",
                "booking:{$booking->public_id}:status:{$history->id}:admin",
                [
                    'booking_public_id' => $booking->public_id,
                    'status' => $status->value,
                    'reason' => $reason,
                ],
                excludedAdminId: $actor->type === ActorType::Admin ? $actor->adminId : null,
            );
        }
        // A group link sends one message for all its bikes (BookingOfferLinkService).
        if ($status === BookingStatus::Approved && $actor->type === ActorType::Customer && $booking->booking_group_id === null) {
            // The customer confirmed a booking link the team sent; tell the team.
            $this->outbox->enqueueAdmins(
                'booking.confirmed_by_client',
                "booking:{$booking->public_id}:status:{$history->id}:admin",
                ['booking_public_id' => $booking->public_id, 'status' => $status->value, 'reason' => null],
            );
        }

        if ($status === BookingStatus::Approved) {
            $this->outbox->schedulePickupReminders($booking);
        } elseif ($status !== BookingStatus::Pending) {
            $this->outbox->discardPickupReminders($booking, "Booking status changed to {$status->value}.");
        }
        if ($status === BookingStatus::Pending) {
            $this->outbox->schedulePendingReminders($booking);
        } else {
            $this->outbox->discardPendingReminders($booking, "Booking status changed to {$status->value}.");
        }
    }
}
