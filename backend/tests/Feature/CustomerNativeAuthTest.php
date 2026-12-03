<?php

namespace Tests\Feature;

use App\Domain\CustomerAuth\Services\CustomerAuthReturn;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\CustomerAuth\Services\CustomerIdentityService;
use App\Domain\CustomerAuth\Services\CustomerNativeSession;
use App\Jobs\SendCustomerAuthMail;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\ServiceApiClient;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerNativeAuthTest extends TestCase
{
    use RefreshDatabase;

    private string $site = 'https://rent.example.invalid';

    private string $password = 'a simple passphrase 123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        $this->travelTo(now()->setDate(2026, 11, 26)->startOfDay());
        config(['app.key' => 'base64:'.base64_encode(str_repeat('n', 32)), 'app.url' => 'https://admin.example.invalid',
            'website.enabled' => true, 'website.url' => $this->site, 'website.domain' => 'rent.example.invalid',
            'website.demo' => false, 'website.preview.enabled' => false, 'website.block_outbound' => false,
            'website.indexable' => true, 'website.accepting_requests' => false,
            'website.places_reviews.enabled' => false, 'website.places_reviews.cards_enabled' => false,
            'customer_auth.enabled' => true, 'customer_auth.email.enabled' => true, 'customer_auth.email.delivery_ready' => true,
            'customer_auth.bot.enabled' => true, 'customer_auth.bot.username' => 'ExampleFixtureBot',
            'customer_auth.providers.google.enabled' => false, 'customer_auth.providers.telegram.enabled' => false,
            'mail.default' => 'smtp', 'session.driver' => 'database', 'security.csp.enabled' => true]);
        ServiceApiClient::query()->create(['name' => 'Synthetic auth adapter', 'token_hash' => hash('sha256', 'synthetic-bot-write'),
            'abilities' => ['bot:write'], 'is_active' => true]);
    }

    public function test_email_first_scanner_gets_do_not_create_credentials_or_consume_and_post_is_one_time(): void
    {
        $token = $this->emailLink(' Mixed@Example.invalid ');
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('customer_accounts', 0);
        $this->assertDatabaseCount('customer_email_credentials', 0);
        foreach (range(1, 2) as $_) {
            $this->web('GET', '/en/account/email/token/'.$token, [], false)->assertOk()->assertSee('Choose a password');
        }
        $this->assertNull(DB::table('customer_email_tokens')->sole()->consumed_at);
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => $this->password, 'password_confirmation' => $this->password])->assertRedirect('/en/account/login');
        $credential = DB::table('customer_email_credentials')->sole();
        $this->assertSame('mixed@example.invalid', $credential->email);
        $this->assertTrue(Hash::check($this->password, $credential->password));
        $this->web('GET', '/en/account')->assertStatus(401);
        cache()->flush();
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => $this->password, 'password_confirmation' => $this->password])->assertStatus(422);
        $this->assertDatabaseCount('customer_accounts', 1);
    }

    public function test_password_login_is_customer_only_and_reset_revokes_all_old_sessions_without_auto_login(): void
    {
        $this->register();
        cache()->flush();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertRedirect('/en/account');
        $oldCookie = $this->defaultCookies;
        $this->web('GET', '/en/account')->assertOk()->assertJsonPath('account.profile.providers', []);
        $this->web('GET', '/en/account/telegram/poll')->assertStatus(422);
        cache()->flush();
        $token = $this->emailLink('member@example.invalid', 'reset');
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => 'replacement passphrase', 'password_confirmation' => 'replacement passphrase'])->assertRedirect('/en/account/login');
        $this->assertSame(1, CustomerAccount::query()->sole()->session_version);
        $this->defaultCookies = $oldCookie;
        $this->web('GET', '/en/account')->assertStatus(401);
        cache()->flush();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertStatus(422);
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => 'replacement passphrase'])->assertRedirect('/en/account');
        $this->getJson('https://admin.example.invalid/settings/profile')->assertStatus(401);
    }

    public function test_reset_between_password_proof_and_session_write_cannot_upgrade_old_proof_to_new_version(): void
    {
        $this->register();
        cache()->flush();
        $native = new class extends CustomerNativeSession
        {
            public function login(Request $request, CustomerAccount $account): void
            {
                CustomerAccount::query()->whereKey($account->id)->increment('session_version');
                parent::login($request, $account);
            }
        };
        $this->app->instance(CustomerNativeSession::class, $native);
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertStatus(401);
        $this->web('GET', '/en/account')->assertStatus(401);
    }

    public function test_unknown_duplicate_and_rate_limited_email_requests_share_response_and_password_is_byte_bounded(): void
    {
        $token = $this->emailLink('member@example.invalid');
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => str_repeat('я', 37), 'password_confirmation' => str_repeat('я', 37)])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('customer_email_credentials', 0);
        $this->web('POST', '/en/account/email/request', ['email' => 'member@example.invalid', 'purpose' => 'register'])->assertRedirect('/en/account/login');
        $this->assertDatabaseCount('customer_email_tokens', 1);
        $this->web('POST', '/en/account/email/request', ['email' => 'unknown@example.invalid', 'purpose' => 'reset'])->assertRedirect('/en/account/login');
        $this->assertDatabaseCount('customer_email_tokens', 1);
        $this->travel(16)->minutes();
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => $this->password, 'password_confirmation' => $this->password])->assertStatus(422);
    }

    public function test_email_log_array_or_unreviewed_delivery_is_unavailable_while_bot_and_guest_links_remain(): void
    {
        foreach (['log', 'array'] as $mailer) {
            config(['mail.default' => $mailer]);
            $this->web('GET', '/ru/account/login', [], false)->assertOk()->assertSee('Войти через нашего Telegram-бота')
                ->assertDontSee('id="login-password"', false)->assertSee('/ru/scooters', false);
            $this->web('POST', '/ru/account/email/request', ['email' => 'member@example.invalid', 'purpose' => 'register'])->assertStatus(503);
        }
        config(['mail.default' => 'smtp', 'customer_auth.email.delivery_ready' => false]);
        $this->web('POST', '/ru/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertStatus(503);
        $this->assertDatabaseCount('customer_email_tokens', 0);
        Mail::assertNothingSent();
    }

    public function test_mail_outbox_encrypts_tokens_and_failed_delivery_is_bounded_and_scrubbed(): void
    {
        $token = $this->emailLink('member@example.invalid');
        $outbox = DB::table('customer_auth_mail_outbox')->sole();
        $this->assertStringNotContainsString($token, json_encode($outbox));
        $this->assertStringNotContainsString('member@example.invalid', json_encode(DB::table('customer_email_tokens')->sole()));
        Mail::swap(\Mockery::mock(Mailer::class)->shouldReceive('raw')->andThrow(new \RuntimeException('synthetic provider detail'))->getMock());
        foreach (range(1, 3) as $_) {
            (new SendCustomerAuthMail($outbox->id))->handle();
            $this->travel(3)->minutes();
        }
        $this->assertNull(DB::table('customer_auth_mail_outbox')->sole()->token_ciphertext);
        $this->assertNotNull(DB::table('customer_email_tokens')->sole()->consumed_at);
    }

    public function test_bot_inspect_confirm_poll_and_consume_require_original_browser_and_explicit_actor_confirmation(): void
    {
        [$token, $code] = $this->beginBot();
        $browser = $this->defaultCookies;
        $before = DB::table('customer_bot_login_challenges')->sole();
        $this->web('GET', '/en/account/telegram/poll')->assertOk()->assertJsonPath('data.status', 'pending');
        $this->assertEquals($before, DB::table('customer_bot_login_challenges')->sole());
        $this->attest('confirm', $token, '100001', $code)->assertStatus(422);
        $this->attest('inspect', $token, '100001')->assertOk()->assertJsonPath('data.confirmation_code', $code);
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '200002', $code)->assertStatus(409);
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->assertDatabaseCount('customers', 0);
        $this->defaultCookies = [];
        $this->web('GET', '/en/account/telegram/poll')->assertStatus(422);
        $this->web('POST', '/en/account/telegram/consume')->assertStatus(422);
        $this->defaultCookies = $browser;
        $this->web('GET', '/en/account/telegram/poll')->assertOk()->assertJsonPath('data.status', 'ready');
        $this->web('POST', '/en/account/telegram/consume')->assertRedirect('/en/account');
        $this->assertNotSame($browser, $this->defaultCookies);
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->web('GET', '/en/account')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertStatus(422);
    }

    public function test_bot_reuses_verified_legacy_customer_without_changing_private_fields_or_claiming_history(): void
    {
        $customer = Customer::query()->create(['name' => 'Existing name', 'locale' => 'ru', 'internal_note' => 'Private note', 'private_data' => ['passport_number' => 'DO NOT EXPOSE']]);
        $customer->identities()->create(['provider' => 'telegram', 'external_id' => '100001', 'metadata' => []]);
        [$token, $code] = $this->beginBot();
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->web('POST', '/en/account/telegram/consume')->assertRedirect('/en/account');
        $this->assertSame($customer->id, CustomerAccount::query()->sole()->customer_id);
        $this->assertDatabaseCount('customers', 1);
        $this->assertSame('Private note', $customer->fresh()->internal_note);
        $this->web('GET', '/en/account')->assertOk()->assertDontSee('DO NOT EXPOSE')->assertDontSee('Private note');
        $this->assertDatabaseCount('customer_account_bookings', 0);
    }

    public function test_authenticated_email_account_can_explicitly_link_bot_without_reparenting_legacy_customer(): void
    {
        $this->register();
        cache()->flush();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertRedirect('/en/account');
        $account = CustomerAccount::query()->sole();
        $legacy = Customer::query()->create(['name' => 'Legacy bot', 'locale' => 'ru']);
        $legacy->identities()->create(['provider' => 'telegram', 'external_id' => '100001', 'metadata' => []]);
        [$token, $code] = $this->beginBot(true);
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->web('POST', '/en/account/telegram/consume')->assertRedirect('/en/account');
        $this->assertSame($account->id, DB::table('customer_bot_account_identities')->sole()->customer_account_id);
        $this->assertSame($legacy->id, DB::table('customer_identities')->where('external_id', '100001')->sole()->customer_id);
        $this->assertDatabaseCount('customer_accounts', 1);
        $this->assertDatabaseCount('customer_account_bookings', 0);
    }

    public function test_private_auth_pages_never_expose_token_in_seo_or_analytics_even_after_indexing_enabled(): void
    {
        $token = $this->emailLink('member@example.invalid');
        foreach (['en', 'ru', 'uk'] as $locale) {
            $this->web('GET', '/'.$locale.'/account/email/token/'.$token, [], false)->assertOk()
                ->assertSee('content="noindex, nofollow"', false)->assertDontSee('data-website-analytics', false)
                ->assertSee('href="'.$this->site.'/'.$locale.'/account/login"', false)
                ->assertHeader('Referrer-Policy', 'no-referrer');
        }
        $this->getJson('https://admin.example.invalid/en/account/login')->assertNotFound();
        $this->web('POST', '/en/account/telegram/poll')->assertStatus(405);
        Http::assertNothingSent();
    }

    public function test_native_post_actions_use_real_csrf_middleware_and_api_requires_service_write_bearer(): void
    {
        $this->app->instance('env', 'local');
        foreach (['email/request', 'email/login', 'telegram/start', 'telegram/link', 'telegram/consume'] as $path) {
            $this->web('POST', '/en/account/'.$path)->assertStatus(419);
        }
        $this->postJson('https://admin.example.invalid/api/v1/bot/customer-auth/inspect', ['challenge' => str_repeat('a', 43), 'telegram_id' => '100001'])->assertUnauthorized();
    }

    public function test_email_attachment_requires_verified_link_in_original_authenticated_browser(): void
    {
        [$token, $code] = $this->beginBot();
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->web('POST', '/en/account/telegram/consume')->assertRedirect('/en/account');
        cache()->flush();
        $account = CustomerAccount::query()->sole();
        $this->web('POST', '/en/account/email/request', ['email' => 'member@example.invalid', 'purpose' => 'add_email'])->assertRedirect('/en/account');
        $emailToken = Crypt::decryptString(DB::table('customer_auth_mail_outbox')->sole()->token_ciphertext);
        $browser = $this->defaultCookies;
        $this->defaultCookies = [];
        $this->web('POST', '/en/account/email/token/'.$emailToken, ['password' => $this->password, 'password_confirmation' => $this->password])->assertStatus(401);
        $this->assertDatabaseCount('customer_email_credentials', 0);
        $this->defaultCookies = $browser;
        $this->web('POST', '/en/account/email/token/'.$emailToken, ['password' => $this->password, 'password_confirmation' => $this->password])->assertRedirect('/en/account/login');
        $this->assertSame($account->id, DB::table('customer_email_credentials')->sole()->customer_account_id);
        $this->assertDatabaseCount('customer_accounts', 1);
    }

    public function test_link_revocation_interleaving_rechecks_locked_account_against_original_challenge(): void
    {
        $this->register();
        cache()->flush();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertRedirect('/en/account');
        [$token, $code] = $this->beginBot(true);
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->app->instance(CustomerIdentityService::class, new class extends CustomerIdentityService
        {
            public function active(int $id, bool $lock = false): CustomerAccount
            {
                if ($lock) {
                    CustomerAccount::query()->whereKey($id)->increment('session_version');
                }

                return parent::active($id, $lock);
            }
        });
        $this->web('POST', '/en/account/telegram/consume')->assertStatus(401);
        $this->assertDatabaseCount('customer_bot_account_identities', 0);
    }

    public function test_expired_or_blocked_bot_identity_cannot_create_an_authenticated_session(): void
    {
        [$token, $code] = $this->beginBot();
        $this->travel(6)->minutes();
        $this->attest('inspect', $token, '100001')->assertStatus(422);
        $this->assertDatabaseCount('customers', 0);
        [$token, $code] = $this->beginBot();
        $customer = Customer::query()->create(['name' => 'Blocked', 'locale' => 'en']);
        $customer->identities()->create(['provider' => 'telegram', 'external_id' => '100001', 'metadata' => []]);
        CustomerAccount::query()->create(['customer_id' => $customer->id, 'is_active' => false]);
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->web('POST', '/en/account/telegram/consume')->assertStatus(401);
        $this->assertDatabaseCount('customer_bot_account_identities', 0);
    }

    public function test_mail_transport_chain_rejects_nested_log_array_and_cycles_and_probe_does_not_toggle_flags(): void
    {
        $service = app(CustomerEmailAuth::class);
        config(['mail.default' => 'outer', 'mail.mailers.outer' => ['transport' => 'failover', 'mailers' => ['smtp', 'inner']],
            'mail.mailers.inner' => ['transport' => 'roundrobin', 'mailers' => ['log']]]);
        $this->assertFalse($service->enabled());
        config(['mail.mailers.inner.mailers' => ['outer']]);
        $this->assertFalse($service->safeMailTransport());
        config(['mail.mailers.inner.mailers' => ['smtp']]);
        $this->assertTrue($service->safeMailTransport());
        config(['customer_auth.email.enabled' => false, 'customer_auth.email.delivery_ready' => false]);
        $this->artisan('customer-auth:probe-mail')->assertFailed();
        $this->assertFalse(config('customer_auth.email.delivery_ready'));
        Mail::assertNothingSent();
    }

    public function test_ui_fixtures_cover_all_locales_and_only_real_available_methods(): void
    {
        $directory = getenv('AUTH_UI_FIXTURE_DIR');
        foreach (['en', 'ru', 'uk'] as $locale) {
            $login = $this->web('GET', '/'.$locale.'/account/login', [], false)->assertOk()
                ->assertDontSee('data-provider="google"', false)->assertDontSee('data-provider="telegram"', false)
                ->assertSee('data-auth-disclosure', false);
            $bot = $this->web('POST', '/'.$locale.'/account/telegram/start', [], false)->assertOk();
            if (is_string($directory) && is_dir($directory)) {
                file_put_contents($directory.'/login-'.$locale.'.html', $login->getContent());
                file_put_contents($directory.'/bot-'.$locale.'.html', $bot->getContent());
            }
        }
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_password_attempts_are_hmac_email_bounded_across_browsers_and_expire_without_permanent_lockout(): void
    {
        $this->register();
        cache()->flush();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->defaultCookies = [];
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt]);
            $this->web('POST', '/en/account/email/login', ['email' => 'MEMBER@example.invalid', 'password' => 'wrong password'])->assertStatus(422)->assertJsonPath('error.code', 'customer_auth_failed');
        }
        $this->defaultCookies = [];
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99']);
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertStatus(422)->assertJsonPath('error.code', 'customer_auth_failed');
        $this->travel(301)->seconds();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])->assertRedirect('/en/account');
    }

    private function register(): void
    {
        $token = $this->emailLink('member@example.invalid');
        $this->web('POST', '/en/account/email/token/'.$token, ['password' => $this->password, 'password_confirmation' => $this->password])->assertRedirect('/en/account/login');
    }

    public function test_email_registration_preserves_validated_destination_without_auto_login(): void
    {
        $destination = '/en/book/42?starts_on=2026-12-10&ends_on=2026-12-15';
        $this->web('GET', '/en/account/login?'.http_build_query(['return_to' => $destination]))->assertOk();
        $this->register();
        $this->assertGuest('customer_web');
        cache()->flush();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])
            ->assertRedirect($destination);
        $this->assertNull(app(CustomerAuthReturn::class)->pending(request()));
    }

    public function test_confirmed_bot_returns_to_catalog_dates_once_and_failed_proof_does_not_consume_return(): void
    {
        $destination = '/ru/scooters?starts_on=2026-12-10&ends_on=2026-12-15&sort=price';
        $this->web('GET', '/ru/account/login?'.http_build_query(['return_to' => $destination]))->assertOk();
        [$token, $code] = $this->beginBot();
        $this->web('POST', '/en/account/telegram/consume')->assertStatus(422);
        $this->attest('inspect', $token, '100001')->assertOk();
        $this->attest('confirm', $token, '100001', $code)->assertOk();
        $this->web('GET', '/en/account/telegram/poll')->assertJsonPath('data.status', 'ready');
        $this->assertGuest('customer_web');
        $this->web('POST', '/en/account/telegram/consume')->assertRedirect($destination);
        $this->assertNull(app(CustomerAuthReturn::class)->pending(request()));
    }

    public function test_invalid_return_clears_previous_destination_and_ignores_referer(): void
    {
        $this->register();
        cache()->flush();
        $this->web('GET', '/en/account/login?return_to=%2Fen%2Fbook%2F42')->assertOk();
        $this->withHeader('Referer', 'https://evil.invalid/');
        $this->web('GET', '/en/account/login?return_to=%2F%2Fevil.invalid')->assertOk();
        $this->web('POST', '/en/account/email/login', ['email' => 'member@example.invalid', 'password' => $this->password])
            ->assertRedirect('/en/account');
    }

    private function emailLink(string $email, string $purpose = 'register'): string
    {
        $this->web('POST', '/en/account/email/request', ['email' => trim($email), 'purpose' => $purpose])->assertRedirect('/en/account/login');

        return Crypt::decryptString(DB::table('customer_auth_mail_outbox')->orderByDesc('id')->first()->token_ciphertext);
    }

    private function beginBot(bool $link = false): array
    {
        $response = $this->web('POST', '/en/account/telegram/'.($link ? 'link' : 'start'), [], false)->assertOk();
        $data = $response->viewData('botChallenge');
        parse_str(parse_url($data['deep_link'], PHP_URL_QUERY), $query);

        return [substr($query['start'], 4), $data['confirmation_code']];
    }

    private function attest(string $action, string $token, string $actor, ?string $code = null): TestResponse
    {
        return $this->postJson('https://admin.example.invalid/api/v1/bot/customer-auth/'.$action,
            ['challenge' => $token, 'telegram_id' => $actor, ...($code === null ? [] : ['confirmation_code' => $code])],
            ['Authorization' => 'Bearer synthetic-bot-write']);
    }

    private function web(string $method, string $path, array $body = [], bool $json = true): TestResponse
    {
        $response = $json ? $this->json($method, $this->site.$path, $body)
            : ($method === 'GET' ? $this->get($this->site.$path) : $this->post($this->site.$path, $body));
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === config('customer_auth.cookie')) {
                $this->defaultCookies[$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
                $this->assertTrue($cookie->isSecure());
                $this->assertTrue($cookie->isHttpOnly());
                $this->assertNull($cookie->getDomain());
            }
        }
        if ($response->status() !== 405) {
            $response->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
