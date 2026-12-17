<?php

namespace Tests\Feature\Auth;

use App\Domain\Administration\Services\AdminPinService;
use App\Models\AdminTrustedDevice;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PinLoginTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '27051984';

    /** Trusts the browser for the admin and returns the raw cookie value the browser keeps. */
    private function enrol(User $user, string $pin = self::PIN): string
    {
        $response = $this->setPin($user, $pin)->assertSessionHasNoErrors()->assertRedirect();
        $cookie = $response->getCookie(AdminPinService::COOKIE);
        $this->assertNotNull($cookie, 'The device cookie was not issued.');
        $this->assertTrue($cookie->isHttpOnly());

        return (string) $cookie->getValue();
    }

    private function setPin(User $user, string $pin, ?string $confirmation = null, ?string $cookie = null, array $session = []): TestResponse
    {
        $request = $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time(), ...$session])
            ->from(route('security.edit'));
        if ($cookie !== null) {
            $request = $request->withCookie(AdminPinService::COOKIE, $cookie);
        }

        return $request->post(route('admin-pin.store'), ['pin' => $pin, 'pin_confirmation' => $confirmation ?? $pin]);
    }

    private function pinLogin(string $cookie, string $pin): TestResponse
    {
        return $this->withCookie(AdminPinService::COOKIE, $cookie)
            ->from(route('login'))
            ->post(route('login.pin'), ['pin' => $pin]);
    }

    private function signOut(): void
    {
        auth()->guard('web')->logout();
        $this->flushSession();
    }

    public function test_an_admin_sets_a_pin_and_only_its_hash_is_stored(): void
    {
        $user = User::factory()->create();

        $cookie = $this->enrol($user);

        $device = AdminTrustedDevice::query()->sole();
        $this->assertSame($user->id, $device->admin_user_id);
        $this->assertNotSame(self::PIN, $device->pin_hash);
        $this->assertTrue(Hash::check(self::PIN, (string) $device->pin_hash));
        [$id, $secret] = explode('|', $cookie);
        $this->assertSame((string) $device->id, $id);
        $this->assertSame(hash('sha256', $secret), $device->token_hash);
        $this->assertDatabaseMissing('admin_trusted_devices', ['token_hash' => $secret]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.pin_set', 'actor_admin_id' => $user->id]);
    }

    public function test_setting_a_pin_needs_a_recent_password_confirmation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('admin-pin.store'), ['pin' => self::PIN, 'pin_confirmation' => self::PIN])
            ->assertRedirect(route('password.confirm'));
        $this->assertDatabaseCount('admin_trusted_devices', 0);
    }

    public function test_weak_mismatched_and_short_pins_are_refused(): void
    {
        $user = User::factory()->create();
        // The route allows six tries a minute; this test checks the rules, not that limit.
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['11111111', '12345678', '98765432', '89012345', '1234', 'abcdefgh', '123456789'] as $pin) {
            $this->setPin($user, $pin)->assertSessionHasErrors('pin');
        }
        $this->setPin($user, self::PIN, '27051985')->assertSessionHasErrors('pin');

        $this->assertDatabaseCount('admin_trusted_devices', 0);
    }

    public function test_the_login_page_offers_the_pin_only_on_a_trusted_device(): void
    {
        $user = User::factory()->create(['name' => 'Andrew Owner']);
        $cookie = $this->enrol($user);
        $this->signOut();

        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->component('auth/Login')->where('pinSignIn', null));

        $this->withCookie(AdminPinService::COOKIE, $cookie)->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pinSignIn.name', 'Andrew')
                ->where('pinSignIn.locked', false));
    }

    public function test_the_right_pin_signs_in_and_is_audited(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $this->signOut();

        $this->pinLogin($cookie, self::PIN)->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
        $this->assertSame('pin', session(AdminPinService::SESSION_METHOD));
        $this->assertSame($user->session_version, session('admin_session_version'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.pin_login', 'actor_admin_id' => $user->id]);
        $this->assertNotNull(AdminTrustedDevice::query()->sole()->last_used_at);
    }

    public function test_five_wrong_pins_turn_the_pin_off_for_the_device(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $this->signOut();

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->pinLogin($cookie, '00000001')->assertRedirect(route('login'))->assertSessionHasErrors('pin');
            $this->assertGuest();
        }
        $this->assertSame(4, AdminTrustedDevice::query()->sole()->failed_attempts);

        $this->pinLogin($cookie, '00000001')->assertSessionHasErrors('pin');
        $device = AdminTrustedDevice::query()->sole();
        $this->assertNull($device->pin_hash);
        $this->assertNotNull($device->pin_disabled_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.pin_disabled', 'subject_id' => (string) $device->id]);

        // Even the right PIN no longer works: a full sign-in is needed.
        $this->pinLogin($cookie, self::PIN)->assertSessionHasErrors('pin');
        $this->assertGuest();
        $this->withCookie(AdminPinService::COOKIE, $cookie)->get(route('login'))
            ->assertInertia(fn (Assert $page) => $page->where('pinSignIn.locked', true));
    }

    public function test_a_right_pin_resets_the_wrong_attempt_counter(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $this->signOut();

        $this->pinLogin($cookie, '00000001');
        $this->pinLogin($cookie, '00000001');
        $this->pinLogin($cookie, self::PIN)->assertRedirect();

        $this->assertSame(0, AdminTrustedDevice::query()->sole()->failed_attempts);
    }

    public function test_a_forged_or_missing_device_cookie_cannot_use_a_pin(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $this->signOut();
        [$id] = explode('|', $cookie);

        $this->pinLogin($id.'|'.str_repeat('a', 64), self::PIN)->assertSessionHasErrors('pin');
        $this->from(route('login'))->post(route('login.pin'), ['pin' => self::PIN])->assertSessionHasErrors('pin');

        $this->assertGuest();
        $this->assertSame(0, AdminTrustedDevice::query()->sole()->failed_attempts);
    }

    public function test_a_password_reset_or_deactivation_ends_the_device_trust(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $this->signOut();

        $user->forceFill(['session_version' => $user->session_version + 1])->save();
        $this->pinLogin($cookie, self::PIN)->assertSessionHasErrors('pin');
        $this->assertGuest();

        $other = User::factory()->create();
        $otherCookie = $this->enrol($other);
        $this->signOut();
        $other->forceFill(['is_active' => false])->save();
        $this->pinLogin($otherCookie, self::PIN)->assertSessionHasErrors('pin');
        $this->assertGuest();
    }

    public function test_a_pin_session_cannot_trust_a_new_device_but_may_change_its_own_pin(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);

        $this->setPin($user, '31415926', session: [AdminPinService::SESSION_METHOD => 'pin'])
            ->assertSessionHasErrors('pin');
        $this->assertDatabaseCount('admin_trusted_devices', 1);

        $this->setPin($user, '31415926', cookie: $cookie, session: [AdminPinService::SESSION_METHOD => 'pin'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('admin_trusted_devices', 1);
        $this->assertTrue(Hash::check('31415926', (string) AdminTrustedDevice::query()->sole()->pin_hash));
    }

    public function test_a_pin_never_replaces_required_two_factor_authentication(): void
    {
        $partner = User::factory()->create();
        $partner->forceFill(['requires_two_factor' => true])->save();

        // Without a confirmed authenticator app the PIN cannot even be set.
        $this->setPin($partner, self::PIN)->assertForbidden();
        $this->assertDatabaseCount('admin_trusted_devices', 0);

        // With 2FA confirmed the partner may trust the device after the full sign-in.
        $partner->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();
        $cookie = $this->enrol($partner);
        $this->signOut();

        // If 2FA is later switched off, the PIN stops working until it is on again.
        $partner->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
        $this->pinLogin($cookie, self::PIN)->assertSessionHasErrors('pin');
        $this->assertGuest();
        $this->assertSame(0, AdminTrustedDevice::query()->sole()->failed_attempts);
    }

    public function test_an_admin_removes_own_devices_but_not_someone_elses(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);
        $other = User::factory()->create();
        $this->enrol($other);
        $othersDevice = AdminTrustedDevice::query()->where('admin_user_id', $other->id)->sole();
        $ownDevice = AdminTrustedDevice::query()->where('admin_user_id', $user->id)->sole();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('trusted-devices.destroy', $othersDevice))->assertNotFound();
        $this->assertModelExists($othersDevice);

        $response = $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(AdminPinService::COOKIE, $cookie)
            ->delete(route('trusted-devices.destroy', $ownDevice))->assertRedirect();
        $this->assertModelMissing($ownDevice);
        $this->assertTrue($response->getCookie(AdminPinService::COOKIE, decrypt: false)?->isCleared() ?? false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.pin_disabled', 'actor_admin_id' => $user->id]);

        $this->signOut();
        $this->pinLogin($cookie, self::PIN)->assertSessionHasErrors('pin');
        $this->assertGuest();
    }

    public function test_a_partner_who_cannot_delete_records_may_still_remove_all_own_devices(): void
    {
        $partner = User::factory()->create();
        $partner->forceFill([
            'can_delete_records' => false,
            'requires_two_factor' => true,
            'two_factor_secret' => encrypt('secret'),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $this->enrol($partner);
        $this->enrol($partner);
        $this->assertDatabaseCount('admin_trusted_devices', 2);

        $this->actingAs($partner)->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('trusted-devices.destroy-all'))->assertRedirect();

        $this->assertDatabaseCount('admin_trusted_devices', 0);
    }

    public function test_the_security_page_lists_trusted_devices(): void
    {
        $user = User::factory()->create();
        $cookie = $this->enrol($user);

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->withCookie(AdminPinService::COOKIE, $cookie)
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pin.currentDeviceHasPin', true)
                ->where('pin.canTrustThisDevice', true)
                ->has('pin.devices', 1)
                ->where('pin.devices.0.current', true)
                ->where('pin.devices.0.has_pin', true));
    }

    public function test_the_pin_endpoint_is_rate_limited_per_address(): void
    {
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->from(route('login'))->post(route('login.pin'), ['pin' => '00000001']);
        }

        $this->from(route('login'))->post(route('login.pin'), ['pin' => '00000001'])->assertTooManyRequests();
        $this->assertSame(0, AuditLog::query()->where('action', 'admin.pin_login')->count());
    }

    public function test_pin_messages_follow_the_admin_language(): void
    {
        $this->withUnencryptedCookie('admin_locale', 'ru')
            ->from(route('login'))->post(route('login.pin'), ['pin' => self::PIN])
            ->assertSessionHasErrors(['pin' => 'Вход по PIN на этом устройстве недоступен. Войдите с паролем.']);
    }

    public function test_weak_pin_patterns(): void
    {
        $this->assertTrue(AdminPinService::isWeak('00000000'));
        $this->assertTrue(AdminPinService::isWeak('23456789'));
        $this->assertTrue(AdminPinService::isWeak('78901234'));
        $this->assertTrue(AdminPinService::isWeak('65432109'));
        $this->assertFalse(AdminPinService::isWeak(self::PIN));
        $this->assertSame('iPhone · Safari', app(AdminPinService::class)->deviceName(
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
        ));
    }
}
