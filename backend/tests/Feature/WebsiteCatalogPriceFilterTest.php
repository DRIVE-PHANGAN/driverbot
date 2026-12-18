<?php

namespace Tests\Feature;

use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class WebsiteCatalogPriceFilterTest extends TestCase
{
    use RefreshDatabase;

    private string $period = 'starts_on=2026-11-10&ends_on=2026-11-13';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-01 09:00:00', 'Asia/Bangkok'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('p', 32)), 'website.enabled' => true,
            'website.url' => 'https://rent.example.invalid', 'website.domain' => null, 'website.demo' => false,
            'website.cms.enabled' => false, 'website.indexable' => false, 'customer_auth.enabled' => false,
            'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => null]);
        $this->seed();
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
    }

    public function test_without_dates_filter_is_disabled_and_tampered_or_partial_dates_are_rejected(): void
    {
        $this->vehicle('Synthetic priced scooter', 300);
        $this->get('/en/scooters')->assertOk()->assertViewHas('priceFilter', [
            'enabled' => false, 'active' => false, 'currency' => 'THB', 'range_min' => null, 'range_max' => null, 'minimum_days' => 3,
        ]);
        foreach (['price_min=0', 'price_max=500', 'starts_on=2026-11-10&price_max=500',
            'starts_on=2026-11-10&ends_on=2026-11-12&price_min=0',
            'starts_on=2026-11-01&ends_on=2026-11-04&price_min=0',
            'starts_on=2026-11-10&ends_on=2026-11-10&price_min=0'] as $query) {
            $this->getJson('/en/scooters?'.$query)->assertUnprocessable();
        }
        $this->get('/en/scooters?price_min=&price_max=')->assertOk()->assertViewHas('priceFilter.active', false);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[DataProvider('invalidBounds')]
    public function test_invalid_decimal_bounds_fail_closed(string $query): void
    {
        $this->getJson('/en/scooters?'.$this->period.'&'.$query)->assertUnprocessable();
    }

    public static function invalidBounds(): array
    {
        return array_map(fn (string $query): array => [$query], [
            'price_min=-1', 'price_max=1e3', 'price_min=NaN', 'price_max=Infinity',
            'price_min=1.234', 'price_max=1000000000', 'price_min[]=1',
            'price_min=400.01&price_max=400.00', 'price_min=abc',
        ]);
    }

    public function test_busy_pricing_is_informational_and_availability_remains_independent_of_price(): void
    {
        $busy = $this->vehicle('Busy but priced', 300);
        $free = $this->vehicle('Free priced', 500);
        $missing = $this->vehicle('Missing prices');
        VehicleOccupancy::query()->create(['vehicle_id' => $busy->id, 'type' => 'maintenance',
            'starts_on' => '2026-11-13', 'ends_on' => '2026-11-15', 'blocks_availability' => true,
            'label' => 'PRIVATE-REASON', 'metadata' => ['contact' => 'PRIVATE-CONTACT']]);
        $this->get('/en/scooters?'.$this->period.'&only_available=0')->assertOk()
            ->assertViewHas('priceFilter', ['enabled' => true, 'active' => false, 'currency' => 'THB', 'range_min' => '300.00', 'range_max' => '500.00', 'minimum_days' => 3])
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 3, 'available' => 2, 'unavailable' => 1])
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 3);
        $this->get('/en/scooters?'.$this->period.'&only_available=0'.'&price_max=300')->assertOk()
            ->assertViewHas('filters.price_max', '300.00')
            ->assertViewHas('priceFilter.range_max', '500.00')
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 1, 'available' => 0, 'unavailable' => 1])
            ->assertViewHas('vehicles', function ($vehicles) use ($busy): bool {
                $card = $vehicles->items()[0];
                $this->assertSame($busy->id, $card['id']);
                $this->assertNull($card['quote']);
                $this->assertSame('unavailable', $card['availability']['status']);
                $this->assertSame(300.0, $card['catalog_price_average']);
                $this->assertSame('THB', $card['catalog_price_currency']);
                $this->assertStringNotContainsString('PRIVATE-', json_encode($card));

                return $vehicles->total() === 1;
            });
        $this->get('/en/scooters?'.$this->period.'&only_available=0'.'&price_max=300&only_available=1')->assertOk()
            ->assertViewHas('priceFilter.range_min', '500.00')->assertViewHas('priceFilter.range_max', '500.00')
            ->assertViewHas('availabilitySummary', ['checked' => true, 'total' => 1, 'available' => 0, 'unavailable' => 1])
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
        $this->get('/en/scooters?'.$this->period.'&only_available=0'.'&price_min=0&price_max=0')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
        $this->get('/en/scooters?'.$this->period.'&only_available=0'.'&price_min=500')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 1 && $vehicles->items()[0]['id'] === $free->id);
        $this->assertNotSame($busy->id, $missing->id);
    }

    #[DataProvider('overrideDurations')]
    public function test_inclusive_cents_match_existing_final_total_average_with_calculator_overrides(int $days): void
    {
        $vehicle = $this->vehicle('Calculator override', 300);
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = ['high:8' => 3700, 'high:9' => 3700];
        $vehicle->forceFill(['calculation_settings' => $settings])->save();
        $start = '2027-01-02';
        $end = CarbonImmutable::parse($start)->addDays($days)->toDateString();
        $quote = app(PricingService::class)->quoteCustomer($vehicle, RentalPeriod::fromStrings($start, $end));
        $this->assertSame(3700, $quote->finalTotal);
        $average = round($quote->finalTotal / $quote->totalDays, 2);
        $bound = number_format($average, 2, '.', '');
        $query = 'starts_on='.$start.'&ends_on='.$end;
        $this->get('/en/scooters?'.$query.'&price_min='.$bound.'&price_max='.$bound)->assertOk()
            ->assertViewHas('vehicles', function ($vehicles) use ($average, $quote): bool {
                $card = $vehicles->items()[0];
                $this->assertSame($average, $card['quote']['average_daily']);
                $this->assertSame($quote->finalTotal, $card['quote']['final_total']);
                $this->assertNull($card['quote']['payments']['deposit']['amount']);
                $this->assertNull($card['quote']['payments']['prepayment']['amount']);

                return $vehicles->total() === 1;
            });
        $this->get('/en/scooters?'.$query.'&price_max='.number_format($average - .01, 2, '.', ''))->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
        $this->get('/en/scooters?'.$query.'&price_min='.number_format($average + .01, 2, '.', ''))->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
    }

    public static function overrideDurations(): array
    {
        return [[8], [9]];
    }

    public function test_cross_season_filter_uses_rounded_final_rental_total_not_raw_daily_rates(): void
    {
        $vehicle = $this->vehicle('Cross season', 300);
        foreach ($vehicle->priceTiers()->with('season')->get() as $price) {
            if ($price->season->seasonKey()->value === 'high') {
                $price->update(['package_total' => 601 * $price->anchor_days, 'daily_rate' => '601.000000']);
            }
        }
        $period = RentalPeriod::fromStrings('2026-11-29', '2026-12-03');
        $quote = app(PricingService::class)->quoteCustomer($vehicle, $period);
        $this->assertSame('1802.000000', $quote->calculatedTotal);
        $this->assertSame(1800, $quote->finalTotal);
        $query = 'starts_on=2026-11-29&ends_on=2026-12-03';
        $this->get('/en/scooters?'.$query.'&price_min=450.00&price_max=450.00')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 1 && $vehicles->items()[0]['quote']['average_daily'] === 450.0);
        $this->get('/en/scooters?'.$query.'&price_min=450.01')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
    }

    public function test_higher_category_minimum_and_missing_quotes_never_become_zero_prices(): void
    {
        $category = Category::factory()->create(['vehicle_type' => 'scooter', 'is_active' => true]);
        $higher = $this->vehicle('Higher minimum', 300, ['category_id' => $category->id]);
        $this->vehicle('No matrix');
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 1, 'category_minimum_days' => [$category->id => 7]]);
        $this->get('/en/scooters?'.$this->period)->assertOk()
            ->assertViewHas('priceFilter.range_min', null)->assertViewHas('priceFilter.range_max', null)
            ->assertViewHas('categoryOptions', fn (array $options): bool => $options[0]['minimum_days'] === 7)
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 2 && $vehicles->items()[0]['catalog_price_average'] === null);
        $this->get('/en/scooters?'.$this->period.'&category_id='.$category->id)->assertOk()
            ->assertViewHas('priceFilter.minimum_days', 7)->assertViewHas('priceFilter.enabled', false);
        $this->get('/en/scooters?'.$this->period.'&price_min=0')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 0);
        $this->getJson('/en/scooters?'.$this->period.'&category_id='.$category->id.'&price_min=0')->assertUnprocessable();
        $this->get('/en/scooters?starts_on=2026-11-10&ends_on=2026-11-17&category_id='.$category->id.'&price_min=0')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 1 && $vehicles->items()[0]['id'] === $higher->id);
    }

    public function test_all_25_matches_are_priced_before_pagination_and_page_quotes_are_reused(): void
    {
        $category = Category::factory()->create(['vehicle_type' => 'scooter', 'is_active' => true]);
        $last = null;
        for ($i = 0; $i < 25; $i++) {
            $last = $this->vehicle('Synthetic priced '.$i, 300, ['brand' => 'Honda', 'category_id' => $category->id, 'sort_order' => $i]);
        }
        $this->vehicle('Wrong brand', 100, ['brand' => 'Other']);
        $this->vehicle('Hidden', 100, ['brand' => 'Honda', 'is_visible_for_booking' => false]);
        $this->vehicle('Wrong type', 100, ['type' => 'car', 'brand' => 'Honda']);
        $catalog = new class extends PublicCatalog
        {
            public array $selectedCalls = [];

            public int $allCallCount = 0;

            public function quote(Vehicle $vehicle, string $start, string $end): array
            {
                $this->allCallCount++;
                if ($start === '2026-11-10' && $end === '2026-11-13') {
                    $this->selectedCalls[$vehicle->id] = ($this->selectedCalls[$vehicle->id] ?? 0) + 1;
                }

                return parent::quote($vehicle, $start, $end);
            }
        };
        $this->app->instance(PublicCatalog::class, $catalog);
        $query = $this->period.'&brand=Honda&category_id='.$category->id.'&price_min=300.00&price_max=300.00&private_contact=DO-NOT-PROPAGATE';
        DB::enableQueryLog();
        DB::flushQueryLog();
        $started = hrtime(true);
        $this->get('/en/scooters?'.$query)->assertOk()
            ->assertViewHas('vehicles', function ($vehicles): bool {
                $this->assertSame(25, $vehicles->total());
                $this->assertCount(12, $vehicles->items());
                $this->assertNull($vehicles->items()[0]['pricePreview']);
                $this->assertStringContainsString('price_min=300.00', $vehicles->nextPageUrl());
                $this->assertStringNotContainsString('DO-NOT-PROPAGATE', $vehicles->nextPageUrl());

                return true;
            })->assertViewHas('languages', fn (array $languages): bool => str_contains($languages[1]['url'], 'price_max=300.00') && ! str_contains($languages[1]['url'], 'DO-NOT-PROPAGATE'));
        $queries = collect(DB::getQueryLog());
        $elapsed = (hrtime(true) - $started) / 1_000_000;
        DB::disableQueryLog();
        $this->assertCount(25, $catalog->selectedCalls);
        $this->assertSame([1], array_values(array_unique($catalog->selectedCalls)));
        $this->assertSame(25, $catalog->allCallCount);
        $photos = $queries->filter(fn (array $row): bool => str_contains($row['query'], 'vehicle_photos'));
        $this->assertCount(1, $photos);
        preg_match('/\bin\s*\(([^)]*)\)/i', $photos->first()['query'], $photoIds);
        $this->assertCount(12, explode(',', $photoIds[1]));
        $this->assertCount(1, $queries->filter(fn (array $row): bool => str_contains($row['query'], 'vehicle_occupancies')));
        file_put_contents(storage_path('framework/testing/price-filter-performance.json'), json_encode([
            'synthetic_candidates' => 25, 'selected_period_quotes' => count($catalog->selectedCalls),
            'page_cards' => 12, 'all_quote_calls' => $catalog->allCallCount, 'sql_queries' => $queries->count(),
            'occupancy_reads' => 1, 'photo_eager_loads' => 1, 'photo_vehicle_ids' => 12,
            'elapsed_ms' => round($elapsed, 3), 'peak_process_memory_bytes' => memory_get_peak_usage(true),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->get('/en/scooters?'.$query.'&page=3')->assertOk()
            ->assertViewHas('vehicles', fn ($vehicles): bool => $vehicles->total() === 25 && count($vehicles->items()) === 1 && $vehicles->items()[0]['id'] === $last->id);
    }

    private function vehicle(string $name, ?int $rate = null, array $attributes = []): Vehicle
    {
        $vehicle = Vehicle::factory()->create(['name' => $name, 'type' => 'scooter', 'category_id' => null,
            'is_active' => true, 'is_visible_for_booking' => true, ...$attributes]);
        if ($rate !== null) {
            foreach (PricingSeason::all() as $season) {
                foreach (PricingTier::cases() as $tier) {
                    $vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                        'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                        'package_total' => $rate * $tier->anchorDays(), 'daily_rate' => number_format($rate, 6, '.', ''), 'currency' => 'THB', 'is_active' => true]);
                }
            }
        }

        return $vehicle;
    }
}
