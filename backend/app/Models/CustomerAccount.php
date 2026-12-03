<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

#[Fillable(['customer_id', 'is_active', 'session_version'])]
#[Hidden(['id', 'customer_id', 'is_active', 'session_version', 'customer', 'identities', 'remember_token'])]
class CustomerAccount extends Authenticatable
{
    protected $attributes = ['session_version' => 0, 'is_active' => true];

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<CustomerAccountIdentity, $this> */
    public function identities(): HasMany
    {
        return $this->hasMany(CustomerAccountIdentity::class);
    }

    /** @return BelongsToMany<Booking, $this> */
    public function bookings(): BelongsToMany
    {
        return $this->belongsToMany(Booking::class, 'customer_account_bookings')->withTimestamps();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'session_version' => 'integer'];
    }
}
