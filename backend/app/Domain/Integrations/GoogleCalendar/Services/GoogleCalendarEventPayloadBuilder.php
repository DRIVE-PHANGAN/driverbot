<?php

namespace App\Domain\Integrations\GoogleCalendar\Services;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Presenters\BookingContactPresenter;
use App\Domain\Customers\Enums\ContactType;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarEventType;
use App\Models\Booking;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

class GoogleCalendarEventPayloadBuilder
{
    public const TIMEZONE = 'Asia/Bangkok';

    /** @return array{summary: string, description: string, start: array<string, string>, end: array<string, string>} */
    public function build(Booking $booking, GoogleCalendarEventType $eventType): array
    {
        $booking->loadMissing(['customer', 'vehicle']);
        $dateAttribute = $eventType === GoogleCalendarEventType::Pickup ? 'starts_on' : 'ends_on';
        $timeAttribute = $eventType === GoogleCalendarEventType::Pickup ? 'pickup_time' : 'return_time';
        $date = $this->dateValue($booking, $dateAttribute);
        $time = $this->nullableTime($booking->getRawOriginal($timeAttribute));
        $statusText = $this->statusText($booking->bookingStatus());
        $customerName = trim((string) app(BookingContactPresenter::class)->name($booking));
        if ($customerName === '') {
            $snapshot = $booking->getAttribute('contact_snapshot');
            $customerName = trim((string) (is_array($snapshot) ? ($snapshot['name'] ?? '') : ''));
            if ($customerName === '') {
                $customerName = trim((string) $booking->customer->name);
            }
        }

        $prefix = $eventType === GoogleCalendarEventType::Pickup ? '🏍' : '↩️';
        $links = $this->contactLinks($booking);
        // Owner's format: vehicle first, then customer, then a chat link, then pickup/return and status.
        $summaryParts = [trim((string) $booking->vehicle->name), $customerName];
        $firstLink = reset($links);
        if (is_string($firstLink)) {
            $summaryParts[] = $firstLink;
        }
        $summaryParts[] = $prefix.' '.$statusText;

        $descriptionLines = [
            'Status: '.$statusText,
            ($eventType === GoogleCalendarEventType::Pickup ? 'Pickup' : 'Return').' · #'.$booking->public_id,
        ];
        foreach ($links as $label => $link) {
            $descriptionLines[] = $label.': '.$link;
        }

        $payload = [
            'summary' => implode(' | ', array_filter($summaryParts, fn (string $part): bool => $part !== '')),
            'description' => implode("\n", $descriptionLines),
        ];

        if ($time === null) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE);
            if (! $start instanceof CarbonImmutable) {
                throw new InvalidArgumentException('Booking event date is invalid.');
            }
            $end = $start->addDay();

            return [
                ...$payload,
                'start' => ['date' => $start->toDateString()],
                'end' => ['date' => $end->toDateString()],
            ];
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', "{$date} {$time}", self::TIMEZONE);
        if (! $start instanceof CarbonImmutable) {
            throw new InvalidArgumentException('Booking event date or time is invalid.');
        }
        $duration = max(1, (int) config('google_calendar.event_duration_minutes', 60));
        $end = $start->addMinutes($duration);

        return [
            ...$payload,
            'start' => ['dateTime' => $start->toIso8601String(), 'timeZone' => self::TIMEZONE],
            'end' => ['dateTime' => $end->toIso8601String(), 'timeZone' => self::TIMEZONE],
        ];
    }

    /**
     * Chat links for the booking contact: Telegram first, then WhatsApp.
     *
     * @return array<string, string>
     */
    private function contactLinks(Booking $booking): array
    {
        $contacts = app(BookingContactPresenter::class);
        $links = [];

        $telegram = ltrim(trim((string) $contacts->value($booking, ContactType::TelegramUsername)), '@');
        if (preg_match('/^[A-Za-z0-9_]{3,64}$/', $telegram) === 1) {
            $links['Telegram'] = 'https://t.me/'.$telegram;
        }

        $phone = $contacts->value($booking, ContactType::WhatsApp) ?? $contacts->value($booking, ContactType::Phone);
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (strlen($digits) >= 8 && strlen($digits) <= 15) {
            $links['WhatsApp'] = 'https://wa.me/'.$digits;
        }

        return $links;
    }

    private function statusText(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Pending => 'PENDING APPROVAL / AWAITING CONFIRMATION',
            BookingStatus::Approved => 'APPROVED',
            BookingStatus::Active => 'ACTIVE',
            BookingStatus::Completed => 'COMPLETED',
            BookingStatus::NoShow => 'NO SHOW',
            default => throw new InvalidArgumentException('This booking status has no visible calendar event.'),
        };
    }

    private function dateValue(Booking $booking, string $attribute): string
    {
        $value = $booking->getAttribute($attribute);

        return $value instanceof DateTimeInterface
            ? $value->format('Y-m-d')
            : substr((string) $booking->getRawOriginal($attribute), 0, 10);
    }

    private function nullableTime(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $time = trim($value);

        return strlen($time) === 5 ? $time.':00' : $time;
    }
}
