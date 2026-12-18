<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteMobileCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(now('Asia/Bangkok')->setDate(2026, 11, 5)->startOfDay());
        config(['website.enabled' => true, 'website.domain' => null, 'website.cms.enabled' => false, 'website.preview.enabled' => false,
            'customer_auth.enabled' => false, 'business.manager_telegram' => null, 'website.verified_reviews' => null]);
    }

    #[DataProvider('catalogs')]
    public function test_responsive_faces_share_eligible_dto_without_duplicate_control_ids_or_calendar_instances(string $catalog, string $type): void
    {
        $vehicles = Vehicle::factory()->count(2)->create(['type' => $type, 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        Vehicle::factory()->create(['type' => $type, 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => false]);
        $response = $this->get('/en/'.$catalog)->assertOk()->assertDontSee('website_pages.catalog.');
        $xpath = $this->xpath($response->getContent());
        $this->assertSame(1, $xpath->query('//form[@data-filter-form]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="starts-on"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="ends-on"]')->length);
        $this->assertSame(2, $xpath->query('//article[@data-vehicle-card]')->length);
        $this->assertSame(2, $xpath->query('//article[@data-mini-vehicle-card]')->length);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            $ids[] = $node->getAttribute('id');
        }
        $this->assertCount(count(array_unique($ids)), $ids, 'Only the original card face may own vehicle calendar IDs.');
        foreach ($vehicles as $vehicle) {
            $this->assertSame(1, $xpath->query('//article[@data-mini-vehicle-card="'.$vehicle->id.'"]')->length);
            $this->assertSame(0, $xpath->query('//article[@data-mini-vehicle-card="'.$vehicle->id.'"]//*[@data-calendar or @data-availability-calendar or @id]')->length);
        }
        $shell = $xpath->query('//details[contains(@class,"catalog-mobile-filter-shell")]')->item(0);
        $this->assertTrue($shell->hasAttribute('open'), 'SSR/no-JS filters remain directly operable.');
        $this->assertFalse($shell->hasAttribute('data-catalog-advanced'), 'Dates stay visible on phones; only More filters collapses.');
        $this->assertTrue($xpath->query('//details[contains(@class,"catalog-advanced")]')->item(0)->hasAttribute('data-catalog-advanced'));
        Http::assertNothingSent();
    }

    #[DataProvider('catalogs')]
    public function test_active_filters_or_restored_errors_stay_open_and_selected_dates_match_both_faces(string $catalog, string $type): void
    {
        Vehicle::factory()->create(['type' => $type, 'brand' => 'Synthetic', 'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        $response = $this->get('/en/'.$catalog.'?brand=Synthetic&starts_on=2026-11-10&ends_on=2026-11-13')->assertOk();
        $xpath = $this->xpath($response->getContent());
        $shell = $xpath->query('//details[contains(@class,"catalog-mobile-filter-shell")]')->item(0);
        $this->assertFalse($shell->hasAttribute('data-catalog-advanced'));
        $this->assertTrue($shell->hasAttribute('open'));
        $this->assertSame(1, $xpath->query('//article[@data-mini-vehicle-card]//*[@data-availability="available"]')->length);
        $this->assertSame('2026-11-10', $xpath->query('//*[@id="starts-on"]')->item(0)->getAttribute('value'));
        $this->assertSame('2026-11-13', $xpath->query('//*[@id="ends-on"]')->item(0)->getAttribute('value'));
        $reset = $xpath->query('//a[contains(@class,"catalog-mobile-reset")]')->item(0)->getAttribute('href');
        $this->assertStringContainsString('starts_on=2026-11-10', $reset);
        $this->assertStringNotContainsString('brand=', $reset);
        $errors = new ViewErrorBag;
        $errors->put('default', new MessageBag(['starts_on' => ['Synthetic date error.']]));
        $this->withSession(['errors' => $errors]);
        $this->app['session']->save();
        $invalid = $this->get('/en/'.$catalog)->assertOk()->assertSee('Synthetic date error.');
        $invalidShell = $this->xpath($invalid->getContent())->query('//details[contains(@class,"catalog-mobile-filter-shell")]')->item(0);
        $this->assertTrue($invalidShell->hasAttribute('open'));
        $this->assertFalse($invalidShell->hasAttribute('data-catalog-advanced'));
    }

    public static function catalogs(): iterable
    {
        yield 'scooters' => ['scooters', 'scooter'];
        yield 'cars' => ['cars', 'car'];
    }

    #[DataProvider('scooterTitles')]
    public function test_mini_scooter_title_uses_the_real_displacement_without_duplicating_model_suffixes(string $model, int $engine, string $expected): void
    {
        $vehicle = Vehicle::factory()->create(['name' => 'Synthetic title fixture', 'model' => $model, 'type' => 'scooter', 'engine_cc' => $engine,
            'category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        $response = $this->get('/en/scooters')->assertOk();
        $title = $this->xpath($response->getContent())->query('//article[@data-mini-vehicle-card="'.$vehicle->id.'"]//h3[contains(@class,"mini-card-title")]')->item(0);
        $this->assertNotNull($title);
        $this->assertSame($expected, trim($title->textContent));
        Http::assertNothingSent();
    }

    public static function scooterTitles(): iterable
    {
        yield 'compact click' => ['CLICK125', 125, 'CLICK125cc'];
        yield 'compact pcx' => ['PCX160', 160, 'PCX160cc'];
        yield 'compact forza' => ['FORZA350', 350, 'FORZA350cc'];
        yield 'existing compact cc' => ['PCX160cc', 160, 'PCX160cc'];
        yield 'unrelated model digits' => ['Model2026', 160, 'Model2026 160cc'];
        yield 'nested numeric displacement' => ['Model1160', 160, 'Model1160 160cc'];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $prior = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($prior);

        return new DOMXPath($document);
    }
}
