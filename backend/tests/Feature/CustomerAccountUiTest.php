<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class CustomerAccountUiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32)), 'app.url' => 'https://admin.example.invalid',
            'website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => 'rent.example.invalid',
            'website.preview.enabled' => false, 'website.demo' => false, 'customer_auth.enabled' => true,
            'customer_auth.providers.google.enabled' => false, 'customer_auth.providers.telegram.enabled' => false]);
    }

    public function test_unavailable_methods_preserve_guest_paths_and_private_headers(): void
    {
        foreach ([true, false] as $acceptingRequests) {
            foreach (['en', 'ru', 'uk'] as $locale) {
                $this->configureRequests($locale, $acceptingRequests);
                $response = $this->get('https://rent.example.invalid/'.$locale.'/account/login')->assertOk()
                    ->assertViewIs('website.customer-login')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                    ->assertHeader('Referrer-Policy', 'no-referrer');
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                $this->assertSame(0, substr_count($response->getContent(), 'data-provider='));
                $response->assertDontSee('href="/'.$locale.'/auth/google"', false)->assertDontSee('href="/'.$locale.'/auth/telegram"', false)
                    ->assertSee(__('customer_auth.providers_unavailable', [], $locale))->assertSee('/'.$locale.'/scooters', false)->assertSee('/'.$locale.'/cars', false);
                $guestText = $this->componentText($response->getContent(), 'customer-guest-path');
                $this->assertStringContainsString(__('customer_auth.'.($acceptingRequests ? 'guest_heading' : 'guest_browse_heading'), [], $locale), $guestText);
                $this->assertStringContainsString(__('customer_auth.'.($acceptingRequests ? 'guest_body' : 'guest_browse_body'), [], $locale), $guestText);
                $this->assertStringNotContainsString(__('customer_auth.'.($acceptingRequests ? 'guest_browse_body' : 'guest_body'), [], $locale), $guestText);
            }
        }
        Http::assertNothingSent();
    }

    public function test_booking_copy_uses_actual_admission_state_and_preserves_account_or_login_links_in_every_locale(): void
    {
        config(['customer_auth.bot.enabled' => true, 'customer_auth.bot.username' => 'synthetic_bot']);
        $vehicle = Vehicle::factory()->create(['category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        foreach ([true, false] as $acceptingRequests) {
            foreach (['en', 'ru', 'uk'] as $locale) {
                $this->configureRequests($locale, $acceptingRequests);
                $response = $this->get('https://rent.example.invalid/'.$locale.'/book/'.$vehicle->id)->assertOk();
                $response->assertViewHas('website', fn ($website) => $website['accepting_requests'] === $acceptingRequests)
                    ->assertSee('href="/'.$locale.'/account/login?return_to='.rawurlencode('/'.$locale.'/book/'.$vehicle->id).'"', false);
                $accessText = $this->componentText($response->getContent(), 'customer-access-note');
                $this->assertStringContainsString(__('customer_auth.'.($acceptingRequests ? 'booking_guest_allowed' : 'booking_guest_browse'), [], $locale), $accessText);
                $this->assertStringNotContainsString(__('customer_auth.'.($acceptingRequests ? 'booking_guest_browse' : 'booking_guest_allowed'), [], $locale), $accessText);
                if ($acceptingRequests) {
                    $response->assertSee('data-booking-form', false);
                } else {
                    $response->assertSee(__('website.requests_closed', [], $locale))->assertDontSee('data-booking-form', false);
                }
                $html = view('website.partials.customer-access', ['locale' => $locale, 'website' => [
                    'accepting_requests' => $acceptingRequests, 'customer_auth' => ['enabled' => true, 'authenticated' => true,
                        'account_url' => '/'.$locale.'/account', 'login_url' => '/'.$locale.'/account/login'],
                ]])->render();
                $this->assertStringContainsString(__('customer_auth.'.($acceptingRequests ? 'booking_account_linked' : 'booking_account_available'), [], $locale), $html);
                $this->assertStringNotContainsString(__('customer_auth.'.($acceptingRequests ? 'booking_account_available' : 'booking_account_linked'), [], $locale), $html);
                $this->assertStringContainsString('href="/'.$locale.'/account"', $html);
            }
        }
        Http::assertNothingSent();
    }

    public function test_missing_policy_uses_closed_copy_even_when_the_request_switch_is_enabled(): void
    {
        config(['customer_auth.bot.enabled' => true, 'customer_auth.bot.username' => 'synthetic_bot']);
        $vehicle = Vehicle::factory()->create(['category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        foreach (['en', 'ru', 'uk'] as $locale) {
            $this->configureRequests($locale, true);
            config(['website.policies.privacy.'.$locale => null]);
            $login = $this->get('https://rent.example.invalid/'.$locale.'/account/login')->assertOk()
                ->assertViewHas('website', fn ($website) => $website['accepting_requests'] === false);
            $guestText = $this->componentText($login->getContent(), 'customer-guest-path');
            $this->assertStringContainsString(__('customer_auth.guest_browse_body', [], $locale), $guestText);
            $this->assertStringNotContainsString(__('customer_auth.guest_body', [], $locale), $guestText);
            $booking = $this->get('https://rent.example.invalid/'.$locale.'/book/'.$vehicle->id)->assertOk()
                ->assertSee(__('website.requests_closed', [], $locale))
                ->assertDontSee('data-booking-form', false);
            $accessText = $this->componentText($booking->getContent(), 'customer-access-note');
            $this->assertStringContainsString(__('customer_auth.booking_guest_browse', [], $locale), $accessText);
            $this->assertStringNotContainsString(__('customer_auth.booking_guest_allowed', [], $locale), $accessText);
        }
        Http::assertNothingSent();
    }

    public function test_login_error_is_generic_and_provider_button_is_official_asset_not_a_fake_logo(): void
    {
        $html = view('website.customer-login', [...$this->globals(), 'account' => null, 'providers' => $this->providers(), 'authError' => 'RAW-PROVIDER-DETAILS <script>'])->render();
        $this->assertStringContainsString(__('customer_auth.failed', [], 'en'), $html);
        $this->assertStringNotContainsString('RAW-PROVIDER-DETAILS', $html);
        $this->assertStringContainsString('src="/website/auth/google-g.png"', $html);
        $this->assertStringContainsString('href="/en/auth/google"', $html);
        $this->assertStringContainsString('href="/en/auth/telegram"', $html);
        $this->assertStringNotContainsString('<svg', $html);
    }

    public function test_account_renders_only_supplied_request_dto_and_explicit_csrf_post_actions(): void
    {
        $account = ['profile' => ['name' => 'Synthetic <script>profile</script>', 'providers' => ['google'], 'verified_phone' => null],
            'requests' => [['reference' => '11111111-1111-4111-8111-111111111111', 'status' => 'pending', 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-08', 'pickup_time' => '12:00', 'return_time' => '12:00',
                'vehicle' => ['name' => 'Vehicle <script>fixture</script>', 'type' => 'scooter'], 'price' => ['final_total' => 3000, 'currency' => 'THB'], 'status_url' => '/en/requests/11111111-1111-4111-8111-111111111111']],
            'pagination' => ['page' => 1, 'has_more' => true]];
        $html = view('website.customer-account', [...$this->globals(), 'providers' => $this->providers(), 'account' => $account])->render();
        $this->assertStringContainsString('Synthetic &lt;script&gt;profile&lt;/script&gt;', $html);
        $this->assertStringContainsString('Vehicle &lt;script&gt;fixture&lt;/script&gt;', $html);
        $this->assertStringContainsString('3,000 THB', $html);
        $this->assertStringContainsString('method="post" action="/en/account/logout"', $html);
        $this->assertStringContainsString('method="post" action="/en/account/sessions/revoke"', $html);
        $this->assertStringContainsString('method="post" action="/en/account/link/telegram"', $html);
        $this->assertStringNotContainsString('method="post" action="/en/account/link/google"', $html);
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'name="_token"'));
        $this->assertStringContainsString('/en/account?page=2', $html);
        $this->assertStringNotContainsString('admin_note', $html);
        $this->assertStringNotContainsString('contact_snapshot', $html);
    }

    public function test_claim_control_requires_server_eligibility_and_never_appears_from_reference_alone(): void
    {
        foreach ([true, false] as $acceptingRequests) {
            foreach (['en', 'ru', 'uk'] as $locale) {
                $globals = $this->globals();
                $globals['locale'] = $locale;
                $globals['website']['accepting_requests'] = $acceptingRequests;
                $globals['t'] = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
                $hidden = view('website.partials.customer-claim', [...$globals, 'booking' => ['reference' => '11111111-1111-4111-8111-111111111111']])->render();
                $this->assertStringNotContainsString('<form', $hidden);
                $allowed = view('website.partials.customer-claim', [...$globals, 'booking' => ['can_claim' => true, 'claim_url' => '/en/account/claim/11111111-1111-4111-8111-111111111111']])->render();
                $this->assertStringContainsString('method="post" action="/en/account/claim/', $allowed);
                $this->assertStringContainsString('name="_token"', $allowed);
                $this->assertStringContainsString(__('customer_auth.claim_request', [], $locale), $allowed);
            }
        }
    }

    private function configureRequests(string $locale, bool $acceptingRequests): void
    {
        config(['website.accepting_requests' => $acceptingRequests, 'website.terms_version' => 'TEST-1',
            'website.policies.terms.'.$locale => 'Synthetic terms', 'website.policies.privacy.'.$locale => 'Synthetic privacy']);
    }

    private function componentText(string $html, string $class): string
    {
        // Translation dictionaries also contain the alternate copy. Inspect the
        // rendered component rather than matching strings inside JSON scripts.
        $document = new \DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $nodes = (new \DOMXPath($document))->query('//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]');
        $this->assertSame(1, $nodes->length);

        return $nodes->item(0)->textContent;
    }

    /** @return list<array<string,mixed>> */
    private function providers(): array
    {
        return array_map(fn ($id) => ['id' => $id, 'enabled' => true, 'start_url' => '/en/auth/'.$id, 'link_url' => '/en/account/link/'.$id], ['google', 'telegram']);
    }

    /** @return array<string,mixed> */
    private function globals(): array
    {
        return ['locale' => 'en', 'errors' => new ViewErrorBag,
            'website' => ['name' => 'Synthetic Drive', 'demo' => false, 'contacts' => [], 'business' => [], 'customer_auth' => ['enabled' => false]],
            'navigation' => ['home' => '/en', 'scooters' => '/en/scooters', 'cars' => '/en/cars', 'contact' => '/en/policies/contact', 'terms' => '/en/policies/terms', 'privacy' => '/en/policies/privacy'],
            'languages' => array_map(fn ($locale) => ['locale' => $locale, 'url' => '/'.$locale.'/account/login'], ['en', 'ru', 'uk']),
            'seo' => ['title' => 'Synthetic UI', 'description' => 'Synthetic UI', 'canonical' => 'https://rent.example.invalid/en/account', 'robots' => 'noindex, nofollow', 'hreflang' => [], 'og_image' => null, 'json_ld' => []],
            'accountLinks' => ['login' => '/en/account/login', 'account' => '/en/account', 'logout' => '/en/account/logout', 'revoke' => '/en/account/sessions/revoke']];
    }
}
