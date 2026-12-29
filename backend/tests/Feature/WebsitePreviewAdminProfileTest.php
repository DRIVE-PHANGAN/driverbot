<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Website\PublicCatalog;
use App\Domain\Website\WebsitePreviewAdminProfile;
use App\Domain\Website\WebsitePreviewGuard;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class WebsitePreviewAdminProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00:00', 'Asia/Bangkok'));
        $this->seed();
        $this->admin = User::factory()->create(['email' => 'preview-full-admin@drive-phangan.invalid']);
        $this->reviewer = User::factory()->create(['role' => 'booking_reviewer', 'email' => 'preview-reviewer@drive-phangan.invalid']);
        config(['app.url' => 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST, 'website.enabled' => true,
            'filesystems.disks.public.url' => '/storage', 'website.url' => 'https://'.WebsitePreviewAdminProfile::PUBLIC_HOST, 'website.domain' => WebsitePreviewAdminProfile::PUBLIC_HOST,
            'website.preview.enabled' => true, 'website.preview.public_access' => true, 'website.preview.host' => WebsitePreviewAdminProfile::PUBLIC_HOST,
            'website.preview.admin_enabled' => true, 'website.preview.admin_host' => WebsitePreviewAdminProfile::ADMIN_HOST,
            'website.preview.admin_actor_ids' => ['full_admin' => $this->admin->id, 'booking_reviewer' => $this->reviewer->id],
            'website.cms.enabled' => true, 'website.cms.admin_enabled' => true, 'website.demo' => true,
            'customer_auth.enabled' => true, 'customer_auth.providers.google.enabled' => false, 'customer_auth.providers.telegram.enabled' => false,
            'google_calendar.enabled' => false, 'session.driver' => 'database',
            'passkeys.relying_party_id' => WebsitePreviewAdminProfile::ADMIN_HOST,
            'passkeys.allowed_origins' => ['https://'.WebsitePreviewAdminProfile::ADMIN_HOST],
            'session.cookie' => 'drive_phangan_preview_session', 'session.secure' => true, 'session.domain' => null,
            'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => null]);
    }

    public function test_safe_preview_full_admin_receives_cms_navigation_on_real_admin_page(): void
    {
        $this->verifiedRuntime();
        $this->signIn($this->admin);
        $this->get('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/website/cards')
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('website-admin/cards/Index', false)
            ->where('websiteCms.can_manage', true)->where('adminCapabilities.manage', true));
    }

    public function test_preview_reviewer_has_no_cms_navigation_and_cannot_open_cms(): void
    {
        $this->verifiedRuntime();
        $origin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->signIn($this->reviewer);
        $this->get($origin.'/bookings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('websiteCms.can_manage', false));
        $this->get($origin.'/website/cards')->assertForbidden();
    }

    public function test_shared_cms_navigation_rejects_wrong_host_and_disabled_opt_ins(): void
    {
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldNotReceive('verifyRuntime');
        $this->app->instance(WebsitePreviewGuard::class, $guard);
        $middleware = app(HandleInertiaRequests::class);
        $share = function (string $host) use ($middleware): bool {
            $request = Request::create('https://'.$host.'/bookings');
            $request->setUserResolver(fn () => $this->admin);

            return $middleware->share($request)['websiteCms']['can_manage'];
        };
        $this->assertFalse($share(WebsitePreviewAdminProfile::PUBLIC_HOST));
        $this->assertFalse($share('wrong.example.invalid'));
        config(['website.preview.admin_enabled' => false]);
        $this->assertFalse($share(WebsitePreviewAdminProfile::ADMIN_HOST));
        config(['website.preview.admin_enabled' => true, 'website.cms.admin_enabled' => false]);
        $this->assertFalse($share(WebsitePreviewAdminProfile::ADMIN_HOST));
    }

    public function test_shared_preview_cms_navigation_requires_the_real_runtime_boundary(): void
    {
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldReceive('verifyRuntime')->once()->andThrow(new RuntimeException('Synthetic invalid preview boundary'));
        $this->app->instance(WebsitePreviewGuard::class, $guard);
        $request = Request::create('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/bookings');
        $request->setUserResolver(fn () => $this->admin);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Synthetic invalid preview boundary');
        app(HandleInertiaRequests::class)->share($request);
    }

    public function test_public_disk_configuration_preserves_default_and_accepts_explicit_relative_override(): void
    {
        $this->assertSame('https://ordinary-admin.example.invalid/storage', $this->publicDiskConfiguration(null)['url']);
        $this->assertSame('/storage', $this->publicDiskConfiguration('/storage')['url']);
    }

    public function test_public_vehicle_photos_are_same_origin_in_real_catalog_and_detail_with_csp(): void
    {
        $this->verifiedRuntime();
        config(['security.csp.enabled' => true, 'filesystems.disks.public.url' => $this->publicDiskConfiguration('/storage')['url']]);
        PricingCalendarSetup::activate($this->admin);
        Storage::fake('public');
        $vehicle = Vehicle::factory()->create(['name' => 'Synthetic stage scooter', 'is_visible_for_booking' => true]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                    'package_total' => 300 * $tier->anchorDays(), 'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }
        $paths = ['vehicles/'.$vehicle->id.'/'.str_repeat('a', 64).'.webp', 'vehicles/'.$vehicle->id.'/'.Str::uuid().'.webp'];
        foreach ($paths as $order => $path) {
            Storage::disk('public')->put($path, file_get_contents(public_path('website/images/scooters.webp')));
            $vehicle->photos()->create(['disk' => 'public', 'file_path' => $path, 'alt_text' => 'Synthetic stage photo', 'sort_order' => $order, 'is_primary' => $order === 0]);
        }
        $origin = 'https://'.WebsitePreviewAdminProfile::PUBLIC_HOST;
        $catalog = $this->get($origin.'/en/scooters')->assertOk();
        $detail = $this->get($origin.'/en/vehicles/'.app(PublicCatalog::class)->slug($vehicle))->assertOk();
        // The detail page shows the server-made 1600 px copy, from the same public host.
        $detail->assertSee('src="/storage/vehicles/'.$vehicle->id.'/web/'.str_repeat('a', 64).'-1600.webp"', false);
        $catalog->assertSee('src="/storage/'.$paths[0].'"', false);
        foreach ([$catalog, $detail] as $response) {
            $response->assertDontSee('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/storage/', false);
            $this->assertStringContainsString("img-src 'self' data: blob:", (string) $response->headers->get('Content-Security-Policy'));
            $this->assertStringNotContainsString(WebsitePreviewAdminProfile::ADMIN_HOST, (string) $response->headers->get('Content-Security-Policy'));
        }
        $detail->assertSee('src="/storage/vehicles/'.$vehicle->id.'/web/'.pathinfo($paths[1], PATHINFO_FILENAME).'-640.webp"', false);
        app(WebsitePreviewAdminProfile::class)->assertActors();
    }

    private function publicDiskConfiguration(?string $publicUrl): array
    {
        $values = ['APP_URL' => 'https://ordinary-admin.example.invalid', 'PUBLIC_STORAGE_URL' => $publicUrl];
        $saved = [];
        foreach ($values as $key => $value) {
            $saved[$key] = ['process' => getenv($key), 'env_exists' => array_key_exists($key, $_ENV), 'env' => $_ENV[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER), 'server' => $_SERVER[$key] ?? null];
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key.'='.$value);
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
        try {
            return (require config_path('filesystems.php'))['disks']['public'];
        } finally {
            foreach ($saved as $key => $value) {
                $value['process'] === false ? putenv($key) : putenv($key.'='.$value['process']);
                if ($value['env_exists']) {
                    $_ENV[$key] = $value['env'];
                } else {
                    unset($_ENV[$key]);
                }
                if ($value['server_exists']) {
                    $_SERVER[$key] = $value['server'];
                } else {
                    unset($_SERVER[$key]);
                }
            }
        }
    }

    private function verifiedRuntime(): void
    {
        // Runtime filesystem/PG/marker guards are independently exercised by
        // their guard tests. These HTTP tests retain real auth and capabilities.
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldReceive('verifyRuntime')->atLeast()->once();
        $this->app->instance(WebsitePreviewGuard::class, $guard);
    }

    public function test_configuration_requires_exact_distinct_hosts_opt_in_and_disabled_real_integrations(): void
    {
        $profile = app(WebsitePreviewAdminProfile::class);
        $profile->assertConfiguration();
        foreach (['website.preview.admin_enabled' => 'true', 'website.preview.admin_host' => 'admin.drivephangan.com',
            'app.url' => 'https://'.WebsitePreviewAdminProfile::PUBLIC_HOST, 'customer_auth.enabled' => false,
            'customer_auth.providers.google.enabled' => true, 'customer_auth.providers.telegram.enabled' => true,
            'filesystems.disks.public.url' => 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/storage',
            'google_calendar.enabled' => true, 'passkeys.relying_party_id' => WebsitePreviewAdminProfile::PUBLIC_HOST,
            'passkeys.allowed_origins' => ['https://admin.drivephangan.com'], 'website.preview.admin_actor_ids.full_admin' => '01'] as $key => $value) {
            $old = config($key);
            config([$key => $value]);
            try {
                $profile->assertConfiguration();
                $this->fail('Unsafe staging profile accepted: '.$key);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            } finally {
                config([$key => $old]);
            }
        }
        config(['website.preview.admin_actor_ids.booking_reviewer' => $this->admin->id]);
        $this->expectException(RuntimeException::class);
        $profile->assertConfiguration();
    }

    public function test_actor_set_accepts_only_the_two_pinned_synthetic_verified_roles_and_preserves_inactive_history(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);
        app(WebsitePreviewAdminProfile::class)->assertActors();
        $this->assertSame(3, User::count());
        $this->assertFalse($inactive->fresh()->is_active);
        $this->assertSame('full_admin', $this->admin->fresh()->role);
        $this->assertSame('booking_reviewer', $this->reviewer->fresh()->role);
    }

    public function test_unlisted_active_actor_is_rejected_without_modifying_existing_users(): void
    {
        $extra = User::factory()->create();
        try {
            app(WebsitePreviewAdminProfile::class)->assertActors();
            $this->fail('Unlisted actor accepted.');
        } catch (RuntimeException) {
            $this->assertSame(3, User::where('is_active', true)->count());
            $this->assertTrue($extra->fresh()->is_active);
        }
    }

    public function test_wrong_role_real_email_and_unverified_actor_are_each_rejected(): void
    {
        foreach ([['role' => 'full_admin'], ['email' => 'reviewer@example.com'], ['email_verified_at' => null]] as $change) {
            $original = DB::table('admin_users')->where('id', $this->reviewer->id)->first();
            DB::table('admin_users')->where('id', $this->reviewer->id)->update($change);
            try {
                app(WebsitePreviewAdminProfile::class)->assertActors();
                $this->fail('Invalid actor accepted.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            } finally {
                DB::table('admin_users')->where('id', $this->reviewer->id)->update([
                    'role' => $original->role, 'email' => $original->email, 'email_verified_at' => $original->email_verified_at,
                ]);
            }
        }
    }

    public function test_disabling_admin_profile_restores_zero_active_admin_requirement(): void
    {
        config(['website.preview.admin_enabled' => false]);
        $this->expectException(RuntimeException::class);
        app(WebsitePreviewAdminProfile::class)->assertActors();
    }

    public function test_real_customer_context_accepts_only_the_distinct_secure_public_origin(): void
    {
        $context = app(CustomerAuthContext::class);
        $this->assertSame('https://'.WebsitePreviewAdminProfile::PUBLIC_HOST, $context->origin());
        $context->assertWebsite(Request::create('https://'.WebsitePreviewAdminProfile::PUBLIC_HOST.'/en/account'));
        try {
            $context->assertWebsite(Request::create('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/en/account'));
            $this->fail('Admin origin accepted as customer origin.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
        config(['app.url' => 'https://'.WebsitePreviewAdminProfile::PUBLIC_HOST]);
        $this->expectException(CustomerAuthException::class);
        $context->origin();
    }

    public function test_public_host_cannot_open_admin_and_admin_host_cannot_open_customer_or_api_routes(): void
    {
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldNotReceive('verifyRuntime');
        $this->app->instance(WebsitePreviewGuard::class, $guard);
        foreach (['/login', '/bookings', '/pricing-presets', '/website/pages', '/__qa'] as $path) {
            $this->get('https://'.WebsitePreviewAdminProfile::PUBLIC_HOST.$path)->assertNotFound();
        }
        foreach (['/en', '/en/account', '/api/v1/bot/catalog', '/forgot-password', '/settings/telegram', '/__qa'] as $path) {
            $this->get('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.$path)->assertNotFound();
        }
        $this->post('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/api/v1/bot/bookings')->assertNotFound();
    }

    public function test_admin_login_is_ordinary_auth_and_reviewer_still_cannot_manage_prices_or_cms(): void
    {
        $this->verifiedRuntime();
        $origin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->get($origin.'/login')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($origin.'/bookings')->assertRedirect($origin.'/login');
        $this->signIn($this->reviewer);
        $this->getJson($origin.'/pricing-presets')->assertForbidden();
        $this->get($origin.'/website/pages')->assertForbidden();
        $this->signIn($this->admin);
        $this->getJson($origin.'/pricing-presets')->assertOk()->assertJsonPath('calendar.active', false);
        $this->get($origin.'/website/pages')->assertOk();
    }

    public function test_staging_identity_is_readonly_but_name_and_password_remain_editable(): void
    {
        $this->verifiedRuntime();
        $origin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->signIn($this->admin);
        $this->get($origin.'/settings/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('previewIdentityLocked', true));
        $this->patchJson($origin.'/settings/profile', ['name' => 'Changed synthetic name', 'email' => 'changed@example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame('preview-full-admin@drive-phangan.invalid', $this->admin->fresh()->email);
        $this->patch($origin.'/settings/profile', ['name' => 'Changed synthetic name', 'email' => $this->admin->email])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Changed synthetic name', $this->admin->fresh()->name);
        $this->put($origin.'/settings/password', ['current_password' => 'password', 'password' => 'Another-test-secret-123!', 'password_confirmation' => 'Another-test-secret-123!'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Another-test-secret-123!', $this->admin->fresh()->password));
        $this->deleteJson($origin.'/settings/profile', ['password' => 'Another-test-secret-123!'])->assertForbidden();
        app(WebsitePreviewAdminProfile::class)->assertActors();
        $this->assertSame(2, User::count());
    }

    public function test_ordinary_nonpreview_profile_can_still_change_email_and_has_no_staging_lock(): void
    {
        config(['website.preview.enabled' => false]);
        $origin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->signIn($this->admin);
        $this->get($origin.'/settings/profile')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('previewIdentityLocked', false));
        $this->patch($origin.'/settings/profile', ['name' => 'Ordinary profile', 'email' => 'ordinary@example.com'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('ordinary@example.com', $this->admin->fresh()->email);
    }

    public function test_ordinary_nonpreview_account_deletion_retains_last_full_admin_protection(): void
    {
        config(['website.preview.enabled' => false]);
        $origin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->signIn($this->admin);
        $this->deleteJson($origin.'/settings/profile', ['password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNotNull($this->admin->fresh());
        $remaining = User::factory()->create();
        $this->delete($origin.'/settings/profile', ['password' => 'password'])->assertRedirect('/');
        $this->assertDatabaseMissing('admin_users', ['id' => $this->admin->id]);
        $this->assertTrue($remaining->fresh()->is_active);
    }

    public function test_public_cancellation_reaches_real_action_with_guest_cookie_isolation_and_owner_enforcement(): void
    {
        // A short window keeps this test about the cancellation flow, not the 17-day rule.
        config(['booking_rules.customer_cancellation_days' => 1]);
        $this->verifiedRuntime();
        $adminCookie = (string) config('session.cookie');
        $customerCookie = (string) config('customer_auth.cookie');
        $booking = app(BookingStatusMutationGuard::class)->run(fn () => Booking::factory()->create([
            'customer_id' => Customer::factory()->create()->id, 'vehicle_id' => Vehicle::factory()->create()->id,
            'status' => BookingStatus::Approved, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13',
            'pickup_time' => '12:00:00', 'return_time' => '12:00:00', 'request_policy_version' => 2,
            'prepayment_amount' => 1000, 'prepayment_currency' => 'THB', 'prepayment_received_at' => now(),
        ]));
        DB::table('website_booking_requests')->insert(['booking_id' => $booking->id, 'owner_hash' => hash('sha256', 'stage-guest-owner'),
            'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64), 'contact_channel' => 'phone']);
        $path = 'https://'.WebsitePreviewAdminProfile::PUBLIC_HOST.'/en/requests/'.$booking->public_id.'/cancel';
        $payload = ['confirmation' => 1, 'reason' => 'Synthetic cancellation'];
        $payments = $booking->paymentsSummary();
        $this->guestCookie('another-owner');
        $this->postJson($path, $payload)->assertNotFound();
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $this->guestCookie('stage-guest-owner');
        $response = $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.status', 'cancelled_by_client');
        $this->assertSame($payments, $booking->refresh()->paymentsSummary());
        $this->assertSame(1, $booking->statusHistory()->count());
        $cookies = $response->headers->getCookies();
        $names = array_map(fn ($cookie) => $cookie->getName(), $cookies);
        $this->assertContains($customerCookie, $names);
        $this->assertNotContains($adminCookie, $names);
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $customerCookie) {
                $this->assertTrue($cookie->isSecure());
                $this->assertTrue($cookie->isHttpOnly());
                $this->assertNull($cookie->getDomain());
            }
        }
    }

    private function guestCookie(string $owner): void
    {
        $store = app('session')->driver();
        $store->flush();
        $store->setId(Str::random(40));
        $store->setExists(false);
        $store->start();
        $store->put('website_owner', $owner);
        $store->save();
        $this->defaultCookies = [];
        $this->withCookie((string) config('session.cookie'), $store->getId());
    }

    public function test_finite_auth_gate_rejects_wrong_verbs_ids_hosts_and_unknown_endpoints_before_runtime(): void
    {
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldNotReceive('verifyRuntime');
        $this->app->instance(WebsitePreviewGuard::class, $guard);
        $admin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->getJson($admin.'/user/two-factor-authentication')->assertNotFound();
        $this->postJson($admin.'/user/passkeys/options')->assertNotFound();
        $this->getJson($admin.'/passkeys/login')->assertNotFound();
        $this->postJson($admin.'/passkeys/login/options')->assertNotFound();
        $this->postJson($admin.'/user/profile-information')->assertNotFound();
        foreach (['0', '-1', 'not-a-number', '1/extra'] as $id) {
            $this->deleteJson($admin.'/user/passkeys/'.$id)->assertNotFound();
        }
        $this->getJson('https://'.WebsitePreviewAdminProfile::PUBLIC_HOST.'/passkeys/login/options')->assertNotFound();
    }

    public function test_passkey_options_are_bound_to_admin_rp_and_management_keeps_password_confirmation(): void
    {
        $this->verifiedRuntime();
        $admin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->getJson($admin.'/passkeys/login/options')->assertOk()->assertJsonPath('options.rpId', WebsitePreviewAdminProfile::ADMIN_HOST)
            ->assertJsonStructure(['options' => ['challenge']]);
        $this->getJson($admin.'/user/passkeys/options')->assertUnauthorized();
        $this->postJson($admin.'/passkeys/login', [])->assertUnprocessable();
        $this->signIn($this->admin);
        $this->getJson($admin.'/user/passkeys/options')->assertStatus(423);
        $this->postJson($admin.'/user/confirm-password', ['password' => 'password'])->assertStatus(201);
        $this->getJson($admin.'/user/passkeys/options')->assertOk()->assertJsonPath('options.rp.id', WebsitePreviewAdminProfile::ADMIN_HOST);
        $this->postJson($admin.'/user/passkeys', [])->assertUnprocessable();
        $this->deleteJson($admin.'/user/passkeys/999999')->assertNotFound();
        $this->assertDatabaseCount('passkeys', 0);
    }

    public function test_totp_setup_and_disable_keep_real_auth_and_password_confirmation(): void
    {
        $this->verifiedRuntime();
        $admin = 'https://'.WebsitePreviewAdminProfile::ADMIN_HOST;
        $this->postJson($admin.'/user/two-factor-authentication')->assertUnauthorized();
        $this->signIn($this->admin);
        $this->postJson($admin.'/user/two-factor-authentication')->assertStatus(423);
        $this->postJson($admin.'/user/confirm-password', ['password' => 'password'])->assertStatus(201);
        $this->postJson($admin.'/user/two-factor-authentication')->assertOk();
        $this->assertNotNull($this->admin->fresh()->two_factor_secret);
        $this->getJson($admin.'/user/two-factor-qr-code')->assertOk()->assertJsonStructure(['svg']);
        $this->getJson($admin.'/user/two-factor-recovery-codes')->assertOk()->assertJsonCount(8);
        $this->deleteJson($admin.'/user/two-factor-authentication')->assertOk();
        $this->assertNull($this->admin->fresh()->two_factor_secret);
        app(WebsitePreviewAdminProfile::class)->assertActors();
    }

    private function signIn(User $actor): void
    {
        $this->defaultCookies = [];
        $cookieName = (string) config('session.cookie');
        $response = $this->post('https://'.WebsitePreviewAdminProfile::ADMIN_HOST.'/login', [
            'email' => $actor->email, 'password' => 'password',
        ])->assertRedirect();
        $cookie = $response->getCookie($cookieName);
        $this->assertNotNull($cookie, 'Ordinary admin login must issue its real session cookie.');
        $this->withCookie($cookieName, $cookie->getValue());
    }
}
