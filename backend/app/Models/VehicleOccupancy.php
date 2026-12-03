<?php

namespace App\Models;

use App\Casts\DateOnlyCast;
use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Availability\ValueObjects\RentalInterval;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['vehicle_id', 'booking_id', 'type', 'starts_on', 'ends_on', 'starts_at', 'ends_at', 'interval_precision', 'blocks_availability', 'label', 'created_by_admin_id', 'metadata'])]
class VehicleOccupancy extends Model
{
    public function occupancyType(): OccupancyType
    {
        return OccupancyType::from((string) $this->getRawOriginal('type'));
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => OccupancyType::class,
            'starts_on' => DateOnlyCast::class,
            'ends_on' => DateOnlyCast::class,
            'blocks_availability' => 'boolean',
            'metadata' => 'array',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $occupancy): void {
            $booking = $occupancy->booking_id === null ? null : $occupancy->booking()->first();
            $start = $occupancy->getAttribute('starts_on');
            $end = $occupancy->getAttribute('ends_on');
            $interval = RentalInterval::fromDates(
                $start instanceof DateTimeInterface ? $start->format('Y-m-d') : substr((string) $start, 0, 10),
                $end instanceof DateTimeInterface ? $end->format('Y-m-d') : substr((string) $end, 0, 10),
                $booking?->getRawOriginal('pickup_time'),
                $booking?->getRawOriginal('return_time'),
                $occupancy->type === OccupancyType::Maintenance,
            );
            // Keep explicit UTC offsets in storage/bindings on both drivers.
            // Eloquent's default date formatter would strip the offset here.
            $occupancy->setRawAttributes([...$occupancy->getAttributes(), ...$interval->attributes()]);
        });
    }
}
