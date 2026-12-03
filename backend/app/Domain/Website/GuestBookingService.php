<?php

namespace App\Domain\Website;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Customers\Services\PhoneNumberService;
use App\Models\Booking;
use App\Models\Customer;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GuestBookingService
{
    /** @param array<string, mixed> $data */
    public function create(int $vehicleId, string $locale, string $ownerHash, array $data, ?Customer $authenticatedCustomer = null, ?Closure $onCreated = null): Booking
    {
        $payloadHash = self::payloadHash($vehicleId, $data);

        return DB::transaction(function () use ($vehicleId, $locale, $ownerHash, $data, $payloadHash, $authenticatedCustomer, $onCreated): Booking {
            $existing = DB::table('website_booking_requests')->where('owner_hash', $ownerHash)
                ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($existing !== null && hash_equals($existing->payload_hash, $payloadHash) && $existing->booking_id !== null) {
                return Booking::query()->whereKey($existing->booking_id)->firstOrFail();
            }
            // A durable uniqueness boundary survives retries and session-lock backend changes.
            DB::table('website_booking_requests')->insertOrIgnore([
                'owner_hash' => $ownerHash, 'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash, 'contact_channel' => $data['preferred_contact_channel'] ?? $data['contact_channel'] ?? 'phone',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $submission = DB::table('website_booking_requests')->where('owner_hash', $ownerHash)
                ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($submission === null || ! hash_equals($submission->payload_hash, $payloadHash)) {
                throw ValidationException::withMessages(['idempotency_key' => __('website.idempotency_conflict', [], $locale)]);
            }
            if ($submission->booking_id !== null) {
                return Booking::query()->whereKey($submission->booking_id)->firstOrFail();
            }
            app(PublicCatalog::class)->find($vehicleId);
            $contacts = $this->contacts($data, $locale);
            // A user-provided contact is not identity. Do not merge with existing customers.
            $customer = $authenticatedCustomer ?? Customer::query()->create(['name' => $data['name'], 'locale' => $locale]);
            if ($authenticatedCustomer === null) {
                foreach ($contacts as $contact) {
                    $customer->contacts()->create([
                        'type' => $contact['type'], 'value' => $contact['value'],
                        'normalized_value' => $contact['type'] === 'telegram_username' ? mb_strtolower(ltrim($contact['value'], '@')) : mb_strtolower($contact['value']),
                        'is_primary' => $contact['type'] === $data['preferred_contact_channel'], 'verified_at' => null,
                    ]);
                }
            }
            $booking = app(BookingService::class)->create(new CreateBookingData(
                customerId: $customer->id, vehicleId: $vehicleId,
                startsOn: $data['starts_on'], endsOn: $data['ends_on'], source: BookingSource::Website,
                pickupTime: '12:00', returnTime: '12:00', clientComment: $data['client_comment'] ?? null,
                termsAcceptedAt: now(), termsVersion: config('website.terms_version'),
            ), BookingActor::customer($customer->id));
            $booking->forceFill(['contact_snapshot' => [
                'version' => 1, 'name' => $data['name'], 'phone_country' => strtoupper((string) $data['phone_country']),
                'preferred_contact_channel' => $data['preferred_contact_channel'], 'contacts' => $contacts,
            ]])->save();
            DB::table('website_booking_requests')->where('id', $submission->id)->update(['booking_id' => $booking->id, 'updated_at' => now()]);
            if ($onCreated !== null) {
                $onCreated($booking);
            }

            return $booking;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public static function payloadHash(int $vehicleId, array $data): string
    {
        $payload = collect($data)->except(['company', 'idempotency_key'])->sortKeys()->all();

        return hash('sha256', json_encode(['vehicle' => $vehicleId, 'payload' => $payload], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $data
     * @return list<array{type: string, value: string, verified: bool}>
     */
    private function contacts(array $data, string $locale): array
    {
        $result = [];
        foreach (['phone', 'email', 'telegram_username', 'whatsapp'] as $type) {
            $value = trim((string) ($data[$type] ?? ''));
            if ($value === '' && $type !== 'phone') {
                continue;
            }
            if (in_array($type, ['phone', 'whatsapp'], true)) {
                $value = app(PhoneNumberService::class)->normalize($value, (string) ($data['phone_country'] ?? ''));
                if ($value === null) {
                    throw ValidationException::withMessages([$type => __('website.phone_invalid', [], $locale)]);
                }
            } elseif ($type === 'telegram_username') {
                $value = '@'.ltrim($value, '@');
            }
            $result[] = ['type' => $type, 'value' => $value, 'verified' => false];
        }
        if (! in_array($data['preferred_contact_channel'] ?? null, array_column($result, 'type'), true)) {
            throw ValidationException::withMessages(['preferred_contact_channel' => __('website.contact_preferred_missing', [], $locale)]);
        }

        return $result;
    }
}
