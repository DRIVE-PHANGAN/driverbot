<?php

namespace App\Domain\Integrations\GoogleCalendar\Services;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarEventType;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarSyncStatus;
use App\Domain\Integrations\GoogleCalendar\Exceptions\GoogleCalendarOutboxException;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GoogleCalendarEvent;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class GoogleCalendarBookingSyncService
{
    private const TOMBSTONE_STATUSES = [
        GoogleCalendarSyncStatus::DeletePending->value,
        GoogleCalendarSyncStatus::Deleted->value,
    ];

    private const MAPPED_BOOKING_STATUSES = [
        BookingStatus::Pending->value,
        BookingStatus::Approved->value,
        BookingStatus::Active->value,
        BookingStatus::Completed->value,
        BookingStatus::NoShow->value,
    ];

    public const CONFIGURATION_ERROR = 'configuration:calendar_id_not_configured';

    public function __construct(
        private readonly GoogleCalendarOutboxService $outbox,
        private readonly GoogleCalendarIntegrationState $state,
    ) {}

    public function recordStatusChange(
        Booking $booking,
        ?BookingStatus $from,
        BookingStatus $to,
        ?string $requestId = null,
    ): void {
        if (! $this->state->enabled() || ! $this->state->includesBooking($booking)) {
            return;
        }
        if (in_array($to->value, self::MAPPED_BOOKING_STATUSES, true)) {
            $this->upsertBoth($booking, $requestId);

            return;
        }

        if (in_array($to, [
            BookingStatus::Cancelled,
            BookingStatus::CancelledByClient,
            BookingStatus::CancelledUnavailable,
            BookingStatus::Expired,
        ], true)) {
            $this->deleteBoth($booking, $requestId);

            return;
        }

        if ($to === BookingStatus::NoShow) {
            $this->upsertMappedEvents($booking, $requestId);
        }
    }

    /**
     * @param  array<string, string|null>  $oldValues
     * @param  array<string, string|null>  $newValues
     */
    public function recordDateChanges(
        Booking $booking,
        array $oldValues,
        array $newValues,
        ?string $requestId = null,
    ): void {
        if (! $this->state->enabled() || ! $this->state->includesBooking($booking)) {
            return;
        }
        if (in_array($booking->bookingStatus()->value, self::MAPPED_BOOKING_STATUSES, true)
            && GoogleCalendarEvent::query()->where('booking_id', $booking->id)->count() < count(GoogleCalendarEventType::cases())) {
            // An old booking's first eligible edit initializes the complete pair,
            // even when only one side of the period changed.
            $this->upsertBoth($booking, $requestId);

            return;
        }
        if ($oldValues['starts_on'] !== $newValues['starts_on']
            || $oldValues['pickup_time'] !== $newValues['pickup_time']) {
            $this->upsertMappedEvent($booking, GoogleCalendarEventType::Pickup, $requestId);
        }

        if ($oldValues['ends_on'] !== $newValues['ends_on']
            || $oldValues['return_time'] !== $newValues['return_time']) {
            $this->upsertMappedEvent($booking, GoogleCalendarEventType::ReturnEvent, $requestId);
        }
    }

    /** The event title names the vehicle, so both mapped events are refreshed. */
    public function recordVehicleChange(Booking $booking, ?string $requestId = null): void
    {
        if (! $this->state->enabled() || ! $this->state->includesBooking($booking)) {
            return;
        }
        if (in_array($booking->bookingStatus()->value, self::MAPPED_BOOKING_STATUSES, true)
            && GoogleCalendarEvent::query()->where('booking_id', $booking->id)->count() < count(GoogleCalendarEventType::cases())) {
            $this->upsertBoth($booking, $requestId);

            return;
        }
        $this->upsertMappedEvents($booking, $requestId);
    }

    public function recordBookingContactNameChange(Booking $booking, ?string $requestId = null): void
    {
        if (! $this->state->enabled() || ! $this->state->includesBooking($booking)) {
            return;
        }
        $this->upsertMappedEvents($booking, $requestId);
    }

    public function recordCustomerNameChange(Customer $customer, ?string $requestId = null): void
    {
        if (! $this->state->enabled()) {
            return;
        }
        $bookings = $customer->bookings()
            ->whereIn('status', self::MAPPED_BOOKING_STATUSES)
            ->whereHas('googleCalendarEvents', fn (Builder $query) => $query->whereNotIn('sync_status', self::TOMBSTONE_STATUSES));
        $this->state->restrictBookings($bookings->getQuery());
        $bookings
            ->orderBy('id')
            ->chunkById(100, function ($bookings) use ($requestId): void {
                foreach ($bookings as $booking) {
                    $this->upsertMappedEvents($booking, $requestId);
                }
            });
    }

    public function recordVehicleNameChange(Vehicle $vehicle, ?string $requestId = null): void
    {
        if (! $this->state->enabled()) {
            return;
        }
        $bookings = $vehicle->bookings()
            ->whereIn('status', self::MAPPED_BOOKING_STATUSES)
            ->whereHas('googleCalendarEvents', fn (Builder $query) => $query->whereNotIn('sync_status', self::TOMBSTONE_STATUSES));
        $this->state->restrictBookings($bookings->getQuery());
        $bookings
            ->orderBy('id')
            ->chunkById(100, function ($bookings) use ($requestId): void {
                foreach ($bookings as $booking) {
                    $this->upsertMappedEvents($booking, $requestId);
                }
            });
    }

    private function upsertBoth(Booking $booking, ?string $requestId): void
    {
        foreach (GoogleCalendarEventType::cases() as $eventType) {
            if (! $this->historicalEventEligible($booking, $eventType)) {
                continue;
            }
            $mapping = $this->mapping($booking, $eventType);
            $calendarId = ($mapping === null ? null : $mapping->calendar_id) ?? $this->calendarId($eventType);
            if ($calendarId === null) {
                $this->defer($booking, $eventType);

                continue;
            }
            $this->upsert($booking, $eventType, (string) $calendarId, $requestId);
        }
    }

    private function upsertMappedEvents(Booking $booking, ?string $requestId): void
    {
        foreach (GoogleCalendarEventType::cases() as $eventType) {
            $this->upsertMappedEvent($booking, $eventType, $requestId);
        }
    }

    private function upsertMappedEvent(
        Booking $booking,
        GoogleCalendarEventType $eventType,
        ?string $requestId,
    ): void {
        if (! $this->historicalEventEligible($booking, $eventType)) {
            return;
        }
        $mapping = $this->mapping($booking, $eventType);

        if (! in_array($booking->bookingStatus()->value, self::MAPPED_BOOKING_STATUSES, true)
            || ($mapping instanceof GoogleCalendarEvent && in_array($mapping->sync_status, self::TOMBSTONE_STATUSES, true))) {
            return;
        }
        $calendarId = ($mapping === null ? null : $mapping->calendar_id) ?? $this->calendarId($eventType);
        if ($calendarId === null) {
            $this->defer($booking, $eventType);

            return;
        }
        $this->upsert($booking, $eventType, $calendarId, $requestId);
    }

    private function upsert(
        Booking $booking,
        GoogleCalendarEventType $eventType,
        string $calendarId,
        ?string $requestId,
    ): void {
        try {
            $this->outbox->upsert($booking, $eventType, $calendarId, $requestId);
        } catch (GoogleCalendarOutboxException $exception) {
            if (in_array($exception->reason, ['booking_status_not_upsertable', 'calendar_event_tombstoned'], true)) {
                return;
            }

            throw $exception;
        }
    }

    /** Historical import never creates delayed pickup/past-return events. */
    private function historicalEventEligible(Booking $booking, GoogleCalendarEventType $type): bool
    {
        if (! $booking->historical_entry) {
            return true;
        }
        if ($type === GoogleCalendarEventType::Pickup) {
            return false;
        }
        // A return mapping created while historical Active still receives its
        // current completion status. A newly imported Completed has no mapping.
        if ($this->mapping($booking, $type) !== null) {
            return true;
        }
        if ($booking->bookingStatus() === BookingStatus::Completed) {
            return false;
        }
        $date = $booking->ends_on->format('Y-m-d');
        $time = $booking->return_time;
        $end = CarbonImmutable::parse($date.' '.($time ?? '23:59:59'), 'Asia/Bangkok');

        return $end->gte(CarbonImmutable::now('Asia/Bangkok'));
    }

    private function deleteBoth(Booking $booking, ?string $requestId): void
    {
        foreach (GoogleCalendarEventType::cases() as $eventType) {
            $mapping = $this->mapping($booking, $eventType);
            $calendarId = ($mapping === null ? null : $mapping->calendar_id) ?? $this->calendarId($eventType);
            if ($calendarId === null) {
                $this->defer($booking, $eventType);

                continue;
            }
            $this->outbox->delete($booking, $eventType, (string) $calendarId, $requestId);
        }
    }

    private function mapping(Booking $booking, GoogleCalendarEventType $eventType): ?GoogleCalendarEvent
    {
        return GoogleCalendarEvent::query()
            ->where('booking_id', $booking->getKey())
            ->where('event_type', $eventType->value)
            ->first();
    }

    private function calendarId(GoogleCalendarEventType $eventType): ?string
    {
        $calendarId = config("google_calendar.calendars.{$eventType->value}");

        if (! is_string($calendarId) || trim($calendarId) === '') {
            return null;
        }

        return trim($calendarId);
    }

    /** Durable never-published intent. Expected configuration failure is not a booking failure. */
    private function defer(Booking $booking, GoogleCalendarEventType $type): void
    {
        DB::transaction(function () use ($booking, $type): void {
            Booking::query()->lockForUpdate()->findOrFail($booking->getKey());
            $mapping = GoogleCalendarEvent::query()->where('booking_id', $booking->getKey())
                ->where('event_type', $type->value)->lockForUpdate()->first();
            if ($mapping instanceof GoogleCalendarEvent) {
                if ($mapping->calendar_id !== null) {
                    throw new \LogicException('A bound calendar mapping cannot become deferred.');
                }
                $mapping->forceFill(['sync_status' => GoogleCalendarSyncStatus::Failed->value,
                    'last_error' => self::CONFIGURATION_ERROR])->save();

                return;
            }
            GoogleCalendarEvent::query()->create(['booking_id' => $booking->getKey(), 'event_type' => $type->value,
                'calendar_id' => null, 'sync_status' => GoogleCalendarSyncStatus::Failed->value,
                'last_error' => self::CONFIGURATION_ERROR, 'last_requested_revision' => 0, 'last_applied_revision' => 0]);
        }, 3);
    }
}
