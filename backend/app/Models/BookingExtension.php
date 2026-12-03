<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable(['booking_id', 'idempotency_key', 'request_hash', 'base_price_snapshot_id', 'result_price_snapshot_id', 'previous_ends_on', 'previous_return_time', 'ends_on', 'return_time', 'surcharge', 'reason', 'actor_admin_id', 'actor_name'])]
class BookingExtension extends Model
{
    /** @return BelongsTo<BookingPriceSnapshot, $this> */
    public function baseSnapshot(): BelongsTo
    {
        return $this->belongsTo(BookingPriceSnapshot::class, 'base_price_snapshot_id');
    }

    /** @return BelongsTo<BookingPriceSnapshot, $this> */
    public function resultSnapshot(): BelongsTo
    {
        return $this->belongsTo(BookingPriceSnapshot::class, 'result_price_snapshot_id');
    }

    protected function casts(): array
    {
        return ['surcharge' => 'integer', 'previous_ends_on' => 'immutable_date', 'ends_on' => 'immutable_date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Booking extension agreements are immutable.'));
        static::deleting(fn () => throw new LogicException('Booking extension agreements are immutable.'));
    }
}
