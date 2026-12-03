<?php

namespace Tests\Feature;

use App\Domain\Website\Content\PublishedWebsiteDocuments;
use App\Domain\Website\Content\VehicleWebsiteProfileService;
use App\Domain\Website\Content\WebsiteDocumentService;
use App\Domain\Website\Content\WebsitePageSchema;
use App\Domain\Website\Content\WebsiteSettingsSchema;
use App\Domain\Website\PublicCatalog;
use App\Domain\Website\WebsitePreviewGuard;
use App\Models\Category;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WebsitePage;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteDesignCompletionTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        config(['website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.demo' => false, 'website.preview.enabled' => false, 'website.cms.enabled' => false,
            'customer_auth.enabled' => false, 'business.manager_telegram' => null, 'website.verified_reviews' => null]);
        $this->vehicle = Vehicle::factory()->create(['name' => 'Synthetic public car', 'type' => 'car', 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
    }

    #[DataProvider('pageMatrix')]
    public function test_all_seven_page_families_have_real_localized_routes_navigation_and_seo(string $locale, string $family): void
    {
        $tail = match ($family) {
            'home' => '', 'contact' => '/policies/contact', 'vehicle' => '/vehicles/'.app(PublicCatalog::class)->slug($this->vehicle), default => '/'.$family,
        };
        $response = $this->get('/'.$locale.$tail)->assertOk();
        $response->assertViewHas('locale', $locale)->assertViewHas('navigation', function (array $navigation) use ($locale): bool {
            foreach (['home', 'cars', 'scooters', 'how-it-works', 'island-guide', 'contact'] as $key) {
                if (! isset($navigation[$key]) || ! str_contains($navigation[$key], '/'.$locale)) {
                    return false;
                }
            }

            return str_ends_with($navigation['how-it-works'], '/how-it-works') && str_ends_with($navigation['island-guide'], '/island-guide');
        })->assertViewHas('seo', fn (array $seo): bool => $seo['canonical'] === 'https://rent.example.invalid/'.$locale.$tail
            && count($seo['hreflang']) === 3 && ! str_contains($seo['title'], 'website.meta.'));
        $response->assertSee('/'.$locale.'/how-it-works', false)->assertSee('/'.$locale.'/island-guide', false);
        Http::assertNothingSent();
    }

    public static function pageMatrix(): iterable
    {
        foreach (['en', 'ru', 'uk'] as $locale) {
            foreach (['home', 'scooters', 'cars', 'how-it-works', 'island-guide', 'contact', 'vehicle'] as $family) {
                yield $locale.' '.$family => [$locale, $family];
            }
        }
    }

    public function test_sitemap_adds_information_and_compatible_contact_routes_only_when_indexing_is_approved(): void
    {
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('/how-it-works');
        $this->app->instance('env', 'production');
        config(['website.indexable' => true]);
        $response = $this->get('/sitemap.xml')->assertOk();
        foreach (['en', 'ru', 'uk'] as $locale) {
            foreach (['how-it-works', 'island-guide', 'policies/contact'] as $page) {
                $response->assertSee('https://rent.example.invalid/'.$locale.'/'.$page, false);
            }
        }
        $response->assertDontSee('/prepare')->assertDontSee('/account');
    }

    public function test_related_vehicles_are_real_eligible_same_type_bounded_and_exclude_current(): void
    {
        $eligible = Vehicle::factory()->count(6)->create(['type' => 'car', 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        Vehicle::factory()->create(['type' => 'scooter', 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        Vehicle::factory()->create(['type' => 'car', 'category_id' => null, 'is_active' => false, 'is_visible_for_booking' => true]);
        Vehicle::factory()->create(['type' => 'car', 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => false]);
        $this->get('/en/vehicles/'.app(PublicCatalog::class)->slug($this->vehicle))->assertOk()
            ->assertViewHas('relatedVehicles', fn (array $rows): bool => count($rows) === 4
                && array_column($rows, 'id') === $eligible->take(4)->pluck('id')->all()
                && array_unique(array_column($rows, 'type')) === ['car']);
    }

    public function test_island_guide_category_links_match_actual_eligible_scooter_catalog_categories(): void
    {
        $second = Category::factory()->create(['name' => 'Synthetic Comfort', 'vehicle_type' => 'scooter', 'sort_order' => 20]);
        $first = Category::factory()->create(['name' => 'Synthetic Small', 'vehicle_type' => 'scooter', 'sort_order' => 10]);
        $empty = Category::factory()->create(['name' => 'No public scooters', 'vehicle_type' => 'scooter']);
        $inactive = Category::factory()->create(['is_active' => false, 'vehicle_type' => 'scooter']);
        $carOnly = Category::factory()->create(['vehicle_type' => 'car']);
        $base = ['type' => 'scooter', 'is_active' => true, 'is_visible_for_booking' => true, 'archived_at' => null];
        foreach ([$second, $first] as $category) {
            Vehicle::factory()->create([...$base, 'category_id' => $category->id]);
        }
        Vehicle::factory()->create([...$base, 'category_id' => $inactive->id]);
        Vehicle::factory()->create([...$base, 'category_id' => $carOnly->id]);
        Vehicle::factory()->create([...$base, 'category_id' => $empty->id, 'is_visible_for_booking' => false]);
        Vehicle::factory()->create([...$base, 'category_id' => $empty->id, 'is_active' => false]);
        Vehicle::factory()->create([...$base, 'category_id' => $empty->id, 'archived_at' => now()]);
        Vehicle::factory()->create([...$base, 'category_id' => $empty->id, 'type' => 'car']);
        Vehicle::factory()->create([...$base, 'category_id' => null]);
        $expected = $this->get('/ru/scooters')->assertOk()->viewData('categoryOptions');
        $response = $this->get('/ru/island-guide')->assertOk();
        $rows = $response->viewData('guideCategories');
        $this->assertSame([$first->id, $second->id], array_column($rows, 'id'));
        $this->assertSame($expected, array_map(fn (array $row): array => array_diff_key($row, ['url' => true]), $rows));
        foreach ($rows as $row) {
            $this->assertSame('http://localhost/ru/scooters?category_id='.$row['id'], $row['url']);
            $this->get($row['url'])->assertOk()->assertViewHas('filters', fn ($filters) => (int) $filters['category_id'] === $row['id']);
        }
        Vehicle::query()->where('type', 'scooter')->update(['is_visible_for_booking' => false]);
        $this->get('/ru/island-guide')->assertOk()->assertViewHas('guideCategories', []);
        Http::assertNothingSent();
    }

    public function test_new_cms_keys_publish_preview_and_restore_without_rewriting_existing_documents_or_custom_navigation(): void
    {
        config(['website.cms.enabled' => true, 'website.cms.admin_enabled' => true, 'app.url' => 'http://localhost']);
        $admin = User::factory()->create();
        $service = app(WebsiteDocumentService::class);
        $service->savePageDraft($admin, 'home', $this->content('Existing home'), 0);
        $service->publishPage($admin, 'home', 1);
        $service->saveSettingsDraft($admin, ['navigation' => ['home', 'cars']], 0);
        $service->publishSettings($admin, 1);
        $before = DB::table('website_pages')->where('key', 'home')->first();
        foreach (['how-it-works', 'island-guide'] as $key) {
            $service->savePageDraft($admin, $key, $this->content('Published '.$key), 0);
            $service->publishPage($admin, $key, 1);
            $this->get('/en/'.$key)->assertOk()->assertSee('Published '.$key);
            $service->savePageDraft($admin, $key, $this->content('Unpublished '.$key), 2);
            $this->get('/en/'.$key)->assertOk()->assertDontSee('Unpublished '.$key);
            $this->actingAs($admin)->get('/website/pages/'.$key.'/preview/en')->assertOk()->assertSee('Unpublished '.$key)->assertHeader('Cache-Control', 'no-store, private');
            $service->restorePage($admin, $key, 2, 3);
            $this->assertSame('Published '.$key, WebsitePage::query()->where('key', $key)->firstOrFail()->draft_content['title']['en']);
        }
        $this->assertEquals($before, DB::table('website_pages')->where('key', 'home')->first());
        $this->assertSame(['home', 'cars'], app(PublishedWebsiteDocuments::class)->read('home', 'en')['settings']['navigation']);
        $all = app(WebsiteSettingsSchema::class)->normalize(['navigation' => WebsitePageSchema::KEYS]);
        $this->assertCount(8, $all['navigation']);
        $this->expectException(ValidationException::class);
        app(WebsiteSettingsSchema::class)->normalize(['navigation' => ['home', 'island-guide', 'island-guide']]);
    }

    public function test_single_support_recipient_overrides_projection_only_and_never_falls_back_to_old_cms_telegram(): void
    {
        config(['website.cms.enabled' => true, 'website.contacts.telegram' => 'https://t.me/legacy_config_contact']);
        $admin = User::factory()->create();
        $service = app(WebsiteDocumentService::class);
        $service->saveSettingsDraft($admin, ['navigation' => ['home'], 'contacts' => ['telegram' => 'https://t.me/legacy_cms_contact', 'email' => 'mailto:team@example.invalid']], 0);
        $service->publishSettings($admin, 1);
        $before = DB::table('website_site_settings')->first();
        config(['business.manager_telegram' => '@current_test_support']);
        $this->get('/en')->assertOk()->assertViewHas('website', fn ($site) => $site['contacts']['telegram'] === 'https://t.me/current_test_support'
            && $site['support']['support_url'] === $site['contacts']['telegram'] && $site['contacts']['email'] === 'mailto:team@example.invalid');
        config(['business.manager_telegram' => 'javascript:invalid']);
        $this->get('/en')->assertOk()->assertViewHas('website', fn ($site) => ! isset($site['contacts']['telegram']) && $site['support']['support_url'] === null)
            ->assertDontSee('legacy_cms_contact')->assertDontSee('legacy_config_contact');
        $this->assertEquals($before, DB::table('website_site_settings')->first());
    }

    public function test_new_routes_retain_feature_host_locale_and_authoring_role_boundaries(): void
    {
        config(['website.enabled' => false]);
        $this->get('/en/how-it-works')->assertNotFound();
        $this->postJson('/en/policies/contact/prepare', ['name' => 'Guest', 'message' => 'Question'])->assertNotFound();
        config(['website.enabled' => true]);
        $this->get('/fr/how-it-works')->assertNotFound();
        $this->get('/en/island-guide/extra')->assertNotFound();
        config(['website.domain' => 'localhost']);
        $this->assertContains($this->get('http://wrong.example.invalid/en/island-guide')->status(), [400, 404]);
        config(['website.domain' => null, 'website.cms.admin_enabled' => true, 'app.url' => 'http://localhost']);
        $reviewer = User::factory()->create(['role' => 'reviewer']);
        foreach (['how-it-works', 'island-guide'] as $key) {
            $this->actingAs($reviewer)->get('http://localhost/website/pages/'.$key.'/preview/en')->assertForbidden();
            $this->postJson('http://localhost/website/pages/'.$key.'/draft', ['expected_revision' => 0, 'content' => $this->content('Rejected')])->assertForbidden();
        }
        $this->assertSame(0, WebsitePage::query()->count());
    }

    public function test_public_preview_accepts_new_information_routes_and_only_the_explicit_contact_post(): void
    {
        config(['website.preview.enabled' => true, 'website.preview.host' => 'localhost', 'website.preview.public_access' => true]);
        $guard = Mockery::mock(WebsitePreviewGuard::class);
        $guard->shouldReceive('verifyRuntime')->times(3);
        $this->app->instance(WebsitePreviewGuard::class, $guard);
        foreach (['how-it-works', 'island-guide'] as $key) {
            $this->get('/en/'.$key)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }
        $this->postJson('/en/policies/contact/prepare', ['name' => 'Guest', 'message' => 'Question'])->assertOk()->assertJsonPath('data.draft.requires_user_send', true);
        $this->post('/en/island-guide')->assertNotFound();
        $this->post('/en/policies/contact')->assertNotFound();
        $this->delete('/en/policies/contact/prepare')->assertNotFound();
    }

    public function test_exact_legacy_default_navigation_projects_new_pages_without_rewriting_published_settings(): void
    {
        config(['website.cms.enabled' => true]);
        $admin = User::factory()->create();
        $service = app(WebsiteDocumentService::class);
        $service->saveSettingsDraft($admin, [], 0);
        $service->publishSettings($admin, 1);
        $before = DB::table('website_site_settings')->first();
        $this->get('/en')->assertOk()->assertViewHas('website', fn ($site) => $site['navigation_order'] ===
            ['home', 'cars', 'scooters', 'how-it-works', 'island-guide', 'contact', 'terms', 'privacy']);
        $this->assertEquals($before, DB::table('website_site_settings')->first());
    }

    #[DataProvider('detailTitles')]
    public function test_detail_title_highlights_only_known_displacement_and_preserves_custom_or_unrelated_text(string $name, ?int $engine, ?string $cmsTitle, string $expected, ?string $accent): void
    {
        $vehicle = Vehicle::factory()->create(['name' => $name, 'model' => null, 'type' => 'scooter', 'category_id' => null,
            'engine_cc' => $engine, 'is_active' => true, 'is_visible_for_booking' => true]);
        if ($cmsTitle !== null) {
            config(['website.cms.enabled' => true]);
            $admin = User::factory()->create();
            $profiles = app(VehicleWebsiteProfileService::class);
            $profiles->saveDraft($admin, $vehicle, ['title' => ['en' => $cmsTitle]], null, 0);
            $profiles->publish($admin, $vehicle, 1);
        }
        $before = $vehicle->fresh()->getAttributes();
        $response = $this->get('/en/vehicles/'.app(PublicCatalog::class)->slug($vehicle))->assertOk();
        $document = new DOMDocument;
        $prior = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($prior);
        $xpath = new DOMXPath($document);
        $heading = $xpath->query('//div[contains(@class,"vehicle-source-summary")]/h1')->item(0);
        $this->assertNotNull($heading);
        $this->assertSame($expected, preg_replace('/\s+/u', ' ', trim($heading->textContent)));
        $highlight = $xpath->query('.//span[contains(@class,"vehicle-title-engine")]', $heading);
        $this->assertSame($accent === null ? 0 : 1, $highlight->length);
        if ($accent !== null) {
            $this->assertSame($accent, trim($highlight->item(0)->textContent));
        }
        if ($engine !== null) {
            $this->assertSame(1, $xpath->query('//section[@data-source-section="specs"]//dd[normalize-space(.)="'.$engine.' cc"]')->length);
        }
        $this->assertSame($before, $vehicle->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public static function detailTitles(): iterable
    {
        yield 'explicit known cc' => ['PCX 160cc', 160, null, 'PCX 160cc', '160cc'];
        yield 'bare spaced displacement' => ['PCX 160', 160, null, 'PCX 160cc', '160cc'];
        yield 'bare compact displacement' => ['PCX160', 160, null, 'PCX 160cc', '160cc'];
        yield 'default without displacement' => ['Island ride', 160, null, 'Island ride 160cc', '160cc'];
        yield 'unrelated year digits' => ['PCX 2026', 160, null, 'PCX 2026 160cc', '160cc'];
        yield 'nested numeric sequence' => ['Model1160', 160, null, 'Model1160 160cc', '160cc'];
        yield 'custom title without displacement' => ['PCX160', 160, 'Published custom scooter', 'Published custom scooter', null];
        yield 'unknown displacement' => ['PCX160', null, null, 'PCX160', null];
    }

    private function content(string $title): array
    {
        return ['title' => ['en' => $title], 'blocks' => [['id' => (string) Str::uuid(), 'type' => 'text_image',
            'props' => ['heading' => ['en' => $title], 'body' => ['en' => 'Synthetic CMS content retained independently.'], 'image_ref' => null]]]];
    }
}
