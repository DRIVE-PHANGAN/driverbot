<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\CustomerAuth\Services\CustomerIdentityService;
use App\Domain\CustomerAuth\Services\OidcTransport;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Website\GuestBookingService;
use App\Models\AdminTelegramBinding;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\CustomerAccountIdentity;
use App\Models\CustomerAuthChallenge;
use App\Models\CustomerIdentity;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class CustomerWebAuthTest extends TestCase
{
    use RefreshDatabase;

    private Factory $providerHttp;

    private string $token = '';

    private int $tokenStatus = 200;

    private \OpenSSLAsymmetricKey $privateKey;

    private array $jwks;

    private string $site = 'https://rent.example.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00:00', 'Asia/Bangkok'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32)), 'app.url' => 'https://admin.example.invalid',
            'website.enabled' => true, 'website.url' => $this->site, 'website.domain' => 'rent.example.invalid',
            'website.preview.enabled' => false, 'website.demo' => false, 'website.block_outbound' => false,
            'website.accepting_requests' => true, 'website.terms_version' => 'TEST-1',
            'website.policies.terms.en' => 'Terms', 'website.policies.privacy.en' => 'Privacy',
            'customer_auth.enabled' => true, 'customer_auth.providers.google.enabled' => true,
            'customer_auth.providers.google.client_id' => 'synthetic-google-client', 'customer_auth.providers.google.client_secret' => 'synthetic-google-secret',
            'customer_auth.providers.telegram.enabled' => true, 'customer_auth.providers.telegram.client_id' => 'synthetic-telegram-client',
            'customer_auth.providers.telegram.client_secret' => 'synthetic-telegram-secret', 'customer_auth.providers.telegram.request_phone' => true,
            'session.driver' => 'database', 'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => null]);
        $key = openssl_pkey_new(['config' => base_path('tests/Fixtures/openssl-test.cnf'),
            'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $this->privateKey = $key;
        $details = openssl_pkey_get_details($this->privateKey);
        $this->jwks = ['keys' => [['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => 'synthetic-key',
            'n' => $this->b64($details['rsa']['n']), 'e' => $this->b64($details['rsa']['e'])]]];
        $this->providerHttp = new class extends Factory
        {
            protected function newPendingRequest()
            {
                // Keep mocked OAuth executable when the isolated PHP runtime has
                // every real network handler disabled. Fake middleware handles
                // approved synthetic URLs; reaching this transport is an error.
                return parent::newPendingRequest()->setHandler(static fn () => throw new \RuntimeException('Outbound provider transport is blocked.'));
            }
        };
        $this->providerHttp->preventStrayRequests();
        $this->providerHttp->fake([
            'https://oauth2.googleapis.com/token' => fn () => Factory::response(['id_token' => $this->token], $this->tokenStatus),
            'https://oauth.telegram.org/token' => fn () => Factory::response(['id_token' => $this->token], $this->tokenStatus),
            'https://www.googleapis.com/oauth2/v3/certs' => fn () => Factory::response($this->jwks),
            'https://oauth.telegram.org/.well-known/jwks.json' => fn () => Factory::response($this->jwks),
        ]);
        $this->app->instance(OidcTransport::class, new OidcTransport($this->providerHttp));
    }

    public function test_disabled_provider_never_calls_network_or_authenticates(): void
    {
        config(['customer_auth.providers.google.enabled' => false]);
        $this->request('GET', '/en/auth/google')->assertStatus(503)->assertJsonPath('error.code', 'customer_auth_unavailable');
        $this->assertDatabaseCount('customer_auth_challenges', 0);
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->providerHttp->assertNothingSent();
    }

    public function test_disabled_providers_keep_guest_contact_and_separate_admin_sessions_without_sign_in_links(): void
    {
        config([
            'customer_auth.providers.google.enabled' => false,
            'customer_auth.providers.telegram.enabled' => false,
            'session.domain' => 'admin.example.invalid',
            'session.secure' => true,
            'website.accepting_requests' => false,
            'business.manager_telegram' => '@SyntheticManager',
        ]);
        app()->bind(PreventRequestForgery::class, fn () => new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });

        $vehicle = $this->vehicle();
        $admin = User::factory()->create();
        $store = app('session')->driver();
        $store->start();
        $store->put(Auth::guard('web')->getName(), $admin->id);
        $store->put('admin_session_version', 0);
        $store->save();
        $adminCookie = (string) config('session.cookie');
        $customerCookie = (string) config('customer_auth.cookie');
        $this->withCookie($adminCookie, $store->getId());

        $this->get($this->site.'/en/book/'.$vehicle->id)->assertOk()
            ->assertDontSee('href="/en/account/login"', false)
            ->assertDontSee('customer-access-note', false)
            ->assertDontSee('data-booking-form', false);
        $contact = $this->get($this->site.'/en/policies/contact')->assertOk()
            ->assertDontSee('href="/en/account/login"', false)
            ->assertCookieMissing($adminCookie);
        $cookie = $contact->getCookie($customerCookie, false);
        $this->assertNotNull($cookie);
        $this->assertSame('__Host-drivephangan_customer', $cookie->getName());
        $this->assertNull($cookie->getDomain());
        $this->assertSame('/', $cookie->getPath());
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $customerSessionId = $contact->getCookie($customerCookie)->getValue();
        $this->withCookie($customerCookie, $customerSessionId);
        $this->assertDatabaseHas('sessions', ['id' => hash('sha256', 'customer_web:'.$customerSessionId)]);
        $this->assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $contact->getContent(), $csrf));

        $payload = ['name' => 'Guest', 'message' => 'A question about scooter rentals.'];
        $this->postJson($this->site.'/en/policies/contact/prepare', $payload)->assertStatus(419);
        $this->postJson($this->site.'/en/policies/contact/prepare', $payload, ['X-CSRF-TOKEN' => $csrf[1]])
            ->assertOk()->assertJsonPath('data.draft.requires_user_send', true);

        $this->getJson($this->site.'/dashboard')->assertNotFound();
        $this->getJson('https://admin.example.invalid/dashboard')->assertOk()->assertCookieMissing($customerCookie);
        unset($this->defaultCookies[$adminCookie]);
        $this->getJson('https://admin.example.invalid/dashboard')->assertUnauthorized();
        $this->assertDatabaseCount('customer_auth_challenges', 0);
        $this->providerHttp->assertNothingSent();
    }

    public function test_google_code_flow_has_pkce_one_time_state_safe_cookie_and_isolated_database_session(): void
    {
        $start = $this->begin();
        $challenge = CustomerAuthChallenge::query()->sole();
        $raw = DB::table('customer_auth_challenges')->first();
        $this->assertNotSame($challenge->verifier, $raw->verifier);
        $this->assertSame($start['code_challenge'], $this->b64(hash('sha256', $challenge->verifier, true)));
        $this->assertSame(hash('sha256', $start['nonce']), $challenge->nonce_hash);
        $this->assertSame('https://rent.example.invalid/en/auth/google/callback', $start['redirect_uri']);
        $oldCookie = $this->defaultCookies[config('customer_auth.cookie')];
        $this->sign($start);
        $this->completeLogin($start)->assertRedirect('/en/account');
        $this->assertNotSame($oldCookie, $this->defaultCookies[config('customer_auth.cookie')]);
        $this->assertDatabaseMissing('sessions', ['id' => hash('sha256', 'customer_web:'.$oldCookie)]);
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->assertDatabaseCount('admin_users', 0);
        $this->assertDatabaseCount('customer_identities', 0);
        $this->assertNull($challenge->fresh()->verifier);
        $this->request('GET', '/en/account')->assertOk()->assertJsonPath('account.profile.providers.0', 'google')
            ->assertJsonMissingPath('account.profile.subject')->assertJsonMissingPath('account.profile.customer_id');
        $sid = $this->defaultCookies[config('customer_auth.cookie')];
        $this->assertDatabaseHas('sessions', ['id' => hash('sha256', 'customer_web:'.$sid)]);
        $this->completeLogin($start)->assertUnprocessable();
        $this->assertSame('web', config('auth.defaults.guard'));
    }

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function invalidClaims(): array
    {
        return [
            'issuer' => [['iss' => 'https://attacker.example.invalid'], 'RS256'],
            'audience' => [['aud' => 'another-client'], 'RS256'],
            'multi-audience-authorized-party' => [['aud' => ['synthetic-google-client', 'other'], 'azp' => 'other'], 'RS256'],
            'expiry' => [['exp' => 1], 'RS256'],
            'future-issued' => [['iat' => 9999999999, 'exp' => 10000000099], 'RS256'],
            'nonce' => [['nonce' => 'wrong-nonce'], 'RS256'],
            'missing-nonce' => [['nonce' => null], 'RS256'],
            'unverified-email' => [['email_verified' => false], 'RS256'],
            'string-false-email' => [['email_verified' => 'false'], 'RS256'],
            'numeric-true-email' => [['email_verified' => 1], 'RS256'],
            'algorithm-confusion' => [[], 'HS256'],
            'unknown-kid' => [[], 'unknown-kid'],
            'wrong-signature' => [[], 'wrong-signature'],
            'unsigned-none' => [[], 'none'],
        ];
    }

    #[DataProvider('invalidClaims')]
    public function test_bad_claims_or_signature_fail_closed_and_consume_matching_challenge(array $claims, string $algorithm): void
    {
        $start = $this->begin();
        $this->sign($start, $claims, $algorithm);
        $this->completeLogin($start)->assertUnprocessable()->assertJsonPath('error.code', 'customer_auth_failed');
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertNotNull(CustomerAuthChallenge::query()->sole()->consumed_at);
        $this->assertNull(CustomerAuthChallenge::query()->sole()->verifier);
    }

    public function test_wrong_session_expiry_denial_and_bad_state_never_exchange_a_code(): void
    {
        $start = $this->begin();
        $cookie = $this->defaultCookies;
        $this->defaultCookies = [];
        $this->completeLogin($start)->assertUnprocessable();
        $this->defaultCookies = $cookie;
        $this->request('GET', '/en/auth/google/callback?state=invalid&code=code')->assertUnprocessable();
        $this->travel(301)->seconds();
        $this->completeLogin($start)->assertUnprocessable();
        $this->assertNull(CustomerAuthChallenge::query()->sole()->verifier);
        $this->providerHttp->assertNothingSent();
    }

    public function test_google_subject_not_email_or_issuer_format_is_the_identity_key(): void
    {
        $this->loginProvider('google');
        $first = CustomerAccount::query()->sole()->id;
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->loginProvider('google', ['iss' => 'accounts.google.com', 'email_verified' => 'true']);
        $this->assertSame($first, CustomerAccount::query()->sole()->id);
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->loginProvider('google', ['sub' => 'different-google-subject']);
        $this->assertDatabaseCount('customer_accounts', 2);
        $this->assertDatabaseCount('customer_account_identities', 2);
    }

    public function test_provider_failure_is_not_retried_and_never_leaves_partial_account(): void
    {
        $start = $this->begin();
        $this->tokenStatus = 500;
        $this->completeLogin($start)->assertUnprocessable()->assertJsonPath('error.code', 'customer_auth_failed');
        $this->assertCount(1, $this->providerHttp->recorded());
        $this->assertNotNull(CustomerAuthChallenge::query()->sole()->consumed_at);
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->assertDatabaseCount('customer_account_identities', 0);
    }

    public function test_real_csrf_middleware_rejects_link_logout_and_claim_without_token(): void
    {
        $this->loginProvider('google');
        $this->app->instance('env', 'local');
        $this->request('POST', '/en/account/link/telegram')->assertStatus(419);
        $this->request('POST', '/en/account/logout')->assertStatus(419);
        $this->request('POST', '/en/account/claim/'.Str::uuid())->assertStatus(419);
        $this->assertDatabaseCount('customer_account_identities', 1);
    }

    public function test_old_guest_cookie_cutover_preserves_only_ownership_and_exact_legacy_replay(): void
    {
        $vehicle = $this->vehicle();
        config(['customer_auth.enabled' => false]);
        $owner = str_repeat('g', 64);
        $store = app('session')->driver();
        $store->start();
        $store->put('website_owner', $owner);
        $admin = User::factory()->create();
        $adminKey = Auth::guard('web')->getName();
        $store->put($adminKey, $admin->id);
        $store->put('admin_session_version', 0);
        $store->put('auth.password_confirmed_at', now()->getTimestamp());
        $store->save();
        $oldId = $store->getId();
        $legacyPayload = ['idempotency_key' => (string) Str::uuid(), 'name' => 'Legacy Guest',
            'contact_channel' => 'phone', 'contact_value' => '+12025550123', 'starts_on' => '2026-11-10',
            'ends_on' => '2026-11-13', 'terms_accepted' => '1', 'terms_version' => 'TEST-1', 'company' => ''];
        $customer = Customer::factory()->create();
        $booking = app(BookingService::class)->create(new CreateBookingData(
            $customer->id, $vehicle->id, '2026-11-10', '2026-11-13', BookingSource::Website,
            termsAcceptedAt: now(), termsVersion: 'TEST-1'), BookingActor::customer($customer->id));
        DB::table('website_booking_requests')->insert(['owner_hash' => hash('sha256', $owner), 'idempotency_key' => $legacyPayload['idempotency_key'],
            'payload_hash' => GuestBookingService::payloadHash($vehicle->id, $legacyPayload),
            'booking_id' => $booking->id, 'contact_channel' => 'phone', 'created_at' => now(), 'updated_at' => now()]);
        $oldPayloadHash = hash('sha256', DB::table('sessions')->where('id', $oldId)->value('payload'));
        $this->withCookie((string) config('session.cookie'), $oldId);
        config(['customer_auth.enabled' => true]);
        $this->request('GET', '/en/requests/'.$booking->public_id)->assertOk();
        $customerSession = app('session')->driver('customer_isolated');
        $this->assertSame($owner, $customerSession->get('website_owner'));
        $this->assertFalse($customerSession->has($adminKey));
        $this->assertFalse($customerSession->has('admin_session_version'));
        $this->assertFalse($customerSession->has('auth.password_confirmed_at'));
        $this->request('POST', '/en/book/'.$vehicle->id, $legacyPayload)->assertStatus(303);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('booking_price_snapshots', 1);
        $this->assertSame($oldPayloadHash, hash('sha256', DB::table('sessions')->where('id', $oldId)->value('payload')));
        $this->assertDatabaseCount('customer_accounts', 0);
    }

    public function test_authenticated_idempotency_survives_new_browser_session_without_reassigning_guest_history(): void
    {
        $vehicle = $this->vehicle();
        $this->loginProvider('google');
        $payload = $this->payload();
        $this->request('POST', '/en/book/'.$vehicle->id, $payload)->assertStatus(303);
        $first = Booking::query()->sole();
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->defaultCookies = [];
        $this->loginProvider('google');
        $this->request('POST', '/en/book/'.$vehicle->id, $payload)->assertStatus(303);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('customer_account_bookings', 1);
        $this->assertSame($first->id, Booking::query()->sole()->id);
    }

    public function test_telegram_has_separate_subject_namespace_and_updates_only_latest_signed_phone_proof(): void
    {
        $legacy = Customer::factory()->create();
        CustomerIdentity::query()->create(['customer_id' => $legacy->id, 'provider' => 'telegram', 'external_id' => 'opaque-telegram-subject']);
        $this->loginProvider('telegram', ['phone_number' => '12025550123', 'phone_number_verified' => true]);
        $accountId = CustomerAccount::query()->sole()->id;
        $this->request('GET', '/en/account')->assertJsonPath('account.profile.verified_phone', '+12025550123');
        $this->assertNotSame($legacy->id, CustomerAccount::query()->sole()->customer_id);
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->loginProvider('telegram', ['phone_number' => '442079460123', 'phone_number_verified' => true]);
        $this->request('GET', '/en/account')->assertJsonPath('account.profile.verified_phone', '+442079460123');
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->loginProvider('telegram', ['phone_number' => '442079460123', 'phone_number_verified' => 'true']);
        $this->request('GET', '/en/account')->assertJsonPath('account.profile.verified_phone', null);
        $this->assertSame($accountId, CustomerAccount::query()->sole()->id);
        $this->assertNull(CustomerAccountIdentity::query()->sole()->phone_verified_at);
    }

    public function test_explicit_link_requires_current_account_and_cannot_take_another_accounts_identity(): void
    {
        $this->loginProvider('google');
        $account = CustomerAccount::query()->sole();
        $other = app(CustomerIdentityService::class)->resolve(['provider' => 'telegram', 'issuer' => 'https://oauth.telegram.org',
            'subject' => 'occupied-telegram-subject', 'name' => 'Other', 'email' => null, 'phone_e164' => null], 'en');
        $start = $this->begin('telegram', true);
        $this->sign($start, ['sub' => 'occupied-telegram-subject'], 'RS256', 'telegram');
        $this->completeLogin($start, 'telegram')->assertStatus(409)->assertJsonPath('error.code', 'customer_identity_conflict');
        $this->assertSame(1, $account->identities()->count());
        $this->assertSame(1, $other->identities()->count());
        $start = $this->begin('telegram', true);
        $this->sign($start, [], 'RS256', 'telegram');
        $this->completeLogin($start, 'telegram')->assertRedirect('/en/account');
        $this->assertSame(2, $account->identities()->count());
        $this->assertDatabaseCount('customer_accounts', 2);
    }

    public function test_authenticated_create_and_guest_claim_are_transactional_exact_ownership_not_customer_history(): void
    {
        $vehicle = $this->vehicle();
        // An existing guest request remains separate until explicit same-session claim.
        $guest = $this->payload();
        $this->request('POST', '/en/book/'.$vehicle->id, $guest)->assertStatus(303);
        $guestBooking = Booking::query()->sole();
        $this->loginProvider('google');
        $account = CustomerAccount::query()->sole();
        $this->request('GET', '/en/account')->assertJsonCount(0, 'account.requests');
        $this->request('POST', '/en/account/claim/'.$guestBooking->public_id)->assertRedirect('/en/account');
        $this->assertNotSame($guestBooking->customer_id, $account->customer_id);
        $this->request('GET', '/en/account')->assertJsonCount(1, 'account.requests');
        $payload = $this->payload();
        $this->request('POST', '/en/book/'.$vehicle->id, [...$payload, 'customer_id' => $guestBooking->customer_id])->assertStatus(303);
        $created = Booking::query()->latest('id')->firstOrFail();
        $this->assertSame($account->customer_id, $created->customer_id);
        $this->request('POST', '/en/book/'.$vehicle->id, $payload)->assertStatus(303);
        $this->assertDatabaseCount('customer_account_bookings', 2);
        $this->assertDatabaseCount('bookings', 2);
        $this->request('GET', '/en/account')->assertJsonCount(2, 'account.requests')->assertJsonMissingPath('account.requests.0.customer_id')
            ->assertJsonMissingPath('account.requests.0.admin_note')->assertJsonMissingPath('account.requests.0.documents');
        $this->request('GET', '/en/requests/'.$guestBooking->public_id)->assertOk();
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->request('GET', '/en/requests/'.$guestBooking->public_id)->assertNotFound();
    }

    public function test_cross_session_claim_other_status_revocation_and_admin_guard_isolation(): void
    {
        $vehicle = $this->vehicle();
        $this->request('POST', '/en/book/'.$vehicle->id, $this->payload())->assertStatus(303);
        $guest = Booking::query()->sole();
        $this->defaultCookies = [];
        $this->loginProvider('google');
        $this->request('POST', '/en/account/claim/'.$guest->public_id)->assertNotFound();
        $this->request('GET', '/en/requests/'.$guest->public_id)->assertNotFound();
        $this->request('GET', '/dashboard')->assertNotFound();
        $this->getJson('https://admin.example.invalid/dashboard')->assertUnauthorized();
        $this->getJson('https://admin.example.invalid/en/account')->assertNotFound();
        $this->request('GET', '/en/account')->assertOk();
        $staleCookies = $this->defaultCookies;
        $this->request('POST', '/en/account/sessions/revoke')->assertRedirect();
        $this->defaultCookies = $staleCookies;
        $this->request('GET', '/en/account')->assertUnauthorized();
        $this->assertSame('web', config('auth.defaults.guard'));
    }

    public function test_revoking_sessions_invalidates_another_live_database_session_and_disabling_account_is_enforced(): void
    {
        $this->loginProvider('google');
        $firstSession = $this->defaultCookies;
        $this->defaultCookies = [];
        $this->loginProvider('google');
        $this->request('POST', '/en/account/sessions/revoke')->assertRedirect();
        $this->defaultCookies = $firstSession;
        $this->request('GET', '/en/account')->assertUnauthorized();
        $this->defaultCookies = [];
        $this->loginProvider('google');
        CustomerAccount::query()->sole()->forceFill(['is_active' => false])->save();
        $this->request('GET', '/en/account')->assertUnauthorized();
        $this->assertDatabaseCount('customer_accounts', 1);
    }

    public function test_provider_redirect_and_return_location_cannot_be_supplied_by_the_browser(): void
    {
        $response = $this->request('GET', '/en/auth/google?return_to=https://attacker.example.invalid&redirect_uri=https://attacker.example.invalid/callback');
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $start);
        $this->assertSame('accounts.google.com', parse_url($response->headers->get('Location'), PHP_URL_HOST));
        $this->assertSame($this->site.'/en/auth/google/callback', $start['redirect_uri']);
        $this->sign($start);
        $this->completeLogin($start)->assertRedirect('/en/account');
    }

    public function test_oidc_callback_consumes_only_a_validated_session_destination(): void
    {
        $destination = '/en/vehicles/42-honda-click?starts_on=2026-12-10&ends_on=2026-12-15';
        $this->request('GET', '/en/account/login?'.http_build_query(['return_to' => $destination]))->assertOk();
        $start = $this->begin();
        $this->sign($start);
        $this->completeLogin($start)->assertRedirect($destination);
        $this->request('POST', '/en/account/logout')->assertRedirect('/en/account/login');
        $this->loginProvider('google');
    }

    public function test_invalid_customer_host_configuration_never_disables_the_admin_guard(): void
    {
        config(['website.url' => 'https://admin.example.invalid', 'website.domain' => 'admin.example.invalid']);
        $this->getJson('https://admin.example.invalid/dashboard')->assertUnauthorized();
        $this->getJson('https://admin.example.invalid/en/account')->assertStatus(503);
        $this->assertSame('web', config('auth.defaults.guard'));
    }

    public function test_persistent_container_restores_actual_admin_store_after_customer_login_and_does_not_reuse_admin_principal(): void
    {
        $admin = User::factory()->create();
        $store = app('session')->driver();
        $store->start();
        $store->put(Auth::guard('web')->getName(), $admin->id);
        $store->put('admin_session_version', 0);
        $store->save();
        $adminCookieName = (string) config('session.cookie');
        $adminCookie = $store->getId();
        $this->withCookie($adminCookieName, $adminCookie);
        $this->getJson('https://admin.example.invalid/dashboard')->assertOk();
        $this->get($this->site.'/en/cars')->assertOk()->assertSee('href="/en/account/login?return_to=%2Fen%2Fcars"', false);
        $this->loginProvider('google');
        config(['customer_auth.providers.google.enabled' => false, 'customer_auth.providers.telegram.enabled' => false]);
        $this->get($this->site.'/en/cars')->assertOk()->assertSee('href="/en/account"', false);
        $this->request('GET', '/en/account')->assertOk();
        $this->getJson('https://admin.example.invalid/dashboard')->assertOk();
        unset($this->defaultCookies[$adminCookieName]);
        $this->getJson('https://admin.example.invalid/dashboard')->assertUnauthorized();
        $this->request('GET', '/en/account')->assertOk();
        $this->assertSame('web', config('auth.defaults.guard'));
    }

    public function test_csp_provider_form_destinations_are_limited_to_customer_account_link_documents(): void
    {
        config(['security.csp.enabled' => true]);
        $this->loginProvider('google');
        $account = $this->request('GET', '/en/account');
        $this->assertStringContainsString("form-action 'self' https://accounts.google.com https://oauth.telegram.org", $account->headers->get('Content-Security-Policy'));
        $catalog = $this->request('GET', '/en/cars');
        $this->assertStringNotContainsString('accounts.google.com', $catalog->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('oauth.telegram.org', $catalog->headers->get('Content-Security-Policy'));
        config(['customer_auth.providers.telegram.enabled' => false]);
        $account = $this->request('GET', '/en/account');
        $this->assertStringNotContainsString('oauth.telegram.org', $account->headers->get('Content-Security-Policy'));
    }

    public function test_pruning_removes_only_challenges_expired_more_than_one_day_ago(): void
    {
        $base = ['nonce_hash' => hash('sha256', 'nonce'), 'session_hash' => hash('sha256', 'session'),
            'provider' => 'google', 'intent' => 'login', 'verifier' => 'encrypted-test-verifier',
            'redirect_uri' => $this->site.'/en/auth/google/callback', 'locale' => 'en'];
        foreach ([now()->subDays(2), now()->subHour(), now()->addMinutes(5)] as $index => $expiry) {
            CustomerAuthChallenge::query()->create([...$base, 'state_hash' => hash('sha256', 'state-'.$index), 'expires_at' => $expiry]);
        }
        $this->artisan('customer-auth:prune')->assertSuccessful();
        $this->assertDatabaseCount('customer_auth_challenges', 2);
        $this->assertDatabaseMissing('customer_auth_challenges', ['state_hash' => hash('sha256', 'state-0')]);
    }

    public function test_pruning_schedule_is_daily_single_server_non_overlapping_and_feature_guarded(): void
    {
        $events = array_values(array_filter(Schedule::events(), fn ($event): bool => str_contains((string) $event->command, 'customer-auth:prune')));
        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertSame(config('business.timezone'), $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        config(['customer_auth.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
        config(['customer_auth.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
    }

    public function test_completion_guest_claim_contacts_and_owner_decisions_preserve_customer_ownership(): void
    {
        $vehicle = $this->vehicle();
        $guestPayload = [...$this->payload(), 'email' => 'guest-contact@example.invalid',
            'telegram_username' => 'synthetic_guest', 'whatsapp' => '+12025550124'];
        $this->request('POST', '/en/book/'.$vehicle->id, $guestPayload)->assertStatus(303);
        $guest = Booking::query()->sole();
        $guest->update(['admin_note' => 'Synthetic operator-visible internal note']);
        $this->assertIsArray($guest->contact_snapshot);
        $snapshotHash = hash('sha256', json_encode($guest->contact_snapshot, JSON_THROW_ON_ERROR));
        $priceId = $guest->priceSnapshots()->sole()->id;

        $this->loginProvider('google');
        $account = CustomerAccount::query()->sole();
        $this->request('GET', '/en/account')->assertJsonCount(0, 'account.requests');
        $this->request('POST', '/en/account/claim/'.$guest->public_id)->assertRedirect('/en/account');
        $this->request('GET', '/en/account')->assertJsonCount(1, 'account.requests')
            ->assertJsonPath('account.requests.0.status', 'pending');

        $payload = [...$this->payload(), 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-18'];
        $this->request('POST', '/en/book/'.$vehicle->id, $payload)->assertStatus(303);
        $second = Booking::query()->latest('id')->firstOrFail();
        $this->assertSame($account->customer_id, $second->customer_id);
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $adminStore = app('session')->driver();
        $adminStore->start();
        $adminStore->put(Auth::guard('web')->getName(), $reviewer->id);
        $adminStore->put('admin_session_version', 0);
        $adminStore->save();
        $this->withCookie((string) config('session.cookie'), $adminStore->getId());
        $this->get('https://admin.example.invalid/bookings/'.$guest->public_id)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('adminCapabilities.manage', false)
                ->where('booking.customer.contacts', fn ($contacts): bool => collect($contacts)->contains(
                    fn ($contact): bool => $contact['type'] === 'phone' && $contact['value'] === '+12025550123' && $contact['verified'] === false))
                ->where('booking.admin_note', 'Synthetic operator-visible internal note')
                ->missing('booking.documents')->missing('booking.price_snapshots')
                ->missing('booking.price')->missing('booking.payments'));
        $this->post('https://admin.example.invalid/bookings/'.$guest->public_id.'/approve')->assertForbidden();
        $this->post('https://admin.example.invalid/bookings/'.$second->public_id.'/reject', ['reason' => 'Forbidden operator decision'])->assertForbidden();
        $this->assertSame('pending', $guest->fresh()->bookingStatus()->value);
        $this->assertSame('pending', $second->fresh()->bookingStatus()->value);
        $this->post('https://admin.example.invalid/bookings/'.$guest->public_id.'/price-overrides', ['manual_total' => 1, 'reason' => 'Forbidden'])->assertForbidden();
        $this->patch('https://admin.example.invalid/bookings/'.$guest->public_id.'/dates', [
            'starts_on' => '2026-11-04', 'ends_on' => '2026-11-05',
            'rental_policy_override' => true, 'rental_policy_override_reason' => 'Forbidden reviewer exception',
        ])->assertForbidden();

        $owner = User::factory()->create(['role' => 'full_admin']);
        $adminStore->put(Auth::guard('web')->getName(), $owner->id);
        $adminStore->put('admin_session_version', $owner->session_version);
        $adminStore->save();
        $this->withCookie((string) config('session.cookie'), $adminStore->getId());
        $this->post('https://admin.example.invalid/bookings/'.$guest->public_id.'/approve')->assertSessionHasNoErrors();
        $this->assertSame('approved', $guest->fresh()->bookingStatus()->value);
        $this->post('https://admin.example.invalid/bookings/'.$second->public_id.'/reject', ['reason' => 'Synthetic customer withdrawal'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $second->fresh()->bookingStatus()->value);
        $this->request('GET', '/en/account')->assertJsonCount(2, 'account.requests');
        $requests = $this->request('GET', '/en/account')->json('account.requests');
        $this->assertEqualsCanonicalizing(['approved', 'cancelled'], array_column($requests, 'status'));
        $this->assertSame($priceId, $guest->fresh()->priceSnapshots()->sole()->id);
        $this->assertSame($snapshotHash, hash('sha256', json_encode($guest->fresh()->contact_snapshot, JSON_THROW_ON_ERROR)));
        $this->assertNotSame($guest->customer_id, $account->customer_id);
        $this->request('POST', '/en/account/logout')->assertRedirect();
        $this->request('GET', '/en/requests/'.$guest->public_id)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_completion_guest_expiry_command_is_idempotent_and_discards_pending_reminders(): void
    {
        $vehicle = $this->vehicle();
        AdminTelegramBinding::query()->create([
            'admin_user_id' => User::factory()->create()->id, 'telegram_user_id' => '44556677',
            'telegram_chat_id' => '44556677', 'locale' => 'en', 'generation' => 1, 'connected_at' => now(),
        ]);
        $this->request('POST', '/en/book/'.$vehicle->id, $this->payload())->assertStatus(303);
        $booking = Booking::query()->sole();
        $this->assertGreaterThan(0, DB::table('notification_outbox')->where('deduplication_key', 'like', "booking:{$booking->public_id}:pending-reminder:%")
            ->where('event_type', 'booking.pending_reminder')->where('status', 'pending')->count());
        $priceId = $booking->priceSnapshots()->sole()->id;
        $this->assertFalse($booking->occupancy->blocks_availability);
        $this->travelTo($booking->pendingExpiresAt());
        $this->artisan('bookings:expire-pending')->assertSuccessful();
        $this->artisan('bookings:expire-pending')->assertSuccessful();
        $this->assertSame('expired', $booking->fresh()->bookingStatus()->value);
        $this->assertNull($booking->fresh()->occupancy);
        $this->assertSame($priceId, $booking->fresh()->priceSnapshots()->sole()->id);
        $this->assertSame(1, DB::table('booking_status_history')->where('booking_id', $booking->id)->where('to_status', 'expired')->count());
        $this->assertSame(0, DB::table('notification_outbox')->where('deduplication_key', 'like', "booking:{$booking->public_id}:pending-reminder:%")
            ->where('event_type', 'booking.pending_reminder')->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_customer_cancellation_after_guest_claim_requires_current_account_owner_and_retains_payments(): void
    {
        $vehicle = $this->vehicle();
        $this->request('POST', '/en/book/'.$vehicle->id, $this->payload())->assertStatus(303);
        $booking = Booking::query()->sole();
        $start = $this->begin('google');
        $this->sign($start);
        $login = $this->completeLogin($start);
        $this->assertSame(302, $login->getStatusCode(), $login->getContent());
        $this->request('POST', '/en/account/claim/'.$booking->public_id)->assertRedirect('/en/account');
        // Claiming does not replace the original guest customer; ownership is the account link.
        $this->assertNotSame(CustomerAccount::query()->sole()->customer_id, $booking->customer_id);
        $this->get($this->site.'/en/account')->assertOk()->assertSee('300.00')
            ->assertSee('data-rental-average', false)->assertSee('data-cancel-booking', false)
            ->assertSee('/en/requests/'.$booking->public_id.'/cancel', false);
        $before = $booking->paymentsSummary();
        $path = '/en/requests/'.$booking->public_id.'/cancel';
        $this->request('POST', $path, ['confirmation' => 1])->assertOk()->assertJsonPath('data.status', 'cancelled_by_client');
        $count = $booking->statusHistory()->count();
        $this->request('POST', $path, ['confirmation' => 1])->assertOk();
        $this->assertSame($count, $booking->statusHistory()->count());
        $this->assertSame($before, $booking->refresh()->paymentsSummary());
        $this->request('GET', '/en/account')->assertJsonPath('account.requests.0.status', 'cancelled_by_client');
        $this->get($this->site.'/en/account')->assertOk()->assertSee('Cancelled by you')
            ->assertSee('300.00')->assertDontSee('data-cancel-booking', false);
        $this->request('POST', '/en/account/logout')->assertRedirect('/en/account/login');
        $this->request('POST', $path, ['confirmation' => 1])->assertNotFound();
        $this->loginProvider('google', ['sub' => 'different-synthetic-account']);
        $this->request('POST', $path, ['confirmation' => 1])->assertNotFound();
        Http::assertNothingSent();
    }

    private function begin(string $provider = 'google', bool $link = false): array
    {
        $response = $this->request($link ? 'POST' : 'GET', $link ? '/en/account/link/'.$provider : '/en/auth/'.$provider);
        $response->assertRedirect();
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $start);

        return $start;
    }

    private function sign(array $start, array $overrides = [], string $algorithm = 'RS256', string $provider = 'google'): void
    {
        $claims = ['iss' => $provider === 'google' ? 'https://accounts.google.com' : 'https://oauth.telegram.org',
            'aud' => 'synthetic-'.$provider.'-client', 'sub' => $provider === 'google' ? 'opaque-google-subject' : 'opaque-telegram-subject',
            'id' => 987654321, 'iat' => now()->timestamp, 'exp' => now()->addHour()->timestamp,
            'nonce' => $start['nonce'], 'email' => 'same@example.invalid', 'email_verified' => true, 'name' => 'Synthetic Customer', ...$overrides];
        if ($algorithm === 'none') {
            $this->token = $this->b64(json_encode(['alg' => 'none', 'kid' => 'synthetic-key'])).'.'.$this->b64(json_encode($claims)).'.';

            return;
        }
        $key = $algorithm === 'HS256' ? str_repeat('x', 64) : ($algorithm === 'wrong-signature'
            ? openssl_pkey_new(['config' => base_path('tests/Fixtures/openssl-test.cnf'), 'private_key_bits' => 2048])
            : $this->privateKey);
        $this->token = JWT::encode($claims, $key, $algorithm === 'HS256' ? 'HS256' : 'RS256', $algorithm === 'unknown-kid' ? 'unknown-key' : 'synthetic-key');
    }

    private function completeLogin(array $start, string $provider = 'google'): TestResponse
    {
        return $this->request('GET', '/en/auth/'.$provider.'/callback?'.http_build_query(['state' => $start['state'], 'code' => 'synthetic-code']));
    }

    private function loginProvider(string $provider, array $claims = []): void
    {
        $start = $this->begin($provider);
        $this->sign($start, $claims, 'RS256', $provider);
        $this->completeLogin($start, $provider)->assertRedirect('/en/account');
    }

    private function request(string $method, string $path, array $data = []): TestResponse
    {
        $response = $method === 'GET' ? $this->getJson($this->site.$path) : $this->postJson($this->site.$path, $data);
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === config('customer_auth.cookie')) {
                $decrypted = $response->getCookie($cookie->getName());
                $this->defaultCookies[$cookie->getName()] = $decrypted->getValue();
                $this->assertTrue($cookie->isSecure());
                $this->assertTrue($cookie->isHttpOnly());
                $this->assertNull($cookie->getDomain());
                $this->assertSame('lax', $cookie->getSameSite());
            }
        }
        if (str_contains($path, '/account') || str_contains($path, '/auth/')) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }

    private function vehicle(): Vehicle
    {
        $this->seed();
        // Ownership and OIDC tests retain their explicit three-day fixture.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
        $vehicle = Vehicle::factory()->create(['category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                    'package_total' => 300 * $tier->anchorDays(), 'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }

        return $vehicle;
    }

    private function payload(): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'name' => 'Guest', 'phone' => '+12025550123', 'phone_country' => 'US',
            'preferred_contact_channel' => 'phone', 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13',
            'terms_accepted' => true, 'terms_version' => 'TEST-1', 'company' => ''];
    }

    private function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
