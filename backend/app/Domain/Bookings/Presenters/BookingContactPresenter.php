<?php

namespace App\Domain\Bookings\Presenters;

use App\Domain\Customers\Enums\ContactType;
use App\Models\Booking;

class BookingContactPresenter
{
    /** @return list<array{type: string, value: string, verified: bool, source: string}> */
    public function contacts(Booking $booking): array
    {
        $snapshot = $booking->getAttribute('contact_snapshot');
        $hasSnapshot = is_array($snapshot) && ($snapshot['version'] ?? null) === 1 && is_array($snapshot['contacts'] ?? null);
        $contacts = [];
        $overrides = [ContactType::Phone->value => $booking->contact_phone, ContactType::TelegramUsername->value => $booking->contact_telegram];
        foreach ($overrides as $type => $value) {
            if (is_string($value) && trim($value) !== '') {
                $contacts[$type] = ['type' => $type, 'value' => $value, 'verified' => false, 'source' => 'booking'];
            }
        }
        if ($hasSnapshot) {
            foreach ($snapshot['contacts'] as $contact) {
                if (! is_array($contact) || ! is_string($contact['type'] ?? null) || ! is_string($contact['value'] ?? null)
                    || ! in_array($contact['type'], array_column(ContactType::cases(), 'value'), true) || trim($contact['value']) === '') {
                    continue;
                }
                $type = $contact['type'];
                if (! isset($contacts[$type]) && ($overrides[$type] ?? null) === null) {
                    $contacts[$type] = ['type' => $type, 'value' => $contact['value'], 'verified' => ($contact['verified'] ?? false) === true, 'source' => 'booking_snapshot'];
                }
            }
        } else {
            foreach ($booking->customer->contacts as $contact) {
                $type = (string) $contact->getRawOriginal('type');
                if (! isset($contacts[$type]) && ($overrides[$type] ?? null) === null) {
                    $contacts[$type] = ['type' => $type, 'value' => (string) $contact->value, 'verified' => $contact->verified_at !== null, 'source' => 'customer_profile'];
                }
            }
        }

        return array_values($contacts);
    }

    public function value(Booking $booking, ContactType $type): ?string
    {
        foreach ($this->contacts($booking) as $contact) {
            if ($contact['type'] === $type->value) {
                return $contact['value'];
            }
        }

        return null;
    }

    public function name(Booking $booking): string
    {
        $snapshot = $booking->getAttribute('contact_snapshot');

        return (string) ($booking->contact_name ?? (is_array($snapshot) ? ($snapshot['name'] ?? null) : null) ?? $booking->customer->name);
    }

    public function preferred(Booking $booking): ?string
    {
        $snapshot = $booking->getAttribute('contact_snapshot');
        $preferred = is_array($snapshot) ? ($snapshot['preferred_contact_channel'] ?? null) : null;

        return is_string($preferred) && in_array($preferred, array_column($this->contacts($booking), 'type'), true) ? $preferred : null;
    }
}
