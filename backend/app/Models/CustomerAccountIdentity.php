<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['customer_account_id', 'provider', 'issuer', 'subject', 'email', 'phone_e164', 'phone_verified_at'])]
#[Hidden(['id', 'customer_account_id', 'issuer', 'subject', 'email', 'phone_e164', 'phone_verified_at'])]
class CustomerAccountIdentity extends Model
{
    /** @return BelongsTo<CustomerAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class, 'customer_account_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['phone_verified_at' => 'immutable_datetime'];
    }
}
