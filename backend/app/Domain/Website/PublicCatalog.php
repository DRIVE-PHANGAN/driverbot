<?php

namespace App\Domain\Website;

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Vehicles\Services\VehiclePhotoVariants;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicCatalog
{
    /** @return Builder<Vehicle> */
    public function query(): Builder
    {
        return $this->eligible(Vehicle::query())->with(['photos', 'category', 'pricingPreset']);
    }

    /** @param Builder<Vehicle> $query
     * @return Builder<Vehicle>
     */
    public function eligible(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('is_visible_for_booking', true)
            ->whereNull('archived_at')->where(fn (Builder $q) => $q->whereNull('category_id')->orWhereHas('category', fn (Builder $q) => $q->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('vehicle_type')->orWhereColumn('categories.vehicle_type', 'vehicles.type'))));
    }

    public function find(int $id): Vehicle
    {
        return $this->query()->findOrFail($id);
    }

    public function slug(Vehicle $vehicle): string
    {
        return $vehicle->id.'-'.(Str::slug($vehicle->name) ?: 'vehicle');
    }

    /** @return array<string, mixed> */
    public function quote(Vehicle $vehicle, string $start, string $end): array
    {
        return $this->quoteArray(app(PricingService::class)->quoteCustomer($vehicle, RentalPeriod::fromStrings($start, $end), '12:00', '12:00'));
    }

    /** @return array<string, mixed> */
    private function quoteArray(PriceQuote $quote): array
    {
        return [
            'start_date' => $quote->startsOn, 'end_date' => $quote->endsOn,
            'total_days' => $quote->totalDays, 'final_total' => $quote->finalTotal,
            'currency' => $quote->currency, 'average_daily' => round($quote->finalTotal / $quote->totalDays, 2),
            ...($quote->calculation === null ? [] : ['calculation' => $quote->calculation]),
            // RentalPolicy currently has no approved public payment schedule.
            // Do not turn unknown deposits into zero, or include them in rental price.
            'payments' => [
                'prepayment' => ['amount' => null, 'currency' => null, 'status' => 'pending_confirmation'],
                'deposit' => ['amount' => null, 'currency' => null, 'status' => 'pending_confirmation'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $dates
     * @param  array{quote:?array<string,mixed>,catalog_average:?float}|null  $preparedPricing
     * @return array<string, mixed>
     */
    public function present(Vehicle $vehicle, string $locale, array $dates = [], ?bool $available = null, ?array $preparedPricing = null): array
    {
        $checked = ! empty($dates['starts_on']) && ! empty($dates['ends_on']);
        if ($checked && $available === null) {
            $available = app(PublicAvailability::class)->forVehicles([(int) $vehicle->id], $dates['starts_on'], $dates['ends_on'])[$vehicle->id];
        }
        $sameOriginGallery = $this->servesGalleryFromPublicHost();
        $vehiclePhotoPath = '~^vehicles/'.(int) $vehicle->id.'/[A-Za-z0-9_-]+\.(?i:jpe?g|png|webp)$~D';
        $variantPath = '~^vehicles/'.(int) $vehicle->id.'/web/[A-Za-z0-9_-]+\.webp$~D';
        $publicUrl = fn (string $path): string => $sameOriginGallery && preg_match($variantPath, $path) === 1
            ? '/storage/'.$path : Storage::disk('public')->url($path);
        $variants = app(VehiclePhotoVariants::class);
        $photos = $vehicle->photos
            ->filter(fn ($photo) => $photo->disk === 'public' && $this->isPublicPhotoPath($photo->file_path))
            ->map(function ($photo) use ($sameOriginGallery, $vehiclePhotoPath, $publicUrl, $variants, $vehicle): array {
                // Smaller copies made on the server (sharp, light); missing ones fall back to the original.
                $ready = $variants->existing('public', (string) $photo->file_path);

                return [
                    'url' => $sameOriginGallery && preg_match($vehiclePhotoPath, $photo->file_path)
                        ? '/storage/'.$photo->file_path : Storage::disk('public')->url($photo->file_path),
                    'large' => isset($ready['large']) ? $publicUrl($ready['large']) : null,
                    'small' => isset($ready['small']) ? $publicUrl($ready['small']) : null,
                    'alt' => $photo->alt_text ?: $vehicle->name,
                ];
            })->values()->all();
        if ($photos === [] && config('website.demo') && app()->environment(['local', 'testing'])
            && str_starts_with($vehicle->external_code, 'WEBSITE-DEMO-')
            && $vehicle->pricingPreset?->name === 'HR-V 2023' && is_file(public_path('website/images/demo-honda-hrv.webp'))) {
            $photos[] = ['url' => '/website/images/demo-honda-hrv.webp', 'alt' => 'DEMO Honda HR-V 2023 — supplied reference image'];
        }
        $quote = null;
        if ($checked && $available) {
            try {
                $quote = $preparedPricing === null ? $this->quote($vehicle, $dates['starts_on'], $dates['ends_on']) : $preparedPricing['quote'];
            } catch (PricingException|BookingException) {
                // Missing/incomplete pricing is not represented as an invented public price.
            }
        }
        $description = match ($locale) {
            'ru' => $vehicle->description_ru, 'uk' => $vehicle->description_ua, default => $vehicle->description
        };
        $minimumDays = app(CustomerRentalPolicy::class)->minimumDays($vehicle->category_id);
        $linkDates = collect($dates)->only(['starts_on', 'ends_on'])->filter(fn ($value) => is_string($value) && $value !== '')->all();

        return [
            'id' => (int) $vehicle->id, 'name' => $vehicle->name, 'type' => $vehicle->getRawOriginal('type'),
            'slug' => $this->slug($vehicle), 'url' => route('website.vehicle', ['locale' => $locale, 'slug' => $this->slug($vehicle), ...$linkDates]),
            'booking_url' => route('website.booking', ['locale' => $locale, 'vehicle' => $vehicle->id, ...$linkDates]),
            'availability_url' => route('website.availability', ['locale' => $locale, 'vehicle' => $vehicle->id]),
            'availability' => ['status' => $checked ? ($available ? 'available' : 'unavailable') : 'not_checked',
                'starts_on' => $checked ? $dates['starts_on'] : null, 'ends_on' => $checked ? $dates['ends_on'] : null,
                'inclusive' => false, 'interval_semantics' => 'half_open', 'pickup_time' => '12:00', 'return_time' => '12:00', 'timezone' => 'Asia/Bangkok'],
            ...$vehicle->only(['year', 'brand', 'model', 'engine_cc', 'color', 'abs', 'seats', 'transmission', 'trim', 'bags', 'bluetooth', 'rear_camera', 'hybrid']),
            'category' => $vehicle->category?->name, 'description' => $description ?: $vehicle->description,
            'photos' => $photos, 'primary_photo' => $photos[0] ?? null, 'quote' => $quote,
            // Informational selected-period average also explains a busy card's
            // price-filter match. Its quote/availability/actions remain unchanged.
            'catalog_price_average' => $preparedPricing['catalog_average'] ?? null,
            'catalog_price_currency' => isset($preparedPricing['catalog_average']) ? (string) config('business.currency') : null,
            'minimum_days' => $minimumDays,
            // Illustrative tomorrow/month examples are only rendered before
            // dates are selected; never calculate hidden extra quotes per card.
            'pricePreview' => $checked ? null : $this->pricePreview($vehicle, $minimumDays),
        ];
    }

    /**
     * @param  Collection<int, Vehicle>  $vehicles
     * @param  array<string, mixed>  $dates
     * @param  array<int,array{quote:?array<string,mixed>,catalog_average:?float}>  $preparedPricing
     * @param  array<int,bool>|null  $preparedAvailability
     * @return Collection<int, array<string, mixed>>
     */
    public function presentMany(Collection $vehicles, string $locale, array $dates = [], array $preparedPricing = [], ?array $preparedAvailability = null): Collection
    {
        $availability = $preparedAvailability ?? (! empty($dates['starts_on']) && ! empty($dates['ends_on'])
            ? app(PublicAvailability::class)->forVehicles(array_values($vehicles->map(fn (Vehicle $vehicle): int => $vehicle->id)->all()), $dates['starts_on'], $dates['ends_on']) : []);

        return $vehicles->map(fn (Vehicle $vehicle): array => $this->present($vehicle, $locale, $dates, $availability[$vehicle->id] ?? null, $preparedPricing[$vehicle->id] ?? null));
    }

    private function servesGalleryFromPublicHost(): bool
    {
        $appUrl = rtrim((string) config('app.url'), '/');
        $appHost = parse_url($appUrl, PHP_URL_HOST);
        $websiteHost = parse_url((string) config('website.url'), PHP_URL_HOST);

        return config('filesystems.disks.public.driver') === 'local'
            && rtrim((string) config('filesystems.disks.public.url'), '/') === $appUrl.'/storage'
            && is_string($appHost) && is_string($websiteHost) && strcasecmp($websiteHost, $appHost) !== 0
            && strcasecmp(request()->getHost(), $websiteHost) === 0;
    }

    private function isPublicPhotoPath(string $path): bool
    {
        $decoded = rawurldecode($path);

        return $decoded !== '' && ! str_starts_with($decoded, '/') && ! str_contains($decoded, '..')
            && ! str_contains($decoded, '\\') && preg_match('/[\x00-\x1f\x7f]|%[0-9a-f]{2}/i', $decoded) === 0;
    }

    /** @return array<string, mixed> */
    private function pricePreview(Vehicle $vehicle, int $minimumDays): array
    {
        $today = WebsitePickupDate::earliest();
        $startsOn = $today->format('Y-m-d');
        $previews = ['starts_on' => $startsOn, 'minimum_days' => $minimumDays, 'day' => null, 'month' => null];
        try {
            // The card's "/ day" figure is the 1-day tariff for the first
            // bookable date, as set in the vehicle's prices. It is shown even
            // when the minimum rental is longer: the card states that minimum.
            $previews['day'] = $this->quoteArray(app(PricingService::class)->quoteDisplayTariff(
                $vehicle, RentalPeriod::fromStrings($startsOn, $today->addDay()->format('Y-m-d'))));
        } catch (PricingException) {
            // Illustrative dated pricing only: not a fallback tariff or availability promise.
        }
        try {
            $previews['month'] = $this->quote($vehicle, $startsOn, $today->addMonthNoOverflow()->format('Y-m-d'));
        } catch (PricingException|BookingException) {
            // Illustrative dated pricing only: not a fallback tariff or availability promise.
        }

        return $previews;
    }
}
