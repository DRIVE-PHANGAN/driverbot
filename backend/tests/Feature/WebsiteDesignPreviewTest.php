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
            ->assertSee('/en/design-preview/exit', false)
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

    public function test_admin_design_page_offers_the_hidden_preview_and_framed_pages(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->get(route('website-design.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('designEnabled', false)
                ->where('hiddenPreviewHours', WebsiteDesignPreview::HOURS)
                ->where('hiddenPreviewUrl', fn ($url) => str_starts_with((string) $url, 'http://localhost/en/design-preview?'))
                ->where('previewPages.scooters', fn ($url) => str_contains((string) $url, 'frame=1') && str_contains((string) $url, 'signature=')));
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
