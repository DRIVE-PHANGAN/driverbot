<?php

namespace Tests\Feature;

use App\Domain\Pricing\Presenters\PricingPresetPresenter;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\PricingPreset;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

/** Root runs this through the env-free SQLite-only harness, never artisan + real .env. */
class PricingSeasonCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create();
        PricingCalendarSetup::activate($this->admin);
        $this->actingAs($this->admin);
    }

    private function preset(array $calendar, string $name): PricingPreset
    {
        $settings = PricingCalculator::defaults();
        $settings['prefs']['seasonCalendar'] = $calendar;
        $prices = array_fill_keys(PricingCalculator::SEASONS, array_fill_keys(PricingCalculator::TIERS, 1000));

        return app(PricingPresetService::class)->create(['name' => $name, 'prices' => $prices, 'calculation_settings' => $settings], $this->admin->id);
    }

    private function fleet(): array
    {
        $old = app(PricingSeasonCalendarService::class)->current();
        $custom = $old;
        $custom[0] = $old[0] === 'low' ? 'high' : 'low';
        $matched = $this->preset($old, 'Uses global');
        $individual = $this->preset($custom, 'Individual calendar');
        $vehicle = Vehicle::factory()->create(['pricing_preset_id' => $matched->id, 'calculation_settings' => $matched->calculation_settings]);
        $override = Vehicle::factory()->create(['pricing_preset_id' => $individual->id, 'calculation_settings' => $individual->calculation_settings]);
        $legacy = Vehicle::factory()->create(['calculation_settings' => null]);
        $next = $old;
        $next[3] = $old[3] === 'high' ? 'low' : 'high';

        return compact('old', 'custom', 'matched', 'individual', 'vehicle', 'override', 'legacy', 'next');
    }

    private function preview(array $calendar, bool $individual = false): array
    {
        return $this->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => $calendar])->assertOk()->json('data');
    }

    private function apply(array $calendar, array $preview, bool $individual = false)
    {
        return $this->putJson(route('pricing-presets.season-calendar.update'), ['calendar' => $calendar, 'confirmed' => true, 'expected_state' => $preview['expected_state']]);
    }

    public function test_global_change_covers_all_calendars_retains_raw_maps_and_versions_legacy_quotes(): void
    {
        $f = $this->fleet();
        // Factory create() does not hydrate database-default pricing_version.
        // Compare authoritative persisted rows on both sides of the mutation.
        $versions = array_map(fn ($key) => (int) $f[$key]->refresh()->pricing_version, ['vehicle', 'override', 'legacy']);
        foreach ($versions as $version) {
            $this->assertGreaterThanOrEqual(1, $version);
        }
        $preview = $this->preview($f['next']);
        $this->assertSame(2, $preview['updated_presets']);
        $this->assertSame(3, $preview['updated_vehicles']);
        $this->assertSame(0, $preview['skipped_presets']);
        $this->assertSame(0, $preview['skipped_vehicles']);
        $this->assertSame(1, $preview['divergent_presets']);
        $this->assertSame(1, $preview['divergent_vehicles']);
        $this->assertSame([$f['matched']->id, $f['individual']->id], $preview['preset_ids']);
        $this->assertSame([$f['vehicle']->id, $f['override']->id, $f['legacy']->id], $preview['vehicle_ids']);
        $this->assertSame($f['old'], app(PricingSeasonCalendarService::class)->current());
        $this->apply($f['next'], $preview)->assertOk();
        $this->assertSame($f['old'], $f['matched']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($f['old'], $f['vehicle']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($f['custom'], $f['individual']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($f['custom'], $f['override']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($versions[0] + 1, (int) $f['vehicle']->fresh()->pricing_version);
        $this->assertSame($versions[1] + 1, (int) $f['override']->fresh()->pricing_version);
        $this->assertSame($versions[2] + 1, (int) $f['legacy']->fresh()->pricing_version);
        $this->assertNull($f['legacy']->fresh()->calculation_settings);
        $this->assertSame(1, AuditLog::where('action', 'pricing_season_calendar.updated')->count());
    }

    public function test_global_effective_projection_does_not_destroy_individual_calendar_archive(): void
    {
        $f = $this->fleet();
        $preview = $this->preview($f['next'], true);
        $this->assertSame(2, $preview['updated_presets']);
        $this->assertSame(3, $preview['updated_vehicles']);
        $this->assertSame(0, $preview['skipped_presets']);
        $this->apply($f['next'], $preview, true)->assertOk();
        $this->assertSame($f['custom'], $f['individual']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($f['custom'], $f['override']->fresh()->calculation_settings['prefs']['seasonCalendar']);
        $this->assertSame($f['next'], app(PricingPresetPresenter::class)->present($f['individual'])['calculation_settings']['prefs']['seasonCalendar']);
    }

    public function test_stale_vehicle_version_rejects_atomically_and_retains_the_previous_global_calendar(): void
    {
        $f = $this->fleet();
        $preview = $this->preview($f['next']);
        $presetVersion = $f['matched']->version;
        $f['override']->increment('pricing_version');
        $this->apply($f['next'], $preview)->assertStatus(409)->assertJsonPath('error.code', 'season_calendar_stale');
        $this->assertSame($f['old'], app(PricingSeasonCalendarService::class)->current());
        $this->assertSame($presetVersion, $f['matched']->fresh()->version);
        $this->assertSame(0, AuditLog::where('action', 'pricing_season_calendar.updated')->count());
    }

    public function test_preview_token_binds_target_and_individual_opt_out_is_rejected(): void
    {
        $f = $this->fleet();
        $preview = $this->preview($f['next']);
        $this->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => $f['next'], 'include_individual' => false])->assertUnprocessable();
        $other = $f['next'];
        $other[6] = $other[6] === 'high' ? 'low' : 'high';
        $this->apply($other, $preview)->assertStatus(409);
        $this->assertSame($f['old'], app(PricingSeasonCalendarService::class)->current());
    }

    public function test_new_fresh_preview_of_the_saved_calendar_is_a_noop_and_old_token_is_stale(): void
    {
        $f = $this->fleet();
        $first = $this->preview($f['next']);
        $this->apply($f['next'], $first)->assertOk();
        $this->apply($f['next'], $first)->assertStatus(409);
        $fresh = $this->preview($f['next']);
        $this->assertSame(0, $fresh['updated_presets']);
        $this->assertSame(0, $fresh['updated_vehicles']);
        $this->apply($f['next'], $fresh)->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'pricing_season_calendar.updated')->count());
    }

    public function test_historical_manual_snapshot_and_payment_amounts_are_unchanged(): void
    {
        $f = $this->fleet();
        $booking = Booking::factory()->create(['vehicle_id' => $f['vehicle']->id, 'prepayment_amount' => 1500, 'deposit_amount' => 5000]);
        $snapshot = BookingPriceSnapshot::create(['booking_id' => $booking->id, 'version' => 1, 'total_days' => 5, 'tier_key' => '1d', 'calculated_total' => '1800.123456', 'rounded_total' => 1800, 'manual_total' => 1650, 'final_total' => 1650, 'currency' => 'THB', 'pricing_source' => 'manual_override', 'override_reason' => 'Synthetic manual total', 'breakdown' => [], 'calculated_at' => now()]);
        $before = (array) DB::table('booking_price_snapshots')->where('id', $snapshot->id)->first();
        $this->apply($f['next'], $this->preview($f['next']))->assertOk();
        $this->assertSame($before, (array) DB::table('booking_price_snapshots')->where('id', $snapshot->id)->first());
        $this->assertSame('1800.123456', $snapshot->fresh()->calculated_total);
        $this->assertSame(1650, (int) $snapshot->fresh()->final_total);
        $this->assertEquals(1500, $booking->fresh()->prepayment_amount);
        $this->assertEquals(5000, $booking->fresh()->deposit_amount);
    }

    public function test_invalid_missing_confirmation_and_reviewer_requests_do_not_write(): void
    {
        $old = app(PricingSeasonCalendarService::class)->current();
        $this->putJson(route('pricing-presets.season-calendar.update'), ['calendar' => $old, 'include_individual' => false])->assertUnprocessable();
        $this->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => ['summer'], 'include_individual' => false])->assertUnprocessable();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->actingAs($reviewer)->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => $old, 'include_individual' => false])->assertForbidden();
        $this->assertSame($old, app(PricingSeasonCalendarService::class)->current());
    }

    public function test_guests_cannot_change_the_calendar(): void
    {
        $old = app(PricingSeasonCalendarService::class)->current();
        auth()->logout();
        $this->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => $old])->assertUnauthorized();
        $this->putJson(route('pricing-presets.season-calendar.update'), ['calendar' => $old, 'confirmed' => true])->assertUnauthorized();
        $this->assertSame($old, app(PricingSeasonCalendarService::class)->current());
    }
}
