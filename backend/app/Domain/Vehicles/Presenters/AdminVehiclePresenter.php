<?php

namespace App\Domain\Vehicles\Presenters;

use App\Domain\Pricing\Services\VehiclePricingService;
use App\Domain\Vehicles\Services\VehicleIconService;
use App\Domain\Vehicles\Services\VehiclePhotoService;
use App\Models\Vehicle;
use App\Models\VehiclePhoto;

class AdminVehiclePresenter
{
    public function __construct(
        private readonly VehiclePhotoService $photos,
        private readonly VehiclePricingService $pricing,
    ) {}

    /** @return array<string, mixed> */
    public function listItem(Vehicle $vehicle): array
    {
        $primary = $vehicle->photos->firstWhere('is_primary', true) ?? $vehicle->photos->first();
        $activePriceCount = (int) ($vehicle->getAttribute('active_price_tiers_count') ?? 0);

        return [
            'id' => (int) $vehicle->id,
            'external_code' => (string) $vehicle->external_code,
            'name' => (string) $vehicle->name,
            'type' => (string) $vehicle->getRawOriginal('type'),
            'inventory_code' => $this->nullableString($vehicle->inventory_code),
            'plate_number' => $this->nullableString($vehicle->getAttribute('plate_number')),
            'plate_number_th' => $this->nullableString($vehicle->getAttribute('plate_number_th')),
            'chassis_number' => $this->nullableString($vehicle->getAttribute('chassis_number')),
            'engine_number' => $this->nullableString($vehicle->getAttribute('engine_number')),
            'year' => is_numeric($vehicle->year) ? (int) $vehicle->year : null,
            ...$vehicle->only(['brand', 'model', 'engine_cc', 'color', 'abs', 'seats', 'transmission', 'trim', 'bags', 'bluetooth', 'rear_camera', 'hybrid']),
            'category' => $vehicle->category === null ? null : [
                'id' => (int) $vehicle->category->id,
                'name' => (string) $vehicle->category->name,
                'is_active' => (bool) $vehicle->category->is_active,
            ],
            'is_active' => (bool) $vehicle->is_active,
            'archived_at' => $vehicle->archived_at?->toIso8601String(),
            'unfinished_bookings_count' => (int) ($vehicle->getAttribute('unfinished_bookings_count') ?? 0),
            'can_delete' => $vehicle->archived_at !== null
                && (int) ($vehicle->getAttribute('bookings_count') ?? 0) === 0
                && (int) ($vehicle->getAttribute('occupancies_count') ?? 0) === 0,
            'is_visible_for_booking' => (bool) $vehicle->is_visible_for_booking,
            'sort_order' => (int) $vehicle->sort_order,
            'pricing_preset_id' => $vehicle->pricing_preset_id === null ? null : (int) $vehicle->pricing_preset_id,
            'active_price_tiers_count' => $activePriceCount,
            'has_complete_pricing' => $activePriceCount === 15,
            'photos_count' => (int) ($vehicle->getAttribute('photos_count') ?? $vehicle->photos->count()),
            'bookings_count' => (int) ($vehicle->getAttribute('bookings_count') ?? 0),
            'primary_photo' => $primary instanceof VehiclePhoto ? $this->photo($primary) : null,
            'icon_url' => app(VehicleIconService::class)->url($vehicle),
            'updated_at' => $vehicle->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Vehicle $vehicle): array
    {
        return [
            ...$this->listItem($vehicle),
            'description' => $this->nullableString($vehicle->description),
            'description_ru' => $this->nullableString($vehicle->description_ru),
            'description_ua' => $this->nullableString($vehicle->description_ua),
            'characteristics_text' => $this->nullableString($vehicle->characteristics_text),
            'emoji' => $this->nullableString($vehicle->emoji),
            'pricing_profile' => $this->nullableString($vehicle->pricing_profile),
            'pricing_revision' => (int) $vehicle->pricing_version,
            'pricing_preset' => $vehicle->pricingPreset === null ? null : [
                'id' => (int) $vehicle->pricingPreset->id,
                'name' => (string) $vehicle->pricingPreset->name,
                'vehicle_type' => $vehicle->pricingPreset->getRawOriginal('vehicle_type'),
                'version' => (int) $vehicle->pricingPreset->version,
            ],
            'photos' => $vehicle->photos->map(fn (VehiclePhoto $photo): array => $this->photo($photo))->values()->all(),
            'pricing' => $this->pricing->matrix($vehicle),
        ];
    }

    /** @return array<string, mixed> */
    private function photo(VehiclePhoto $photo): array
    {
        return [
            'id' => (int) $photo->id,
            'url' => $this->photos->url($photo),
            'thumbnail_url' => $this->photos->thumbnailUrl($photo),
            'alt_text' => $this->nullableString($photo->alt_text),
            'sort_order' => (int) $photo->sort_order,
            'is_primary' => (bool) $photo->is_primary,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
