<?php

namespace Tests\Feature;

use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Website\WebsiteDesignPreview;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class WebsiteDesignPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'app.url' => 'http://localhost',
            'website.enabled' => true, 'website.url' => 'http://localhost', 'website.domain' => null,
            'website.demo' => false, 'website.indexable' => true, 'website.design' => 'classic',
            'website.accepting_requests' => true, 'website.policy_mode' => 'terms-only',
            'website.terms_version' => '2026-11-19', 'website.rental_terms_release' => '2026-11-19',
            'website.policies' => [],
        ]);
        $this->seed();
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
        $vehicle = Vehicle::factory()->create([
            'name' => 'Preview scooter', 'type' => 'scooter', 'category_id' => null, 'brand' => 'Honda', 'model' => 'PCX',
            'is_active' => true, 'is_visible_for_booking' => true,
        ]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create([
                    'pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(),
                    'anchor_days' => $tier->anchorDays(), 'package_total' => 300 * $tier->anchorDays(),
                    'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true,
                ]);
            }
        }
    }

    /** Relative part of the signed entry link, as the admin page hands it out. */
    private function entry(string $path = '/en', bool $frame = false): string
    {
        $link = (string) WebsiteDesignPreview::link('en', $path, $frame);
        $this->assertStringStartsWith('http://localhost/en/design-preview?', $link);

        return substr($link, strlen('http://localhost'));
    }

    protected function withPreview(): static
    {
        return $this->withCookie(WebsiteDesignPreview::COOKIE, (string) (time() + 3600));
    }

    public function test_server_default_keeps_the_classic_look_for_visitors(): void
    {
        $config = (string) file_get_contents(config_path('website.php'));
        $this->assertStringContainsString("'design' => env('WEBSITE_DESIGN') === 'v2' ? 'v2' : 'classic',", $config);

        $this->get('/en')->assertOk()
            ->assertDontSee('data-design="v2"', false)
            ->assertDontSee('data-design-preview-bar', false);
    }

    public function test_signed_link_switches_only_this_browser_to_the_new_design(): void
    {
        $start = $this->get($this->entry('/en/scooters'));
        $start->assertRedirect('/en/scooters')->assertCookie(WebsiteDesignPreview::COOKIE)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $start->headers->get('Cache-Control'));

        $page = $this->withPreview()->get('/en/scooters');
        $page->assertOk()->assertSee('data-design="v2"', false)
            ->assertSee('data-design-preview-bar', false)
            ->assertSee('http://localhost/settings/website-design/preview-exit?locale=en', false)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));

        // Each PHP request starts from the server config; a visitor without the cookie gets classic.
        config(['website.design' => 'classic']);
        $this->defaultCookies = [];
        $this->get('/en/scooters')->assertOk()->assertDontSee('data-design="v2"', false);
    }

    public function test_entry_link_must_be_signed_fresh_and_cannot_redirect_away(): void
    {
        $this->get('/en/design-preview?to=/en')->assertForbidden();
        $this->get('/en/design-preview?to=/en&expires=1&signature=abc')->assertForbidden();

        $tampered = (string) preg_replace('~([?&]to=)[^&]+~', '$1%2Fen%2Fcars', $this->entry('/en'));
        $this->assertStringContainsString('cars', $tampered);
        $this->get($tampered)->assertForbidden();

        $outside = URL::temporarySignedRoute('website.design-preview', now()->addMinutes(5), ['locale' => 'en', 'to' => 'https://evil.example/x'], absolute: false);
        $this->get($outside)->assertRedirect('/en');

        $stale = $this->entry();
        $this->travel(3)->hours();
        $this->get($stale)->assertForbidden();
    }

    public function test_expired_or_forged_cookie_is_ignored(): void
    {
        $this->withCookie(WebsiteDesignPreview::COOKIE, (string) (time() - 5))->get('/en')->assertDontSee('data-design="v2"', false);
        $this->withCookie(WebsiteDesignPreview::COOKIE, (string) (time() + 86400 * 30))->get('/en')->assertDontSee('data-design="v2"', false);
        $this->withCookie(WebsiteDesignPreview::COOKIE, 'yes')->get('/en')->assertDontSee('data-design="v2"', false);
    }

    public function test_exit_link_forgets_the_preview(): void
    {
        $exit = $this->withPreview()->get('/en/design-preview/exit');
        $exit->assertRedirect('/en');
        $cookie = collect($exit->headers->getCookies())->first(fn ($c) => $c->getName() === WebsiteDesignPreview::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());
    }

    public function test_frame_link_lands_on_the_framed_read_only_page(): void
    {
        $this->get($this->entry('/en/policies/terms', frame: true))->assertRedirect('/en/policies/terms?design-preview=1');
    }

    public function test_no_hidden_preview_once_the_new_design_is_on_for_everyone(): void
    {
        $entry = $this->entry();
        config(['website.design' => 'v2']);

        $this->assertNull(WebsiteDesignPreview::link('en'));
        $this->get($entry)->assertNotFound();
    }

    public function test_admin_design_page_sets_the_preview_cookie_and_uses_plain_website_addresses(): void
    {
        $owner = User::factory()->create();

        $response = $this->actingAs($owner)->get(route('website-design.edit'))->assertOk()
            ->assertCookie(WebsiteDesignPreview::COOKIE)
            ->assertInertia(fn ($page) => $page
                ->where('designEnabled', false)
                ->where('hiddenPreviewHours', WebsiteDesignPreview::HOURS)
                ->where('hiddenPreviewUrl', 'http://localhost/en')
                ->where('previewPages.scooters', 'http://localhost/en/scooters?design-preview=1')
                ->where('previewPages.home', 'http://localhost/en?design-preview=1'));
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === WebsiteDesignPreview::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertNull($cookie->getDomain(), 'one host: host-only cookie');
    }

    public function test_admin_subdomain_shares_the_preview_cookie_with_the_website(): void
    {
        config(['app.url' => 'https://admin.drivephangan.com', 'website.url' => 'https://drivephangan.com']);

        $this->assertTrue(WebsiteDesignPreview::adminSetsCookie());
        $this->assertSame('drivephangan.com', WebsiteDesignPreview::cookieDomain());
        $this->assertSame('drivephangan.com', WebsiteDesignPreview::cookie()->getDomain());
        $this->assertSame('drivephangan.com', WebsiteDesignPreview::forget()->getDomain());
        $this->assertSame('https://admin.drivephangan.com/settings/website-design/preview-exit?locale=ru', WebsiteDesignPreview::exitUrl('ru'));
        $this->assertSame('https://drivephangan.com/en/cars?design-preview=1', WebsiteDesignPreview::directUrl('/en/cars?design-preview=1'));

        // A look-alike host is not a subdomain and keeps the signed-link fallback.
        config(['app.url' => 'https://evil-drivephangan.com']);
        $this->assertFalse(WebsiteDesignPreview::adminSetsCookie());
        $this->assertNull(WebsiteDesignPreview::cookieDomain());
        $this->assertSame('/en/design-preview/exit', WebsiteDesignPreview::exitUrl('en'));
    }

    public function test_unrelated_admin_host_keeps_the_signed_frame_links(): void
    {
        config(['app.url' => 'https://panel.example.test']);
        $owner = User::factory()->create();

        $this->actingAs($owner)->get(route('website-design.edit'))->assertOk()
            ->assertCookieMissing(WebsiteDesignPreview::COOKIE)
            ->assertInertia(fn ($page) => $page
                ->where('hiddenPreviewUrl', fn ($url) => str_starts_with((string) $url, 'http://localhost/en/design-preview?'))
                ->where('previewPages.scooters', fn ($url) => str_contains((string) $url, 'frame=1') && str_contains((string) $url, 'signature=')));
    }

    public function test_preview_cookie_lets_the_admin_frame_the_page_while_visitors_cannot(): void
    {
        config(['app.url' => 'https://admin.example.test', 'security.csp.enabled' => true]);

        $framed = $this->withPreview()->get('/en/scooters?design-preview=1')->assertOk()->assertSee('data-design="v2"', false);
        $this->assertStringContainsString("frame-ancestors 'self' https://admin.example.test", (string) $framed->headers->get('Content-Security-Policy'));

        // Each PHP request starts from the server config; a visitor without the cookie gets classic.
        config(['website.design' => 'classic']);
        $this->defaultCookies = [];
        $visitor = $this->get('/en/scooters?design-preview=1')->assertOk()->assertDontSee('data-design="v2"', false);
        $this->assertStringNotContainsString('admin.example.test', (string) $visitor->headers->get('Content-Security-Policy'));
    }

    public function test_admin_exit_route_forgets_the_preview_and_returns_to_the_site(): void
    {
        $owner = User::factory()->create();

        $exit = $this->actingAs($owner)->get(route('website-design.preview-exit', ['locale' => 'ru']));
        $exit->assertRedirect('http://localhost/ru');
        $cookie = collect($exit->headers->getCookies())->first(fn ($c) => $c->getName() === WebsiteDesignPreview::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isCleared());

        $this->actingAs($owner)->get(route('website-design.preview-exit', ['locale' => 'https://evil.example']))
            ->assertRedirect('http://localhost/en');
    }

    public function test_key_customer_pages_work_in_the_new_design(): void
    {
        $catalog = $this->withPreview()->get('/en/scooters')->assertOk()->assertSee('data-design="v2"', false)->getContent();
        $this->assertSame(1, preg_match('~/en/vehicles/([0-9]+)-[a-z0-9-]+~', (string) $catalog, $vehicle), 'catalog lists a vehicle');

        $pages = [
            '/en', '/ru', '/uk', '/en/cars', '/en/how-it-works', '/en/island-guide',
            '/en/policies/terms', '/en/policies/contact',
            $vehicle[0], '/en/book/'.$vehicle[1],
        ];
        foreach ($pages as $path) {
            $response = $this->withPreview()->get($path);
            $this->assertSame(200, $response->status(), $path);
            $response->assertSee('data-design="v2"', false)->assertSee('v2-ftr', false);
        }

        $quote = $this->withPreview()->getJson('/en/vehicles/'.$vehicle[1].'/quote?starts_on='.now()->addDays(10)->toDateString().'&ends_on='.now()->addDays(13)->toDateString());
        $this->assertSame(200, $quote->status(), 'quote: '.$quote->getContent());
    }
}
