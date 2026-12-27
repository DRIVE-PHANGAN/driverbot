<?php

namespace App\Models;

use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use Carbon\CarbonImmutable;
use Database\Factories\BookingFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** @property string|null $incident_reason */
#[Fillable(['customer_id', 'vehicle_id', 'starts_on', 'ends_on', 'pickup_time', 'return_time', 'status', 'source', 'client_comment', 'admin_note', 'cancellation_reason', 'no_show_reason', 'deposit_note', 'helmets_quantity', 'delivery_required', 'delivery_address', 'terms_accepted_at', 'terms_version', 'created_by_admin_id', 'pending_expires_at', 'reminder_version', 'approved_at', 'activated_at', 'completed_at', 'cancelled_at', 'expired_at', 'no_show_at', 'request_policy_version', 'submitted_at', 'prepayment_amount', 'prepayment_currency', 'deposit_amount', 'deposit_currency', 'historical_entry', 'historical_recorded_at'])]
#[Hidden(['contact_snapshot', 'incident_amount_thb', 'incident_reason'])]
class Booking extends Model
{
    /** @use HasFactory<BookingFactory> */
    use HasFactory, HasUuids;

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<BookingGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(BookingGroup::class, 'booking_group_id');
    }

    /** @return BelongsTo<Booking, $this> */
    public function swappedFrom(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'swapped_from_booking_id');
    }

    /** @return HasMany<Booking, $this> */
    public function swappedTo(): HasMany
    {
        return $this->hasMany(Booking::class, 'swapped_from_booking_id')->orderBy('id');
    }

    /** @return BelongsTo<Vehicle, $this> */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** @return HasMany<BookingPriceSnapshot, $this> */
    public function priceSnapshots(): HasMany
    {
        return $this->hasMany(BookingPriceSnapshot::class)->orderByDesc('version');
    }

    /** @return HasOne<BookingPriceSnapshot, $this> */
    public function latestPriceSnapshot(): HasOne
    {
        return $this->hasOne(BookingPriceSnapshot::class)->ofMany('version', 'max');
    }

    /** @return HasOne<VehicleOccupancy, $this> */
    public function occupancy(): HasOne
    {
        return $this->hasOne(VehicleOccupancy::class);
    }

    /** @return HasMany<BookingStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(BookingStatusHistory::class)->orderBy('created_at');
    }

    /** @return HasOne<BookingStatusHistory, $this> */
    public function latestStatusHistory(): HasOne
    {
        return $this->hasOne(BookingStatusHistory::class)->latestOfMany();
    }

    /** @return HasMany<GoogleCalendarEvent, $this> */
    public function googleCalendarEvents(): HasMany
    {
        return $this->hasMany(GoogleCalendarEvent::class);
    }

    /** @return HasMany<BookingExtension, $this> */
    public function extensions(): HasMany
    {
        return $this->hasMany(BookingExtension::class)->orderBy('id');
    }

    /** @return HasMany<CustomerDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(CustomerDocument::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_admin_id');
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function bookingStatus(): BookingStatus
    {
        return BookingStatus::from((string) $this->getRawOriginal('status'));
    }

    public function blocksAvailability(): bool
    {
        return $this->bookingStatus()->blocksAvailability()
            || ($this->bookingStatus() === BookingStatus::Pending && (int) $this->request_policy_version < 2);
    }

    public function pendingExpiresAt(): ?CarbonImmutable
    {
        $value = $this->getAttribute('pending_expires_at');

        if ($value === null) {
            return null;
        }

        if (! $value instanceof DateTimeInterface) {
            throw new LogicException('Booking pending expiry is not a date-time value.');
        }

        return CarbonImmutable::instance($value);
    }

    public function submittedAt(): ?CarbonImmutable
    {
        $value = $this->getAttribute('submitted_at');
        if ($value === null) {
            return null;
        }
        if (! $value instanceof DateTimeInterface) {
            throw new LogicException('Booking submission is not a date-time value.');
        }

        return CarbonImmutable::instance($value);
    }

    /** @return array<string, array{amount: string|null, currency: string|null, received: bool, received_at: string|null}> */
    public function paymentsSummary(): array
    {
        $payments = [];
        foreach (['prepayment', 'deposit'] as $payment) {
            $receivedAt = $this->getAttribute($payment.'_received_at');
            $payments[$payment] = [
                'amount' => $this->getAttribute($payment.'_amount'),
                'currency' => $this->getAttribute($payment.'_currency'),
                'received' => $receivedAt !== null,
                'received_at' => $receivedAt instanceof DateTimeInterface ? $receivedAt->format(DATE_ATOM) : null,
            ];
        }

        return $payments;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'contact_snapshot' => 'array',
            'request_policy_version' => 'integer',
            'details_version' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'historical_entry' => 'boolean',
            'historical_recorded_at' => 'immutable_datetime',
            'prepayment_amount' => 'decimal:2',
            'deposit_amount' => 'decimal:2',
            'delivery_start_fee_thb' => 'integer',
            'delivery_finish_fee_thb' => 'integer',
            'passport_held_as_deposit' => 'boolean',
            'incident_amount_thb' => 'decimal:2',
            'prepayment_received_at' => 'datetime',
            'deposit_received_at' => 'datetime',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'status' => BookingStatus::class,
            'source' => BookingSource::class,
            'helmets_quantity' => 'integer',
            'delivery_required' => 'boolean',
            'reminder_version' => 'integer',
            'terms_accepted_at' => 'datetime',
            'pending_expires_at' => 'datetime',
            'approved_at' => 'datetime',
            'activated_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'no_show_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Booking $booking): void {
            $value = $booking->getAttribute('status');
            $status = $value instanceof BookingStatus
                ? $value
                : BookingStatus::tryFrom((string) $value) ?? BookingStatus::Process;

            if ($status !== BookingStatus::Process && ! app(BookingStatusMutationGuard::class)->isAllowed()) {
                throw new LogicException('A blocking booking can only be created through the booking service.');
            }
        });

        static::updating(function (Booking $booking): void {
            if ($booking->isDirty('status') && ! app(BookingStatusMutationGuard::class)->isAllowed()) {
                throw new LogicException('Booking status can only be changed through the booking state machine.');
            }
        });
    }
}
