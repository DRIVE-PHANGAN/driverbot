<?php

namespace Tests\Feature;

use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Domain\Website\VerifiedWebsiteReviews;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/** Isolated permit ledger only: no restored database, provider calls or email sends. */
class WebsiteReviewBudgetScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->runningUnitTests());
        $this->assertFalse(app()->configurationIsCached());
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null]);
        DB::purge('sqlite');
        $migration = require database_path('migrations/2026_11_19_000003_create_website_review_permits.php');
        $migration->up();
        $website = require getenv('REVIEWS_BUDGET_CONFIG_UNDER_TEST') ?: config_path('website.php');
        $this->assertArrayHasKey('budget_scope', $website['places_reviews']);
        config(['website' => $website, 'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'app.url' => 'https://admin.drive.test', 'website.enabled' => true,
            'website.url' => 'https://drive.test', 'website.domain' => 'drive.test',
            'website.preview.enabled' => false, 'website.demo' => false, 'website.block_outbound' => false,
            'website.places_reviews.enabled' => true, 'website.places_reviews.cards_enabled' => true,
            'website.places_reviews.budget_scope' => null,
            'website.places_reviews.browser_key' => 'AIza'.str_repeat('a', 35),
            'website.places_reviews.place_id' => 'synthetic_place_id']);
        $this->travelTo(CarbonImmutable::parse('2026-12-03T10:00:00Z'));
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        parent::tearDown();
    }

    public function test_non_preview_test_scope_allows_email_auth_and_retains_test_cap_without_touching_production(): void
    {
        config(['website.places_reviews.budget_scope' => 'test', 'customer_auth.enabled' => true,
            'customer_auth.email.enabled' => true, 'customer_auth.email.delivery_ready' => true,
            'mail.default' => 'synthetic_smtp', 'mail.mailers.synthetic_smtp' => ['transport' => 'smtp', 'host' => 'mail.example.invalid']]);
        $auth = app(CustomerEmailAuth::class);
        $this->assertTrue($auth->enabled());
        $auth->assertAvailable(Request::create('https://drive.test/en/login', 'GET'));
        $this->seedLedger('production', 42);
        $this->seedLedger('test', 3);
        $production = DB::table('website_review_permits')->where('scope', 'production')->first();
        for ($i = 0; $i < 2; $i++) {
            $this->permit($this->pageToken())->assertExactJson(['allowed' => true]);
        }
        $this->permit($this->pageToken())->assertExactJson(['allowed' => false, 'reason' => 'monthly_limit']);
        $this->assertSame(5, DB::table('website_review_permits')->where('scope', 'test')->value('used'));
        $this->assertEquals($production, DB::table('website_review_permits')->where('scope', 'production')->first());
        $this->assertDatabaseCount('website_review_permits', 2);
    }

    public function test_invalid_scope_values_deny_widget_and_permits_without_consuming_any_ledger(): void
    {
        $token = $this->pageToken();
        $this->seedLedger('production', 1);
        $this->seedLedger('test', 1);
        $before = DB::table('website_review_permits')->orderBy('scope')->get();
        foreach (['', 'staging', 'TEST', false, true, 0, [], ['test']] as $invalid) {
            config(['website.places_reviews.budget_scope' => $invalid]);
            $this->assertNull(app(VerifiedWebsiteReviews::class)->browserWidgetConfiguration($this->homeRequest()));
            $this->permit($token)->assertExactJson(['allowed' => false, 'reason' => 'unavailable']);
        }
        $this->assertEquals($before, DB::table('website_review_permits')->orderBy('scope')->get());
    }

    public function test_null_scope_preserves_preview_fallback_to_five(): void
    {
        config(['website.preview.enabled' => true]);
        for ($i = 0; $i < 5; $i++) {
            $this->permit($this->pageToken())->assertExactJson(['allowed' => true]);
        }
        $this->permit($this->pageToken())->assertExactJson(['allowed' => false, 'reason' => 'monthly_limit']);
        $this->assertDatabaseHas('website_review_permits', ['scope' => 'test', 'used' => 5]);
        $this->assertDatabaseCount('website_review_permits', 1);
    }

    public function test_null_scope_preserves_non_preview_production_cap(): void
    {
        $this->assertProductionCap();
    }

    public function test_explicit_non_preview_production_scope_uses_production_cap(): void
    {
        config(['website.places_reviews.budget_scope' => 'production']);
        $this->assertProductionCap();
    }

    public function test_preview_cannot_expand_budget_to_explicit_production_scope(): void
    {
        config(['website.preview.enabled' => true, 'website.places_reviews.budget_scope' => 'test']);
        $token = $this->pageToken();
        config(['website.places_reviews.budget_scope' => 'production']);
        $this->assertNull(app(VerifiedWebsiteReviews::class)->browserWidgetConfiguration($this->homeRequest()));
        $this->permit($token)->assertExactJson(['allowed' => false, 'reason' => 'unavailable']);
        $this->assertDatabaseCount('website_review_permits', 0);
    }

    private function assertProductionCap(): void
    {
        $this->seedLedger('production', 894);
        $this->permit($this->pageToken())->assertExactJson(['allowed' => true]);
        $this->permit($this->pageToken())->assertExactJson(['allowed' => false, 'reason' => 'monthly_limit']);
        $this->assertDatabaseHas('website_review_permits', ['scope' => 'production', 'used' => 895]);
        $this->assertDatabaseCount('website_review_permits', 1);
    }

    private function seedLedger(string $scope, int $used): void
    {
        DB::table('website_review_permits')->insert(['scope' => $scope, 'period' => '2026-12', 'used' => $used,
            'nonce_hashes' => json_encode(array_map(fn ($i) => hash('sha256', $scope.'-fixture-'.$i), range(1, $used))),
            'updated_at' => now()]);
    }

    private function homeRequest(): Request
    {
        $request = Request::create('https://drive.test/en', 'GET');
        $route = new Route('GET', '{locale}', []);
        $route->name('website.home')->bind($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    private function pageToken(): string
    {
        $configuration = app(VerifiedWebsiteReviews::class)->browserWidgetConfiguration($this->homeRequest());
        $this->assertIsArray($configuration);

        return $configuration['page_token'];
    }

    private function permit(string $token): TestResponse
    {
        $request = Request::create('https://drive.test/en/reviews/permit', 'POST', ['mode' => 'auto', 'page_token' => $token],
            server: ['HTTP_ORIGIN' => 'https://drive.test', 'HTTP_REFERER' => 'https://drive.test/en']);
        $route = new Route('POST', '{locale}/reviews/permit', []);
        $route->name('website.reviews.permit')->bind($request);
        $request->setRouteResolver(fn () => $route);

        return TestResponse::fromBaseResponse(app(VerifiedWebsiteReviews::class)->permit($request));
    }
}
