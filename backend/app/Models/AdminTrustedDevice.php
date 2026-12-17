<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A browser on which an administrator signed in fully and chose to unlock later with a PIN.
 *
 * @property int $id
 * @property int $admin_user_id
 * @property string $name
 * @property string $token_hash
 * @property string|null $pin_hash
 * @property int $failed_attempts
 * @property Carbon|null $pin_disabled_at
 * @property int $session_version
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
#[Fillable(['admin_user_id', 'name', 'token_hash', 'pin_hash', 'failed_attempts', 'pin_disabled_at', 'session_version', 'last_used_at'])]
#[Hidden(['token_hash', 'pin_hash'])]
class AdminTrustedDevice extends Model
{
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id');
    }

    public function hasPin(): bool
    {
        return $this->pin_hash !== null && $this->pin_disabled_at === null;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'failed_attempts' => 'integer',
            'session_version' => 'integer',
            'pin_disabled_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }
}
