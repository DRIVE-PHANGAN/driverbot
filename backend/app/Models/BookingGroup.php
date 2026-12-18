<?php

namespace App\Models;

use App\Domain\Bookings\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Several bikes booked together by one customer for the same dates. Each bike
 * is still its own booking; the group only ties them to one offer and one total.
 *
 * @property int $id
 * @property string $public_id
 * @property int $customer_id
 * @property int|null $created_by_admin_id
 * @property Carbon|null $created_at
 * @property-read Collection<int, Booking> $bookings
 */
class BookingGroup extends Model
{
    use HasUuids;

    /** Bookings the team removed from the group stay linked for history but no longer count. */
    public const REMOVED_STATUSES = [BookingStatus::Cancelled, BookingStatus::CancelledByClient];

    protected $fillable = ['customer_id', 'created_by_admin_id'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return HasMany<Booking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class)->orderBy('id');
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return Collection<int, Booking> */
    public function members(): Collection
    {
        $removed = array_map(fn (BookingStatus $status): string => $status->value, self::REMOVED_STATUSES);

        return $this->bookings()->whereNotIn('status', $removed)->with(['vehicle', 'latestPriceSnapshot'])->get();
    }
}
