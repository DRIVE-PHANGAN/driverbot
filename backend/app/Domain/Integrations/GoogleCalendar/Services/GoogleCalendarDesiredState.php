<?php

namespace App\Domain\Integrations\GoogleCalendar\Services;

use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarEventType;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarOperation;
use App\Models\Booking;

/** A desired-state generation includes history, so returning to an earlier status is not an old request replay. */
class GoogleCalendarDesiredState
{
    public function fingerprint(Booking $booking, GoogleCalendarOperation $operation, GoogleCalendarEventType $type, string $calendarId): string
    {
        $booking->loadMissing(['customer', 'vehicle']);

        return hash('sha256', json_encode([
            'operation' => $operation->value, 'calendar' => $calendarId, 'type' => $type->value,
            'status_generation' => $booking->statusHistory()->max('id'),
            'payload' => $operation === GoogleCalendarOperation::Delete ? null
                : app(GoogleCalendarEventPayloadBuilder::class)->build($booking, $type),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
