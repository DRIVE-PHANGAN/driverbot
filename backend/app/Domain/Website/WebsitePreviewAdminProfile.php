<?php

namespace App\Domain\Website;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Explicit extension of the installed sandbox; never a production auth bypass. */
class WebsitePreviewAdminProfile
{
    public const PUBLIC_HOST = 'drive-preview.2-26-60-62.sslip.io';

    public const ADMIN_HOST = 'admin-drive-preview.2-26-60-62.sslip.io';

    private const AUTH_METHODS = [
        '/' => ['GET', 'HEAD'],
        '/login' => ['GET', 'HEAD', 'POST'],
        '/logout' => ['POST'],
        '/two-factor-challenge' => ['GET', 'HEAD', 'POST'],
        '/user/confirm-password' => ['GET', 'HEAD', 'POST'],
        '/user/confirmed-password-status' => ['GET', 'HEAD'],
        '/.well-known/passkey-endpoints' => ['GET', 'HEAD'],
        '/passkeys/login/options' => ['GET', 'HEAD'],
        '/passkeys/login' => ['POST'],
        '/passkeys/confirm/options' => ['GET', 'HEAD'],
        '/passkeys/confirm' => ['POST'],
        '/user/passkeys/options' => ['GET', 'HEAD'],
        '/user/passkeys' => ['POST'],
        '/user/two-factor-authentication' => ['POST', 'DELETE'],
        '/user/confirmed-two-factor-authentication' => ['POST'],
        '/user/two-factor-qr-code' => ['GET', 'HEAD'],
        '/user/two-factor-secret-key' => ['GET', 'HEAD'],
        '/user/two-factor-recovery-codes' => ['GET', 'HEAD', 'POST'],
    ];

    public function enabled(): bool
    {
        return config('website.preview.enabled') === true && config('website.preview.admin_enabled', false) === true;
    }

    public function assertConfiguration(): void
    {
        if (! is_bool(config('website.preview.admin_enabled', false))) {
            throw new RuntimeException('Preview admin opt-in must be boolean.');
        }
        if (! $this->enabled()) {
            return;
        }
        $ids = $this->actorIds();
        if (config('website.preview.host') !== self::PUBLIC_HOST
            || config('website.preview.admin_host') !== self::ADMIN_HOST
            || config('app.url') !== 'https://'.self::ADMIN_HOST
            || config('website.url') !== 'https://'.self::PUBLIC_HOST
            || config('filesystems.disks.public.url') !== '/storage'
            || config('customer_auth.enabled') !== true
            || config('customer_auth.cookie') !== '__Host-drivephangan_customer'
            || config('customer_auth.cookie') === config('session.cookie')
            || config('customer_auth.providers.google.enabled') !== false
            || config('customer_auth.providers.telegram.enabled') !== false
            || config('google_calendar.enabled') !== false
            || config('passkeys.relying_party_id') !== self::ADMIN_HOST
            || config('passkeys.allowed_origins') !== ['https://'.self::ADMIN_HOST]
            || count(array_unique($ids)) !== 2) {
            throw new RuntimeException('Isolated preview admin configuration is invalid.');
        }
    }

    /** @return array{full_admin:int,booking_reviewer:int} */
    private function actorIds(): array
    {
        $ids = [];
        foreach (['full_admin', 'booking_reviewer'] as $role) {
            $value = config('website.preview.admin_actor_ids.'.$role);
            if ((! is_int($value) && (! is_string($value) || ! ctype_digit($value)))
                || (int) $value < 1 || (string) (int) $value !== (string) $value) {
                throw new RuntimeException('Synthetic preview admin identities must be pinned.');
            }
            $ids[$role] = (int) $value;
        }

        return ['full_admin' => $ids['full_admin'], 'booking_reviewer' => $ids['booking_reviewer']];
    }

    public function identityLocked(?User $actor): bool
    {
        if (! $this->enabled() || $actor === null) {
            return false;
        }
        $this->assertConfiguration();

        return ($this->actorIds()[$actor->role] ?? null) === (int) $actor->getKey();
    }

    public function assertActors(): void
    {
        if (! $this->enabled()) {
            if (DB::table('admin_users')->where('is_active', true)->exists()) {
                throw new RuntimeException('Public-only preview cannot have active administrators.');
            }

            return;
        }
        $this->assertConfiguration();
        $ids = $this->actorIds();
        $actors = DB::table('admin_users')->where('is_active', true)->get(['id', 'role', 'email', 'email_verified_at']);
        if ($actors->count() !== 2) {
            throw new RuntimeException('Unexpected active preview administrator set.');
        }
        foreach ($actors as $actor) {
            $email = match ($actor->role) {
                'full_admin' => 'preview-full-admin@drive-phangan.invalid',
                'booking_reviewer' => 'preview-reviewer@drive-phangan.invalid',
                default => null,
            };
            if ($email === null || $ids[$actor->role] !== (int) $actor->id
                || $actor->email !== $email || $actor->email_verified_at === null) {
                throw new RuntimeException('Preview administrator does not match its synthetic identity.');
            }
        }
    }

    public function allowsAdminPath(string $path, string $method): bool
    {
        if (! $this->enabled() || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }
        if (isset(self::AUTH_METHODS[$path])) {
            return in_array($method, self::AUTH_METHODS[$path], true);
        }
        if (preg_match('~^/user/passkeys/[1-9][0-9]*$~D', $path) === 1) {
            return $method === 'DELETE';
        }

        // These routes retain their ordinary auth, verification, capability,
        // CSRF, owner and conflict middleware/controllers. API/recovery/TG are absent.
        return in_array($method, ['GET', 'HEAD', 'POST', 'PATCH', 'PUT', 'DELETE'], true)
            && preg_match('~^/(?:dashboard|timeline|bookings(?:/[A-Za-z0-9._-]+)*|vehicles(?:/[A-Za-z0-9._-]+)*|pricing-presets(?:/[A-Za-z0-9._-]+)*|categories(?:/[A-Za-z0-9._-]+)*|customers(?:/[A-Za-z0-9._-]+)*|documents/[0-9]+|website(?:/[A-Za-z0-9._-]+)*|settings/(?:profile|security|password|appearance))/?$~D', $path) === 1;
    }
}
