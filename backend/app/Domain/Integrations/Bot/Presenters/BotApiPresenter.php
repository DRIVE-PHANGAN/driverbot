<?php

namespace App\Domain\Integrations\Bot\Presenters;

use App\Domain\Bookings\Services\BookingSwapChain;
use App\Domain\Bookings\Services\CustomerCancellationPolicy;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Customers\Enums\ContactType;
use App\Domain\Customers\Enums\IdentityProvider;
use App\Domain\Integrations\Bot\Services\BotTextContent;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Vehicles\Services\VehiclePhotoService;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerDocument;
use App\Models\CustomerIdentity;
use App\Models\Vehicle;
use App\Models\VehiclePhoto;
use DateTimeInterface;

/** @phpstan-import-type Cancellation from CustomerCancellationPolicy */
class BotApiPresenter
{
    public function __construct(private readonly VehiclePhotoService $photos) {}

    /** @return array<string, mixed> */
    public function category(Category $category): array
    {
        return [
            'id' => (int) $category->id,
            'code' => (string) $category->code,
            'name' => (string) $category->name,
            'vehicle_type' => $category->getRawOriginal('vehicle_type'),
            'description' => $category->description,
            'vehicles_count' => (int) ($category->getAttribute('vehicles_count') ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    public function vehicle(Vehicle $vehicle): array
    {
        $primary = $vehicle->photos->firstWhere('is_primary', true) ?? $vehicle->photos->first();

        return [
            'id' => (int) $vehicle->id,
            'type' => (string) $vehicle->getRawOriginal('type'),
            'name' => (string) $vehicle->name,
            'year' => is_numeric($vehicle->year) ? (int) $vehicle->year : null,
            'description' => $vehicle->description,
            'descriptions' => [
                'en' => $vehicle->description,
                'ru' => $vehicle->description_ru,
                'ua' => $vehicle->description_ua,
            ],
            'characteristics' => $vehicle->characteristics_text,
            'minimum_rental_days' => app(CustomerRentalPolicy::class)->minimumDays($vehicle->category_id),
            'emoji' => $vehicle->emoji,
            'category' => $vehicle->category instanceof Category ? $this->category($vehicle->category) : null,
            'primary_photo' => $primary instanceof VehiclePhoto ? $this->photo($primary) : null,
            'photos' => $vehicle->photos->map(fn (VehiclePhoto $photo): array => $this->photo($photo))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function customer(Customer $customer): array
    {
        $private = $customer->privateData();
        $identity = $customer->identities->first(fn (CustomerIdentity $identity): bool => $identity->getRawOriginal('provider') === IdentityProvider::Telegram->value);
        $nameCompleted = (bool) ($private['name_completed'] ?? (trim((string) $customer->name) !== ''));
        $languageCompleted = (bool) ($private['language_completed'] ?? false);
        $passportNumber = isset($private['passport_number']) ? (string) $private['passport_number'] : null;
        $hasPassportDocument = $customer->documents->contains(fn (CustomerDocument $document): bool => $document->type === 'passport');

        return [
            'id' => (int) $customer->id,
            'name' => $nameCompleted ? (string) $customer->name : null,
            'locale' => $languageCompleted ? (string) $customer->locale : null,
            'phone' => $this->contact($customer, ContactType::Phone),
            'terms' => [
                'version' => $customer->terms_version,
                'accepted_at' => $this->dateTime($customer->terms_accepted_at),
                'current' => $customer->terms_accepted_at !== null && $customer->terms_version === app(BotTextContent::class)->currentTermsVersion(),
            ],
            'telegram' => [
                'id' => $identity?->external_id,
                'username' => $this->contact($customer, ContactType::TelegramUsername),
            ],
            'passport' => [
                'number' => $passportNumber,
                'has_document' => $hasPassportDocument,
            ],
            'profile_complete' => [
                'name' => $nameCompleted,
                'language' => $languageCompleted,
                'phone' => $this->contact($customer, ContactType::Phone) !== null,
                'passport' => $passportNumber !== null || $hasPassportDocument,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function quote(PriceQuote $quote, bool $available): array
    {
        return [
            ...$quote->toArray(),
            'average_daily_rate' => (int) round($quote->finalTotal / max(1, $quote->totalDays)),
            'available' => $available,
        ];
    }

    /** @return array<string, mixed> */
    public function booking(Booking $booking): array
    {
        $snapshot = $booking->latestPriceSnapshot;
        $extension = $snapshot instanceof BookingPriceSnapshot
            ? $booking->extensions()->where('result_price_snapshot_id', $snapshot->id)->with('baseSnapshot')->first() : null;
        $cancellation = $this->cancellation($booking);

        return $this->mergeSwapChain($booking, [
            'public_id' => (string) $booking->public_id,
            'status' => $booking->bookingStatus()->value,
            'vehicle' => $this->vehicle($booking->vehicle),
            'starts_on' => $this->date($booking->getAttribute('starts_on')),
            'ends_on' => $this->date($booking->getAttribute('ends_on')),
            'pickup_time' => $this->time($booking->getRawOriginal('pickup_time')),
            'return_time' => $this->time($booking->getRawOriginal('return_time')),
            'price' => $snapshot instanceof BookingPriceSnapshot ? [
                'total_days' => (int) $snapshot->total_days,
                'tier_key' => (string) $snapshot->getRawOriginal('tier_key'),
                'calculated_total' => (string) $snapshot->calculated_total,
                'final_total' => (int) $snapshot->final_total,
                'currency' => (string) $snapshot->currency,
                // Customer-facing arithmetic only; administrator identity/reason stay private.
                'extension' => $extension === null ? null : [
                    'previous_total' => (int) $extension->baseSnapshot->final_total,
                    'surcharge' => (int) $extension->surcharge, 'new_total' => (int) $snapshot->final_total,
                    'added_days' => max(0, (int) $snapshot->total_days - (int) $extension->baseSnapshot->total_days),
                    'total_days' => (int) $snapshot->total_days, 'currency' => (string) $snapshot->currency,
                ],
            ] : null,
            'options' => [
                'helmets_quantity' => (int) $booking->helmets_quantity,
                'delivery_required' => (bool) $booking->delivery_required,
                'delivery_address' => $booking->delivery_address,
                'client_comment' => $booking->client_comment,
            ],
            'terms' => [
                'version' => $booking->terms_version,
                'accepted_at' => $this->dateTime($booking->getAttribute('terms_accepted_at')),
            ],
            'documents' => $booking->documents->map(fn (CustomerDocument $document): array => $this->document($document))->values()->all(),
            'can_cancel' => $cancellation['can_cancel'],
            'cancellation' => $cancellation,
            'changes' => app(CustomerCancellationPolicy::class)->describeChanges($booking),
            'pending_expires_at' => $this->dateTime($booking->getAttribute('pending_expires_at')),
            'payments' => $booking->paymentsSummary(),
            'created_at' => $this->dateTime($booking->created_at),
            'updated_at' => $this->dateTime($booking->updated_at),
        ]);
    }

    /**
     * A rental with a bike swap is one booking for the customer: whole dates, the bikes in
     * order and one total; the bikes and their dates are listed in swap.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function mergeSwapChain(Booking $booking, array $item): array
    {
        $chain = app(BookingSwapChain::class)->summary($booking);
        if ($chain === null) {
            return [...$item, 'swap' => null];
        }
        $item['vehicle']['name'] = implode(' → ', $chain['vehicle_names']);
        $item['starts_on'] = $chain['starts_on'];
        $item['ends_on'] = $chain['ends_on'];
        $item['pickup_time'] = $chain['pickup_time'];
        $item['return_time'] = $chain['return_time'];
        if ($chain['total'] !== null && is_array($item['price'] ?? null)) {
            $item['price'] = [...$item['price'], 'total_days' => $chain['total_days'],
                'calculated_total' => (string) $chain['total']['final_total'],
                'final_total' => $chain['total']['final_total'], 'currency' => $chain['total']['currency'], 'extension' => null];
        }
        $pieces = app(BookingSwapChain::class)->live(app(BookingSwapChain::class)->pieces($booking));

        return [...$item, 'swap' => ['parts' => $pieces->map(fn (Booking $piece): array => [
            'vehicle_name' => (string) $piece->vehicle?->name,
            'starts_on' => $this->date($piece->getAttribute('starts_on')),
            'ends_on' => $this->date($piece->getAttribute('ends_on')),
            'pickup_time' => $this->time($piece->getRawOriginal('pickup_time')),
            'return_time' => $this->time($piece->getRawOriginal('return_time')),
        ])->values()->all()]];
    }

    /** @return array<string, mixed> */
    public function document(CustomerDocument $document): array
    {
        return [
            'id' => (int) $document->id,
            'type' => (string) $document->type,
            'filename' => (string) $document->original_filename,
            'mime_type' => $document->mime_type,
            'file_size' => is_numeric($document->file_size) ? (int) $document->file_size : null,
            'booking_public_id' => $document->booking?->public_id,
            'created_at' => $this->dateTime($document->created_at),
        ];
    }

    /** @return array<string, mixed> */
    private function photo(VehiclePhoto $photo): array
    {
        return [
            'id' => (int) $photo->id,
            'url' => $this->photos->telegramUrl($photo),
            'original_url' => $this->photos->url($photo),
            'thumbnail_url' => $this->photos->thumbnailUrl($photo),
            'alt_text' => $photo->alt_text,
            'is_primary' => (bool) $photo->is_primary,
        ];
    }

    private function contact(Customer $customer, ContactType $type): ?string
    {
        $contact = $customer->contacts->first(fn (CustomerContact $contact): bool => $contact->getRawOriginal('type') === $type->value && $contact->is_primary)
            ?? $customer->contacts->first(fn (CustomerContact $contact): bool => $contact->getRawOriginal('type') === $type->value);

        return $contact instanceof CustomerContact ? (string) $contact->value : null;
    }

    /** @return Cancellation */
    private function cancellation(Booking $booking): array
    {
        return app(CustomerCancellationPolicy::class)->describe($booking);
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : null;
    }

    private function dateTime(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }

    private function time(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : substr($value, 0, 5);
    }
}
