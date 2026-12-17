<?php

namespace App\Domain\Administration\Services;

use App\Domain\Shared\Enums\ActorType;
use App\Models\AdminTrustedDevice;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Quick PIN unlock on a browser where the administrator already signed in fully.
 *
 * The device is identified by a random secret in an encrypted, HTTP-only cookie;
 * only its SHA-256 and a password hash of the PIN are stored. Five wrong PINs turn
 * the PIN off for that device, and a password reset or "sign out everywhere"
 * (a new session_version) ends the trust of every device.
 */
class AdminPinService
{
    public const COOKIE = 'admin_device';

    public const MAX_ATTEMPTS = 5;

    public const MAX_DEVICES = 10;

    public const SESSION_METHOD = 'admin_login_method';

    private const COOKIE_MINUTES = 60 * 24 * 400;

    /** @param  array<string, string|int>  $replace */
    public static function message(string $key, array $replace = []): string
    {
        return __('admin_pin.'.$key, $replace, request()->cookie('admin_locale') === 'ru' ? 'ru' : 'en');
    }

    public function currentDevice(Request $request): ?AdminTrustedDevice
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value) || preg_match('/^(\d{1,18})\|([A-Za-z0-9]{64})$/', $value, $parts) !== 1) {
            return null;
        }

        $device = AdminTrustedDevice::query()->with('user')->find((int) $parts[1]);
        if ($device === null || ! hash_equals($device->token_hash, hash('sha256', $parts[2]))) {
            return null;
        }
        $user = $device->user;
        if (! $user->is_active || $user->session_version !== $device->session_version) {
            return null;
        }

        return $device;
    }

    /**
     * What the sign-in page may show about this browser; null keeps the ordinary form.
     *
     * @return array{name: string, locked: bool}|null
     */
    public function loginPrompt(Request $request): ?array
    {
        $device = $this->currentDevice($request);
        if ($device === null || ($device->pin_hash === null && $device->pin_disabled_at === null)) {
            return null;
        }

        return [
            'name' => strtok(trim($device->user->name), ' ') ?: $device->user->name,
            'locked' => ! $device->hasPin(),
        ];
    }

    public function deviceOf(Request $request, User $user): ?AdminTrustedDevice
    {
        $device = $this->currentDevice($request);

        return $device !== null && $device->admin_user_id === $user->id ? $device : null;
    }

    /** A new browser is trusted only from a full sign-in, never from a PIN session. */
    public function mayTrustNewDevice(Request $request): bool
    {
        return $request->session()->get(self::SESSION_METHOD) !== 'pin';
    }

    public function setPin(Request $request, User $user, string $pin): AdminTrustedDevice
    {
        $device = $this->deviceOf($request, $user);
        $created = false;

        if ($device === null) {
            if (! $this->mayTrustNewDevice($request)) {
                throw ValidationException::withMessages(['pin' => self::message('trust_new_device')]);
            }
            $secret = Str::random(64);
            $device = DB::transaction(function () use ($request, $user, $secret, $pin): AdminTrustedDevice {
                $device = AdminTrustedDevice::query()->create([
                    'admin_user_id' => $user->id,
                    'name' => $this->deviceName((string) $request->userAgent()),
                    'token_hash' => hash('sha256', $secret),
                    'pin_hash' => Hash::make($pin),
                    'failed_attempts' => 0,
                    'session_version' => $user->session_version,
                ]);
                $stale = AdminTrustedDevice::query()->where('admin_user_id', $user->id)
                    ->orderByDesc('id')->skip(self::MAX_DEVICES)->take(PHP_INT_MAX)->pluck('id');
                if ($stale->isNotEmpty()) {
                    AdminTrustedDevice::query()->whereKey($stale)->delete();
                }

                return $device;
            });
            Cookie::queue(Cookie::make(self::COOKIE, $device->id.'|'.$secret, self::COOKIE_MINUTES, httpOnly: true, sameSite: 'lax'));
            $created = true;
        } else {
            $device->forceFill([
                'pin_hash' => Hash::make($pin),
                'failed_attempts' => 0,
                'pin_disabled_at' => null,
                'session_version' => $user->session_version,
            ])->save();
        }

        $this->audit($request, $user, $device, 'admin.pin_set', ['new_device' => $created]);

        return $device;
    }

    /**
     * @return array{status: 'ok', user: User}|array{status: 'wrong', remaining: int}|array{status: 'locked'|'unavailable'}
     */
    public function attempt(Request $request, string $pin): array
    {
        $current = $this->currentDevice($request);
        if ($current === null || ! $current->hasPin()) {
            return ['status' => $current === null ? 'unavailable' : 'locked'];
        }
        $user = $current->user;
        // A PIN never replaces two-factor authentication that this account must have.
        if ($user->requires_two_factor && $user->two_factor_confirmed_at === null) {
            return ['status' => 'unavailable'];
        }

        $result = DB::transaction(function () use ($current, $pin): array {
            $device = AdminTrustedDevice::query()->whereKey($current->id)->lockForUpdate()->first();
            if ($device === null || ! $device->hasPin()) {
                return ['status' => 'locked'];
            }
            if (Hash::check($pin, (string) $device->pin_hash)) {
                $device->forceFill(['failed_attempts' => 0, 'last_used_at' => now()])->save();

                return ['status' => 'ok'];
            }

            $attempts = $device->failed_attempts + 1;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $device->forceFill(['failed_attempts' => $attempts, 'pin_hash' => null, 'pin_disabled_at' => now()])->save();

                return ['status' => 'locked', 'disabled' => true];
            }
            $device->forceFill(['failed_attempts' => $attempts])->save();

            return ['status' => 'wrong', 'remaining' => self::MAX_ATTEMPTS - $attempts];
        });

        if ($result['status'] === 'ok') {
            $this->audit($request, $user, $current, 'admin.pin_login');

            return ['status' => 'ok', 'user' => $user];
        }
        if (isset($result['disabled'])) {
            $this->audit($request, $user, $current, 'admin.pin_disabled', ['reason' => 'too_many_attempts']);
        }

        return $result['status'] === 'wrong'
            ? ['status' => 'wrong', 'remaining' => (int) $result['remaining']]
            : ['status' => 'locked'];
    }

    public function removeDevice(Request $request, User $user, AdminTrustedDevice $device): void
    {
        $isCurrent = $this->deviceOf($request, $user)?->id === $device->id;
        $device->delete();
        if ($isCurrent) {
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
        $this->audit($request, $user, $device, 'admin.pin_disabled', ['reason' => 'removed_by_admin']);
    }

    public function removeAll(Request $request, User $user): void
    {
        $ids = AdminTrustedDevice::query()->where('admin_user_id', $user->id)->pluck('id')->all();
        AdminTrustedDevice::query()->whereKey($ids)->delete();
        Cookie::queue(Cookie::forget(self::COOKIE));
        AuditLog::query()->create([
            ...$this->context($request, $user),
            'subject_type' => User::class,
            'subject_id' => $user->id,
            'action' => 'admin.pin_disabled',
            'new_values' => ['reason' => 'all_removed_by_admin', 'devices' => count($ids)],
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function devicesFor(Request $request, User $user): array
    {
        $currentId = $this->deviceOf($request, $user)?->id;

        return AdminTrustedDevice::query()->where('admin_user_id', $user->id)
            ->orderByDesc('last_used_at')->orderByDesc('id')->get()
            ->map(fn (AdminTrustedDevice $device): array => [
                'id' => $device->id,
                'name' => $device->name,
                'current' => $device->id === $currentId,
                'has_pin' => $device->hasPin(),
                'valid' => $device->session_version === $user->session_version,
                'created_at' => $device->created_at?->toIso8601String(),
                'last_used_at' => $device->last_used_at?->toIso8601String(),
            ])->values()->all();
    }

    /** PINs that are easy to guess from a glance or a pattern. */
    public static function isWeak(string $pin): bool
    {
        if (preg_match('/^(\d)\1+$/', $pin) === 1) {
            return true;
        }
        $up = $down = true;
        for ($i = 1, $length = strlen($pin); $i < $length; $i++) {
            $step = (int) $pin[$i] - (int) $pin[$i - 1];
            $up = $up && ($step === 1 || $step === -9);
            $down = $down && ($step === -1 || $step === 9);
        }

        return $up || $down;
    }

    public function deviceName(string $userAgent): string
    {
        $device = match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad') => 'iPad',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'Macintosh') => 'Mac',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Browser',
        };
        $browser = match (true) {
            str_contains($userAgent, 'Edg/') => 'Edge',
            str_contains($userAgent, 'OPR/') => 'Opera',
            str_contains($userAgent, 'YaBrowser') => 'Yandex',
            str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS') => 'Firefox',
            str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS') => 'Chrome',
            str_contains($userAgent, 'Safari/') => 'Safari',
            default => null,
        };

        return $browser === null || $device === 'Browser' ? ($browser ?? $device) : $device.' · '.$browser;
    }

    /** @param  array<string, mixed>  $values */
    private function audit(Request $request, User $user, AdminTrustedDevice $device, string $action, array $values = []): void
    {
        AuditLog::query()->create([
            ...$this->context($request, $user),
            'subject_type' => AdminTrustedDevice::class,
            'subject_id' => $device->id,
            'action' => $action,
            'new_values' => ['admin_user_id' => $user->id, 'device' => $device->name, ...$values],
        ]);
    }

    /** @return array<string, mixed> */
    private function context(Request $request, User $user): array
    {
        return [
            'actor_type' => ActorType::Admin,
            'actor_admin_id' => $user->id,
            'request_id' => Str::isUuid($id = (string) $request->attributes->get('request_id')) ? $id : null,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'created_at' => now(),
        ];
    }
}
