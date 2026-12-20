<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $booking_id
 * @property int|null $booking_group_id
 * @property string $token_hash
 * @property string $locale
 * @property int|null $created_by_admin_id
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $revoked_at
 * @property-read Booking $booking
 * @property-read BookingGroup|null $group
 */
class BookingOfferLink extends Model
{
    protected $fillable = ['booking_id', 'booking_group_id', 'token_hash', 'locale', 'created_by_admin_id', 'confirmed_at', 'revoked_at'];

    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return BelongsTo<BookingGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(BookingGroup::class, 'booking_group_id');
    }
}
