<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['state_hash', 'nonce_hash', 'session_hash', 'provider', 'intent', 'customer_account_id', 'account_session_version', 'verifier', 'redirect_uri', 'locale', 'expires_at', 'consumed_at'])]
#[Hidden(['verifier', 'state_hash', 'nonce_hash', 'session_hash'])]
class CustomerAuthChallenge extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['verifier' => 'encrypted', 'expires_at' => 'immutable_datetime', 'consumed_at' => 'immutable_datetime', 'account_session_version' => 'integer'];
    }
}
