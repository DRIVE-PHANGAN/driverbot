<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property string $role
 * @property bool $is_active
 * @property bool $can_view_finance Granted only by the admin:finance-access command.
 * @property bool $can_delete_records Off only for partner accounts (admin:partner); then every deletion is refused.
 * @property bool $requires_two_factor On for partner accounts (admin:partner); the admin area stays closed until 2FA is confirmed.
 * @property int $session_version
 * @property Carbon|null $last_login_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'email', 'password', 'role', 'is_active', 'last_login_at'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected $table = 'admin_users';

    protected $attributes = ['session_version' => 0, 'can_view_finance' => false, 'can_delete_records' => true, 'requires_two_factor' => false];

    /** @return HasOne<AdminTelegramBinding, $this> */
    public function telegramBinding(): HasOne
    {
        return $this->hasOne(AdminTelegramBinding::class, 'admin_user_id');
    }

    /** @return HasMany<AdminTelegramBindingCode, $this> */
    public function telegramBindingCodes(): HasMany
    {
        return $this->hasMany(AdminTelegramBindingCode::class, 'admin_user_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'can_view_finance' => 'boolean',
            'can_delete_records' => 'boolean',
            'requires_two_factor' => 'boolean',
            'session_version' => 'integer',
            'last_login_at' => 'datetime',
            /* @chisel-2fa */
            'two_factor_confirmed_at' => 'datetime',
            /* @end-chisel-2fa */
        ];
    }
}
