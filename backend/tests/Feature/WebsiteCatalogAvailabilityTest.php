<?php

namespace Tests\Feature;

use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Website\Content\WebsitePageAssembler;
use App\Domain\Website\PublicCatalog;
use App\Models\Category;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class WebsiteCatalogAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    private string $period = 'starts_on=2026-11-10&ends_on=2026-11-13';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 09:00:00', 'Asia/Bangkok'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32)), 'website.enabled' => true,
            'website.url' => 'https://rent.example.invalid', 'website.domain' => null, 'website.demo' => false,
            'website.cms.enabled' => false, 'website.indexable' => false,
            'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => null]);
        $this->seed();
        // Availability scenarios use an explicit three-day owner policy.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
        $this->vehicle = $this->vehicle('Synthetic scooter', ['brand' => 'Honda', 'model' => 'Click', 'sort_order' => 0]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $this->vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                    'package_total' => 300 * $tier->anchorDays(), 'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }
    }

    public function test_selected_dates_show_only_free_vehicles_unless_the_visitor_unticks_it(): void
    {
        $this->block('2026-11-12', '2026-11-14');
        $free = $this->vehicle('Free scooter', ['brand' => 'Honda']);
        $this->get('/en/scooters?'.$this->period)->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 1 && $vehicles->items()[0]['id'] === $free->id)
            ->assertViewHas('filters', fn (array $filters): bool => $filters['only_available'] === true);
        $this->get('/en/scooters?'.$this->period.'&only_available=0')->assertOk()
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 2, 'available' => 1, 'unavailable' => 1])
            ->assertViewHas('vehicles', function ($vehicles) use ($free): bool {
                $cards = collect($vehicles->items())->keyBy('id');
                $this->assertSame('unavailable', $cards[$this->vehicle->id]['availability']['status']);
                $this->assertNull($cards[$this->vehicle->id]['quote']);
                $this->assertSame('available', $cards[$free->id]['availability']['status']);
                $this->assertSame('2026-11-10', $cards[$free->id]['availability']['starts_on']);
                $this->assertSame('Asia/Bangkok', $cards[$free->id]['availability']['timezone']);

                return $vehicles->total() === 2;
            });
        $this->get('/en/scooters?'.$this->period.'&only_available=1')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 1 && $vehicles->items()[0]['id'] === $free->id)
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 2, 'available' => 1, 'unavailable' => 1]);
        $this->get('/en/scooters?only_available=1')->assertOk()
            ->assertViewHas('availabilitySummary', ['checked' => false, 'total' => 2, 'available' => null, 'unavailable' => null])
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 2 && $vehicles->items()[0]['availability']['status'] === 'not_checked');
        $this->getJson('/en/scooters?starts_on=2026-11-10&only_available=1')->assertUnprocessable();
        $this->getJson('/en/scooters?'.$this->period.'&only_available=yes')->assertUnprocessable();
    }

    public function test_inclusive_boundaries_and_nonblocking_rows_agree_with_quote_and_detail(): void
    {
        $this->block('2026-11-12', '2026-11-14', false);
        $quote = $this->getJson('/en/vehicles/'.$this->vehicle->id.'/quote?'.$this->period)->assertOk()->json('data.quote');
        $this->get('/en/scooters?'.$this->period)->assertOk()
            ->assertViewHas('vehicles', function ($vehicles) use ($quote): bool {
                $this->assertEquals($quote, $vehicles->items()[0]['quote']);

                return $vehicles->items()[0]['availability']['status'] === 'available';
            });
        $this->assertSame(900, $quote['final_total']);
        $this->block('2026-11-12', '2026-11-14');
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/quote?'.$this->period)->assertStatus(409);
        $this->get('/en/vehicles/'.app(PublicCatalog::class)->slug($this->vehicle).'?'.$this->period)->assertOk()
            ->assertViewHas('quote', null)->assertViewHas('quoteError', 'vehicle_unavailable')
            ->assertViewHas('vehicle', fn (array $vehicle): bool => $vehicle['availability']['status'] === 'unavailable' && $vehicle['quote'] === null);
        $this->get('/en/scooters?starts_on=2026-11-14&ends_on=2026-11-15')->assertOk()
            ->assertViewHas('availabilitySummary', fn (array $summary): bool => $summary['unavailable'] === 1);
        $this->get('/en/scooters?starts_on=2026-11-15&ends_on=2026-11-16')->assertOk()
            ->assertViewHas('availabilitySummary', fn (array $summary): bool => $summary['available'] === 1);
    }

    public function test_counts_scope_all_filters_before_pagination_and_preserve_allowlisted_queries(): void
    {
        $category = Category::factory()->create(['vehicle_type' => 'scooter', 'is_active' => true]);
        $this->vehicle->update(['category_id' => $category->id]);
        for ($index = 0; $index < 13; $index++) {
            $this->vehicle('Synthetic extra '.$index, ['brand' => 'Honda', 'category_id' => $category->id, 'sort_order' => 10 + $index]);
        }
        $this->block('2026-11-10', '2026-11-12');
        $this->vehicle('Other brand', ['brand' => 'Yamaha']);
        $this->vehicle('Hidden', ['brand' => 'Honda', 'category_id' => $category->id, 'is_visible_for_booking' => false]);
        $this->vehicle('Wrong type', ['type' => 'car', 'brand' => 'Honda', 'category_id' => $category->id]);
        $query = $this->period.'&brand=Honda&category_id='.$category->id.'&q=Synthetic&only_available=1&private_contact=DO-NOT-PROPAGATE';
        $this->get('/en/scooters?'.$query)->assertOk()
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 14, 'available' => 13, 'unavailable' => 1])
            ->assertViewHas('vehicles', function ($vehicles): bool {
                $this->assertSame(13, $vehicles->total());
                $this->assertCount(12, $vehicles->items());
                $this->assertStringContainsString('starts_on=2026-11-10', $vehicles->nextPageUrl());
                $this->assertStringContainsString('only_available=1', $vehicles->nextPageUrl());
                $this->assertStringNotContainsString('DO-NOT-PROPAGATE', $vehicles->nextPageUrl());

                return true;
            })
            ->assertViewHas('languages', fn (array $languages): bool => str_contains($languages[1]['url'], 'only_available=1') && ! str_contains($languages[1]['url'], 'DO-NOT-PROPAGATE'));
        $this->get('/en/scooters?'.$query.'&page=2')->assertOk()
            ->assertViewHas('availabilitySummary', fn (array $summary): bool => $summary['total'] === 14)
            ->assertViewHas('vehicles', fn ($vehicles): bool => count($vehicles->items()) === 1);
        $this->get('/en/vehicles/'.$this->vehicle->id.'-old?'.$this->period.'&private_contact=DO-NOT-PROPAGATE')->assertStatus(301)
            ->assertRedirect(route('website.vehicle', ['locale' => 'en', 'slug' => app(PublicCatalog::class)->slug($this->vehicle), 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13']));
    }

    public function test_card_and_endpoint_use_existing_final_calculator_override_and_season_rules(): void
    {
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = ['high:8' => 3700];
        $this->vehicle->forceFill(['calculation_settings' => $settings])->save();
        $period = RentalPeriod::fromStrings('2027-01-02', '2027-01-10');
        $expected = app(PricingService::class)->quote($this->vehicle, $period);
        $this->assertSame(3700, $expected->finalTotal);
        $query = 'starts_on=2027-01-02&ends_on=2027-01-10';
        $this->get('/en/scooters?'.$query)->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->items()[0]['quote']['final_total'] === $expected->finalTotal);
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/quote?'.$query)->assertOk()
            ->assertJsonPath('data.quote.final_total', $expected->finalTotal);
    }

    public function test_calendar_sorts_merges_clips_and_exposes_only_public_free_busy_ranges(): void
    {
        $this->block('2026-11-18', '2026-11-25');
        $this->block('2026-11-12', '2026-11-14');
        $this->block('2026-11-15', '2026-11-16');
        $this->block('2026-11-01', '2026-11-10');
        $this->block('2026-11-17', '2026-11-17', false);
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/availability?from=2026-11-08&to=2026-11-20')->assertOk()
            ->assertExactJson(['data' => ['from' => '2026-11-08', 'to' => '2026-11-20',
                'busy' => [['starts_on' => '2026-11-08', 'ends_on' => '2026-11-10'], ['starts_on' => '2026-11-12', 'ends_on' => '2026-11-16'], ['starts_on' => '2026-11-18', 'ends_on' => '2026-11-20']],
                'free' => [['starts_on' => '2026-11-11', 'ends_on' => '2026-11-11'], ['starts_on' => '2026-11-17', 'ends_on' => '2026-11-17']],
                'inclusive' => false, 'interval_semantics' => 'half_open', 'timezone' => 'Asia/Bangkok',
                'pickup_time' => '12:00', 'return_time' => '12:00', 'selected_starts_on' => null,
                // Single free days11/17 cannot admit the public minimum3day
                // rental across the following maintenance blocks.
                'day_availability' => array_map(fn (int $day): array => ['date' => sprintf('2026-11-%02d', $day),
                    'state' => in_array($day, [11, 17], true) ? 'free' : 'busy', 'can_start' => false, 'can_end' => null,
                    'start_unavailable_reason' => 'vehicle_unavailable', 'end_unavailable_reason' => 'start_required'], range(8, 20)),
                'season_source' => 'global', 'calendar_revision' => app(PricingCalendarAuthority::class)->snapshot()['revision'],
                'seasons' => array_fill_keys(array_map(fn (int $day): string => sprintf('2026-11-%02d', $day), range(8, 20)), 'middle')]]);
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/availability?from=2026-12-01&to=2026-12-03')->assertOk()
            ->assertJsonPath('data.busy', [])->assertJsonPath('data.free', [['starts_on' => '2026-12-01', 'ends_on' => '2026-12-03']]);
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/availability?from=2026-11-12&to=2026-11-12')->assertOk()->assertJsonPath('data.free', []);
    }

    public function test_calendar_free_windows_respect_bangkok_noon_and_finite_limits(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 05:00:00', 'UTC'));
        $path = '/en/vehicles/'.$this->vehicle->id.'/availability';
        $this->getJson($path.'?from=2026-10-31&to=2026-11-03')->assertOk()
            ->assertJsonPath('data.free', [['starts_on' => '2026-11-02', 'ends_on' => '2026-11-03']]);
        $this->getJson($path.'?from=2026-10-30&to=2026-11-01')->assertOk()->assertJsonPath('data.free', []);
        $this->getJson($path.'?from=2026-11-01&to=2027-11-02')->assertOk();
        $this->getJson($path.'?from=2026-11-01&to=2027-11-03')->assertUnprocessable();
        $this->getJson($path.'?from=2026-11-03&to=2026-11-01')->assertUnprocessable();
        $this->vehicle->update(['is_visible_for_booking' => false]);
        $this->getJson($path.'?from=2026-11-01&to=2026-11-03')->assertNotFound();
    }

    public function test_cms_catalog_uses_same_status_filtering_and_batch_occupancy_reads(): void
    {
        $this->block('2026-11-10', '2026-11-12');
        for ($index = 0; $index < 5; $index++) {
            $this->vehicle('Public extra '.$index);
        }
        $page = ['blocks' => [['type' => 'catalog', 'props' => ['vehicle_type' => 'scooter', 'limit' => 12]]]];
        $dates = ['starts_on' => '2026-11-10', 'ends_on' => '2026-11-12'];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $cards = app(WebsitePageAssembler::class)->catalogs($page, 'en', $dates)['scooter'];
        $occupancyQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'vehicle_occupancies'));
        DB::disableQueryLog();
        $this->assertCount(6, $cards);
        $this->assertCount(1, $occupancyQueries);
        $this->assertSame('unavailable', collect($cards)->keyBy('id')[$this->vehicle->id]['availability']['status']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get('/en/scooters?'.$this->period)->assertOk();
        $occupancyQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'vehicle_occupancies'));
        DB::disableQueryLog();
        // The valid dated catalog reuses its all-candidate price/availability
        // scan for summary and page cards, not one blocker query per card.
        $this->assertCount(1, $occupancyQueries);
        $cards = app(WebsitePageAssembler::class)->catalogs($page, 'en', [...$dates, 'only_available' => '1'])['scooter'];
        $this->assertCount(5, $cards);
        $this->assertSame(['available'], array_values(array_unique(array_column(array_column($cards, 'availability'), 'status'))));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    private function vehicle(string $name, array $attributes = []): Vehicle
    {
        return Vehicle::factory()->create(['name' => $name, 'type' => 'scooter', 'category_id' => null,
            'is_active' => true, 'is_visible_for_booking' => true, ...$attributes]);
    }

    private function block(string $start, string $end, bool $blocking = true): void
    {
        VehicleOccupancy::query()->create(['vehicle_id' => $this->vehicle->id, 'type' => 'maintenance',
            'starts_on' => $start, 'ends_on' => $end, 'blocks_availability' => $blocking,
            'label' => 'PRIVATE-CUSTOMER', 'metadata' => ['contact' => 'PRIVATE-CONTACT']]);
    }
}
