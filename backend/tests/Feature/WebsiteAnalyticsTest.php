<?php

namespace Tests\Feature;

use App\Domain\Website\WebsiteAnalytics;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebsiteAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $this->app->instance('env', 'production');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.indexable' => true, 'website.demo' => false, 'website.preview.enabled' => false,
            'website.cms.enabled' => false, 'website.block_outbound' => false,
            'website_analytics.enabled' => true, 'website_analytics.stream_reviewed' => true,
            'website_analytics.measurement_id' => 'G-TEST1234', 'security.csp.enabled' => true,
        ]);
    }

    private function request(string $name = 'website.home', string $uri = 'https://rent.example.invalid/en', array $parameters = []): Request
    {
        $request = Request::create($uri);
        $route = new Route('GET', '{locale}/{catalog?}', ['as' => $name]);
        $route->bind($request);
        foreach (['locale' => 'en', ...$parameters] as $key => $value) {
            $route->setParameter($key, $value);
        }
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    public function test_config_is_disabled_by_default_and_ids_alone_never_enable_it(): void
    {
        $defaults = require config_path('website_analytics.php');
        $this->assertFalse($defaults['enabled']);
        $this->assertFalse($defaults['stream_reviewed']);
        foreach (['website_analytics.enabled', 'website_analytics.stream_reviewed', 'website.enabled', 'website.indexable'] as $flag) {
            config([$flag => false]);
            $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request()), $flag);
            config([$flag => true]);
        }
    }

    public function test_only_safe_public_routes_emit_fixed_metadata_and_no_visitor_consent_claim(): void
    {
        $config = app(WebsiteAnalytics::class)->configuration($this->request('website.vehicle', 'https://rent.example.invalid/en/vehicles/12-SYNTHETIC-NAME'));
        $this->assertSame(['measurement_id' => 'G-TEST1234', 'page_location' => 'https://rent.example.invalid/en/vehicles', 'page_title' => 'Drive Phangan - vehicles'], $config);
        foreach (['website.booking', 'website.booking.store', 'website.status', 'website.customer.account', 'website.customer.login', 'website.customer.callback', 'website.quote', 'website.availability', 'website.sitemap', 'website.robots', 'dashboard', 'website.preview'] as $route) {
            $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request($route)), $route);
        }
        Http::assertNothingSent();
    }

    public function test_preview_demo_outbound_local_invalid_origin_query_and_admin_are_excluded(): void
    {
        foreach (['website.preview.enabled', 'website.demo', 'website.block_outbound'] as $flag) {
            config([$flag => true]);
            $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request()), $flag);
            config([$flag => false]);
        }
        foreach (['GTM-TEST1234', 'G-TEST?token=SECRET', '', null] as $id) {
            config(['website_analytics.measurement_id' => $id]);
            $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request()));
        }
        config(['website_analytics.measurement_id' => 'G-TEST1234']);
        foreach (['http://localhost/en', 'https://evil.invalid/en', 'https://rent.example.invalid/en?name=PRIVATE', 'https://rent.example.invalid/en?code=SECRET'] as $uri) {
            $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request(uri: $uri)), $uri);
        }
        $this->app->instance('env', 'local');
        $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request()));
        $this->app->instance('env', 'production');
        $this->actingAs(new User);
        $this->assertNull(app(WebsiteAnalytics::class)->configuration($this->request()));
    }

    public function test_layout_and_csp_only_expose_adapter_config_on_eligible_public_pages(): void
    {
        $public = $this->get('https://rent.example.invalid/en')->assertOk()->assertSee('data-website-analytics', false);
        $this->assertStringContainsString('https://www.googletagmanager.com', $public->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('https://www.google.com', $public->headers->get('Content-Security-Policy'));
        config(['website_analytics.enabled' => false]);
        $off = $this->get('https://rent.example.invalid/en')->assertOk()->assertDontSee('data-website-analytics', false);
        $this->assertStringNotContainsString('googletagmanager.com', $off->headers->get('Content-Security-Policy'));
        config(['website_analytics.enabled' => true]);
        $query = $this->get('https://rent.example.invalid/en?code=SECRET')->assertOk()->assertDontSee('data-website-analytics', false);
        $this->assertStringNotContainsString('googletagmanager.com', $query->headers->get('Content-Security-Policy'));
        Http::assertNothingSent();
    }
}
