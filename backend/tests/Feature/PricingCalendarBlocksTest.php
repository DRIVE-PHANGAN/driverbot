<?php

namespace Tests\Feature;

use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Pricing\Data\PriceBreakdownItem;
use App\Domain\Pricing\Data\PriceQuote;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Website\PublicCatalog;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PricingCalendarBlocksTest extends TestCase
{
    use RefreshDatabase;

    private function prices(): array
    {
        return [
            'high' => array_combine(PricingCalculator::TIERS, [400, 2400, 4200, 6000, 9000]),
            'middle' => array_combine(PricingCalculator::TIERS, [300, 1800, 3000, 4500, 6000]),
            'low' => array_combine(PricingCalculator::TIERS, [200, 1200, 2100, 3000, 4000]),
        ];
    }

    private function calculate(string $start, string $end, array $overrides = []): array
    {
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = $overrides;

        return (new PricingCalculator)->quote($this->prices(), $settings, RentalPeriod::fromStrings($start, $end));
    }

    public function test_each_anniversary_month_selects_its_own_majority_season(): void
    {
        $quote = $this->calculate('2026-11-15', '2027-02-15');
        $this->assertSame('calculator-v3', $quote['algorithm']);
        $this->assertNull($quote['season']);
        $this->assertNull($quote['monthly_rate']);
        $this->assertSame(['middle', 'high', 'high'], array_column($quote['blocks'], 'season'));
        $this->assertSame([6000, 9000, 9000], array_column($quote['blocks'], 'subtotal'));
        $this->assertSame([30, 31, 31], array_column($quote['blocks'], 'days'));
        $this->assertSame(['2026-11-15', '2026-12-15', '2027-01-15'], array_column($quote['blocks'], 'start_date'));
        $this->assertSame(['2026-12-15', '2027-01-15', '2027-02-15'], array_column($quote['blocks'], 'end_date'));
        $this->assertSame(24000, $quote['total']);
        $this->assertSame(92, array_sum(array_column($quote['blocks'], 'days')));
        $this->assertSame(3, $quote['completed_months']);
        $this->assertSame(0, $quote['remainder_days']);
    }

    public function test_remainder_has_its_own_season_duration_and_override(): void
    {
        $quote = $this->calculate('2027-02-15', '2027-04-20', ['middle:5' => 777, 'high:64' => 1]);
        $this->assertSame(['high', 'high', 'middle'], array_column($quote['blocks'], 'season'));
        $this->assertSame([1, 1, 0], array_column($quote['blocks'], 'months'));
        $this->assertSame(5, $quote['remainder_days']);
        $this->assertSame(777, $quote['remainder_total']);
        $this->assertSame(18777, $quote['total']);
        $this->assertFalse($quote['manual_total']);
        $this->assertTrue($quote['blocks'][2]['manual_total']);
        $this->assertArrayNotHasKey('monthly_proration_days', $quote['blocks'][2]);
        $automatic = $this->calculate('2027-02-15', '2027-04-20');
        $this->assertSame(['high', 'high', 'middle'], array_column($automatic['blocks'], 'season'));
        $this->assertSame(31, $automatic['blocks'][2]['monthly_proration_days']);
        $this->assertSame(950, $automatic['remainder_total']);
    }

    public function test_automatic_remainder_uses_longer_adjacent_month_and_keeps_total_increasing_at_anniversary(): void
    {
        foreach ([
            ['2027-01-31', '2027-02-28', '2027-03-31', 28, 31, 31],
            ['2028-01-31', '2028-02-29', '2028-03-31', 29, 31, 31],
            ['2027-04-01', '2027-05-01', '2027-06-01', 30, 31, 31],
            ['2027-01-15', '2027-02-15', '2027-03-15', 31, 28, 31],
            ['2027-01-30', '2027-02-28', '2027-03-30', 29, 30, 30],
        ] as [$start, $anniversary, $next, $firstDays, $nextDays, $divisor]) {
            $month = $this->calculate($start, $anniversary);
            $this->assertSame($firstDays, $month['days']);
            $previous = $month['total'];
            $day = new \DateTimeImmutable($anniversary);

            for ($tailDays = 1; $tailDays < $nextDays; $tailDays++) {
                $day = $day->modify('+1 day');
                $quote = $this->calculate($start, $day->format('Y-m-d'));
                $this->assertSame($divisor, $quote['blocks'][1]['monthly_proration_days']);
                $this->assertSame(0, $quote['total'] % 50);
                $this->assertEqualsWithDelta($month['total'] + $month['total'] * $tailDays / $divisor, $quote['total'], 50);
                $this->assertLessThanOrEqual($month['total'] * $quote['days'], $quote['total'] * $firstDays);
                $this->assertGreaterThan($previous, $quote['total']);
                $previous = $quote['total'];
            }

            $twoMonths = $this->calculate($start, $next);
            $this->assertSame([$firstDays, $nextDays], array_column($twoMonths['blocks'], 'days'));
            $this->assertSame($month['total'] * 2, $twoMonths['total']);
            $this->assertGreaterThan($previous, $twoMonths['total']);
        }
    }

    public function test_automatic_remainder_uses_effective_monthly_rate_and_respects_explicit_zero_totals(): void
    {
        $start = '2026-12-15';
        $end = '2027-01-29';
        $anchor = ['high:30' => 9100];
        $automatic = $this->calculate($start, $end, $anchor);
        $this->assertSame([9100, 4100], array_column($automatic['blocks'], 'subtotal'));
        $this->assertSame(31, $automatic['blocks'][1]['monthly_proration_days']);

        $tailOverride = $this->calculate($start, $end, [...$anchor, 'high:14' => 0]);
        $this->assertSame(9100, $tailOverride['total']);
        $this->assertSame(0, $tailOverride['remainder_total']);
        $this->assertTrue($tailOverride['blocks'][1]['manual_total']);
        $this->assertArrayNotHasKey('monthly_proration_days', $tailOverride['blocks'][1]);

        $wholeOverride = $this->calculate($start, $end, [...$anchor, 'high:45' => 0]);
        $this->assertSame(0, $wholeOverride['total']);
        $this->assertSame(13200, $wholeOverride['base_total']);
        $this->assertTrue($wholeOverride['manual_total']);
        $this->assertSame(31, $wholeOverride['blocks'][1]['monthly_proration_days']);
    }

    public function test_rounding_keeps_nonmultiple_months_exact_and_caps_only_the_automatic_remainder(): void
    {
        $calculator = new PricingCalculator;
        $prices = $this->prices();
        $prices['high']['month'] = 8007;
        $settings = PricingCalculator::defaults();
        foreach ([['2026-12-31', '2027-01-31', 8007], ['2026-12-31', '2027-02-28', 16014]] as [$start, $end, $expected]) {
            $this->assertSame($expected, $calculator->quote($prices, $settings, RentalPeriod::fromStrings($start, $end))['total']);
        }
        foreach ([62 => 16014, 93 => 24021] as $days => $expected) {
            $this->assertSame($expected, $calculator->quote($prices, $settings, days: $days, season: 'high')['total']);
        }
        $partial = $calculator->quote($prices, $settings, RentalPeriod::fromStrings('2026-12-31', '2027-02-23'));
        $this->assertSame([8007, 5893], array_column($partial['blocks'], 'subtotal'));
        $this->assertSame(13900, $partial['total']);
        $this->assertSame($partial['total'], array_sum(array_column($partial['blocks'], 'subtotal')));

        $settings['rules']['avg'] = false;
        $settings['rules']['step'] = 1000;
        $capped = $calculator->quote($prices, $settings, RentalPeriod::fromStrings('2027-01-31', '2027-03-30'));
        $this->assertSame(16000, $capped['total']);
        $this->assertLessThanOrEqual(16014, $capped['total']);
        $settings['rules']['step'] = 100000;
        $largeStep = $calculator->quote($prices, $settings, RentalPeriod::fromStrings('2026-12-31', '2027-02-23'));
        $this->assertSame([8007, 0], array_column($largeStep['blocks'], 'subtotal'));

        $settings['dayOverrides'] = ['high:31' => 8011, 'high:93' => 0];
        $this->assertSame(16022, $calculator->quote($prices, $settings, days: 62, season: 'high')['total']);
        $this->assertSame(0, $calculator->quote($prices, $settings, days: 93, season: 'high')['total']);
        $settings['dayOverrides'] = ['high:23' => 5937];
        $this->assertSame(13944, $calculator->quote($prices, $settings, RentalPeriod::fromStrings('2026-12-31', '2027-02-23'))['total']);
    }

    public function test_three_calendar_months_can_select_all_three_seasons(): void
    {
        $settings = PricingCalculator::defaults();
        $settings['prefs']['seasonCalendar'][3] = 'high';
        $settings['prefs']['seasonCalendar'][4] = 'middle';
        $settings['prefs']['seasonCalendar'][5] = 'low';
        $quote = (new PricingCalculator)->quote($this->prices(), $settings, RentalPeriod::fromStrings('2027-04-01', '2027-07-01'));
        $this->assertSame(['high', 'middle', 'low'], array_column($quote['blocks'], 'season'));
        $this->assertSame([9000, 6000, 4000], array_column($quote['blocks'], 'subtotal'));
        $this->assertSame([30, 31, 30], array_column($quote['blocks'], 'days'));
        $this->assertSame(19000, $quote['total']);
    }

    public function test_old_v1_breakdown_rows_keep_their_exact_serialized_contract(): void
    {
        $item = new PriceBreakdownItem('high', 92, PricingTier::Month, 9000, 30, '293.478261', '27000.000000');
        $this->assertSame([
            'season' => 'high', 'days' => 92, 'tier' => 'month', 'package_total' => 9000,
            'anchor_days' => 30, 'daily_rate' => '293.478261', 'subtotal' => '27000.000000',
        ], $item->toArray());
        $this->assertArrayNotHasKey('calculation', $item->toArray());
    }

    public function test_anniversaries_clamp_from_original_day_and_cover_leap_year_without_gaps(): void
    {
        foreach ([
            ['2027-01-31', '2027-04-02', ['2027-02-28', '2027-03-31', '2027-04-02'], [28, 31, 2], 2],
            ['2028-01-31', '2028-03-31', ['2028-02-29', '2028-03-31'], [29, 31], 0],
            ['2028-02-29', '2028-04-29', ['2028-03-29', '2028-04-29'], [29, 31], 0],
            ['2027-04-30', '2027-05-31', ['2027-05-30', '2027-05-31'], [30, 1], 1],
        ] as [$start, $end, $ends, $days, $remainder]) {
            $quote = $this->calculate($start, $end);
            $this->assertSame($ends, array_column($quote['blocks'], 'end_date'));
            $this->assertSame($days, array_column($quote['blocks'], 'days'));
            $this->assertSame($remainder, $quote['remainder_days']);
            $this->assertSame($quote['days'], array_sum($days));
            $this->assertSame($quote['total'], array_sum(array_column($quote['blocks'], 'subtotal')));
        }
    }

    public function test_ties_use_effective_monthly_anchor_and_return_date_is_excluded(): void
    {
        $cheap = $this->calculate('2026-11-16', '2026-12-16');
        $this->assertSame(['middle', 'high'], $cheap['blocks'][0]['tied_seasons']);
        $this->assertSame('middle', $cheap['season']);
        $override = $this->calculate('2026-11-16', '2026-12-16', ['middle:30' => 9500]);
        $this->assertSame('high', $override['season']);
        $this->assertSame(9000, $override['total']);
        $equal = $this->calculate('2026-11-16', '2026-12-16', ['middle:30' => 9000]);
        $this->assertSame(['high', 'middle'], $equal['blocks'][0]['tied_seasons']);
        $this->assertSame('high', $this->calculate('2027-03-31', '2027-04-01')['season']);
        $partial = $this->calculate('2027-03-30', '2027-04-03');
        $this->assertSame(['high' => 2, 'middle' => 2, 'low' => 0], $partial['season_days']);
        $this->assertSame('middle', $partial['season']);
    }

    public function test_whole_duration_override_requires_a_single_chosen_season_and_retains_one_month_precedence(): void
    {
        $mixed = $this->calculate('2026-11-15', '2027-02-15', ['high:92' => 1, 'middle:92' => 2, 'middle:30' => 6100]);
        $this->assertSame(24100, $mixed['total']);
        $this->assertNull($mixed['total_override']);
        $same = $this->calculate('2027-01-31', '2027-03-31', ['high:30' => 9100, 'high:59' => 12345]);
        $this->assertSame(18200, $same['base_total']);
        $this->assertSame(12345, $same['total_override']);
        $this->assertSame(12345, $same['total']);
        $one = $this->calculate('2027-01-31', '2027-02-28', ['high:30' => 9100, 'high:28' => 1234]);
        $this->assertSame(1234, $one['total']);
        $this->assertSame(9100, $one['base_total']);
        $zero = $this->calculate('2027-01-31', '2027-02-28', ['high:28' => 0]);
        $this->assertSame(0, $zero['total']);
        $this->assertTrue($zero['manual_total']);
    }

    public function test_same_day_is_one_day_and_no_date_previews_keep_explicit_season_and_overrides(): void
    {
        $same = $this->calculate('2027-04-01', '2027-04-01');
        $this->assertSame(1, $same['days']);
        $this->assertSame(1, $same['remainder_days']);
        $this->assertSame(300, $same['total']);
        $this->assertSame('middle', $same['season']);
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = ['high:31' => 7200, 'high:2' => 0, 'high:60' => 9999];
        $calculator = new PricingCalculator;
        $preview = $calculator->quote($this->prices(), $settings, days: 33, season: 'high');
        $this->assertSame('calculator-v3', $preview['algorithm']);
        $this->assertSame('high', $preview['season']);
        $this->assertSame('days-preview', $preview['mode']);
        $this->assertSame(7200, $preview['total']);
        $this->assertArrayNotHasKey('blocks', $preview);
        $this->assertArrayNotHasKey('monthly_proration_days', $preview);
        $this->assertSame(9999, $calculator->quote($this->prices(), $settings, days: 60, season: 'high')['total']);
    }

    public function test_service_calculator_public_and_new_snapshot_share_frozen_period_details(): void
    {
        $this->seed();
        PricingCalendarSetup::activate();
        $admin = User::factory()->create();
        $preset = app(PricingPresetService::class)->create(PricingCalendarSetup::payload([
            'name' => 'Synthetic calendar regression', 'vehicle_type' => null,
            'prices' => $this->prices(), 'calculation_settings' => PricingCalculator::defaults(),
        ]), $admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        app(PricingPresetService::class)->attach($vehicle, $preset, 1, null, 1, 'en', app(PricingCalendarAuthority::class)->snapshot()['revision']);
        $period = RentalPeriod::fromStrings('2027-11-15', '2028-02-15');
        $quote = app(PricingService::class)->quote($vehicle->refresh(), $period);
        $this->assertSame(24000, $quote->finalTotal);
        $this->assertCount(3, $quote->breakdown);
        $this->assertSame(24000.0, array_sum(array_map(fn ($row): float => (float) $row->subtotal, $quote->breakdown)));
        $this->actingAs($admin)->getJson(route('pricing-presets.calculate', $preset).'?starts_on=2027-11-15&ends_on=2028-02-15')
            ->assertOk()->assertJsonPath('data.total', 24000)->assertJsonPath('data.blocks.0.season', 'middle')->assertJsonPath('data.algorithm', 'calculator-v3');
        $public = app(PublicCatalog::class)->quote($vehicle, '2027-11-15', '2028-02-15');
        $this->assertSame($quote->calculation, $public['calculation']);
        $this->assertSame(['amount' => null, 'currency' => null, 'status' => 'pending_confirmation'], $public['payments']['deposit']);
        $booking = Booking::factory()->create(['vehicle_id' => $vehicle->id]);
        $snapshot = app(BookingPriceSnapshotService::class)->createAutomatic($booking, $quote);
        $saved = $snapshot->breakdown;
        // calculator-v1 persisted only the original row fields, without algorithm metadata.
        $legacyBooking = Booking::factory()->create(['vehicle_id' => $vehicle->id]);
        $legacyQuote = new PriceQuote(
            vehicleId: $vehicle->id, startsOn: '2027-11-15', endsOn: '2028-02-15', totalDays: 92,
            tier: PricingTier::Month, calculatedTotal: '27000.000000', roundedTotal: 27000, finalTotal: 27000,
            currency: 'THB', breakdown: [new PriceBreakdownItem('high', 92, PricingTier::Month, 9000, 30, '293.478261', '27000.000000')],
        );
        $legacySnapshot = app(BookingPriceSnapshotService::class)->createAutomatic($legacyBooking, $legacyQuote);
        $legacySaved = $legacySnapshot->breakdown;
        $settings = $vehicle->calculation_settings;
        $settings['dayOverrides']['middle:30'] = 5555;
        $vehicle->forceFill(['calculation_settings' => $settings])->save();
        $new = app(PricingService::class)->quote($vehicle->refresh(), $period);
        $this->assertSame(23555, $new->finalTotal);
        $this->assertSame(24000, (int) $snapshot->refresh()->final_total);
        $this->assertSame($saved, $snapshot->breakdown);
        $this->assertSame('calculator-v3', $saved[0]['calculation']['algorithm']);
        $this->assertSame(27000, (int) $legacySnapshot->refresh()->final_total);
        $this->assertSame($legacySaved, $legacySnapshot->breakdown);
        $this->assertArrayNotHasKey('calculation', $legacySaved[0]);
    }

    public function test_whole_override_uses_one_authoritative_row_and_preserves_automatic_basis(): void
    {
        $this->seed();
        PricingCalendarSetup::activate();
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = ['high:30' => 9100, 'high:59' => 12345];
        $admin = User::factory()->create();
        $preset = app(PricingPresetService::class)->create(PricingCalendarSetup::payload([
            'name' => 'Synthetic override regression', 'vehicle_type' => null,
            'prices' => $this->prices(), 'calculation_settings' => $settings,
        ]), $admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        app(PricingPresetService::class)->attach($vehicle, $preset, 1, null, 1, 'en', app(PricingCalendarAuthority::class)->snapshot()['revision']);
        $quote = app(PricingService::class)->quote($vehicle->refresh(), RentalPeriod::fromStrings('2027-01-31', '2027-03-31'));
        $this->assertSame(12345, $quote->finalTotal);
        $this->assertCount(1, $quote->breakdown);
        $this->assertSame('12345.000000', $quote->breakdown[0]->subtotal);
        $this->assertSame(59, $quote->breakdown[0]->days);
        $this->assertSame(18200, $quote->breakdown[0]->calculation['base_total']);
        $this->assertCount(2, $quote->breakdown[0]->calculation['automatic_blocks']);
    }

    public function test_saved_v2_calendar_tail_keeps_its_original_price_and_breakdown(): void
    {
        $this->seed();
        PricingCalendarSetup::activate();
        $admin = User::factory()->create();
        $presets = app(PricingPresetService::class);
        $preset = $presets->create(PricingCalendarSetup::payload([
            'name' => 'Synthetic historical calendar pricing', 'vehicle_type' => null,
            'prices' => $this->prices(), 'calculation_settings' => PricingCalculator::defaults(),
        ]), $admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        $presets->attach($vehicle, $preset, 1, null, 1, 'en');

        $start = '2026-12-15';
        $anniversary = '2027-01-15';
        $end = '2027-01-29';
        $booking = Booking::factory()->create(['vehicle_id' => $vehicle->id, 'starts_on' => $start, 'ends_on' => $end]);
        $metadata = [
            'algorithm' => 'calculator-v2', 'season' => 'high', 'tied_seasons' => ['high'],
            'monthly_rate' => 9000, 'manual_total' => false, 'base_total' => 13200, 'total_override' => null,
        ];
        $historical = new PriceQuote(
            vehicleId: $vehicle->id, startsOn: $start, endsOn: $end, totalDays: 45,
            tier: PricingTier::Month, calculatedTotal: '13200.000000', roundedTotal: 13200, finalTotal: 13200, currency: 'THB',
            breakdown: [
                new PriceBreakdownItem('high', 31, PricingTier::Month, 9000, 30, '290.322581', '9000.000000', [
                    ...$metadata, 'start_date' => $start, 'end_date' => $anniversary, 'months' => 1, 'days' => 31,
                    'season_days' => ['high' => 31, 'middle' => 0, 'low' => 0], 'subtotal' => 9000,
                ]),
                new PriceBreakdownItem('high', 14, PricingTier::FourteenDays, 4200, 14, '300.000000', '4200.000000', [
                    ...$metadata, 'start_date' => $anniversary, 'end_date' => $end, 'months' => 0, 'days' => 14,
                    'season_days' => ['high' => 14, 'middle' => 0, 'low' => 0], 'subtotal' => 4200,
                ]),
            ],
        );
        $snapshot = app(BookingPriceSnapshotService::class)->createAutomatic($booking, $historical);
        $originalBreakdown = $snapshot->getRawOriginal('breakdown');

        $new = app(PricingService::class)->quote($vehicle, RentalPeriod::fromStrings($start, $end));
        $this->assertSame(13050, $new->finalTotal);
        $this->assertSame(31, $new->breakdown[1]->calculation['monthly_proration_days']);
        $this->assertSame($originalBreakdown, $snapshot->refresh()->getRawOriginal('breakdown'));
        $saved = app(AdminBookingPresenter::class)->detail($booking->refresh())['price_snapshots'][0];
        $this->assertSame(13200, $saved['final_total']);
        $this->assertSame($historical->toArray()['breakdown'], $saved['breakdown']);
    }

    public function test_compatible_service_accepts_old_calculator_output_during_installation(): void
    {
        $this->seed();
        PricingCalendarSetup::activate();
        $admin = User::factory()->create();
        $preset = app(PricingPresetService::class)->create(PricingCalendarSetup::payload([
            'name' => 'Synthetic old calculator compatibility', 'vehicle_type' => null,
            'prices' => $this->prices(), 'calculation_settings' => PricingCalculator::defaults(),
        ]), $admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        app(PricingPresetService::class)->attach($vehicle, $preset, 1, null, 1, 'en', app(PricingCalendarAuthority::class)->snapshot()['revision']);
        $oldCalculation = [
            'algorithm' => 'calculator-v1', 'mode' => 'calendar', 'days' => 92, 'season' => 'high',
            'season_days' => ['high' => 76, 'middle' => 16, 'low' => 0], 'tied_seasons' => ['high'],
            'completed_months' => 3, 'remainder_days' => 0, 'monthly_rate' => 9000,
            'remainder_total' => 0, 'total' => 27000, 'manual_total' => false,
        ];
        $calculator = \Mockery::mock(PricingCalculator::class);
        $calculator->shouldReceive('quote')->once()->andReturn($oldCalculation);
        $this->app->instance(PricingCalculator::class, $calculator);
        $quote = app(PricingService::class)->quote($vehicle->refresh(), RentalPeriod::fromStrings('2027-11-15', '2028-02-15'));
        $this->assertSame($oldCalculation, $quote->calculation);
        $this->assertSame(27000, $quote->finalTotal);
        $this->assertCount(1, $quote->breakdown);
        $this->assertSame([
            'season' => 'high', 'days' => 92, 'tier' => 'month', 'package_total' => 9000,
            'anchor_days' => 30, 'daily_rate' => '293.478261', 'subtotal' => '27000.000000',
        ], $quote->breakdown[0]->toArray());
    }
}
