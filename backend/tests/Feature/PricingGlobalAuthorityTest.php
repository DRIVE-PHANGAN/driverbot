<?php

namespace Tests\Feature;

use App\Domain\Pricing\Presenters\PricingPresetPresenter;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\PricingPreset;
use App\Models\PricingPresetPrice;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PricingGlobalAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->admin = User::factory()->create();
        $this->actingAs($this->admin);
    }

    private function state(bool $active = true): array
    {
        return app(PricingCalendarAuthority::class)->snapshot($active);
    }

    private function payload(string $name = 'Synthetic rules'): array
    {
        return ['name' => $name, 'vehicle_type' => null, 'calendar_revision' => $this->state(false)['revision'],
            'prices' => array_fill_keys(PricingCalculator::SEASONS, ['1d' => 400, '7d' => 2400, '14d' => 4400, '21d' => 6300, 'month' => 7500]),
            'calculation_settings' => PricingCalculator::defaults()];
    }

    public function test_setup_read_is_available_but_new_pricing_requires_explicit_activation(): void
    {
        $before = PricingPreset::count();
        $this->getJson(route('pricing-presets.season-calendar.show'))->assertOk()->assertJsonPath('calendar.active', false);
        $this->postJson(route('pricing-presets.store'), $this->payload())->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_activation_required');
        $this->assertSame($before, PricingPreset::count());
        $this->assertSame(0, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
    }

    public function test_unchanged_map_activation_archives_divergent_maps_and_replay_does_not_duplicate(): void
    {
        $custom = array_fill(0, 12, 'low');
        $settings = PricingCalculator::defaults();
        $settings['prefs']['seasonCalendar'] = $custom;
        $preset = PricingPreset::create(['name' => 'Prior individual', 'version' => 1, 'calculation_settings' => $settings]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingCalculator::TIERS as $tier) {
                PricingPresetPrice::create(['pricing_preset_id' => $preset->id, 'pricing_season_id' => $season->id, 'tier_key' => $tier, 'package_total' => 1000]);
            }
        }
        $vehicle = Vehicle::factory()->create(['calculation_settings' => $settings]);
        $raw = [$preset->calculation_settings, $vehicle->calculation_settings];
        $service = app(PricingSeasonCalendarService::class);
        $calendar = $service->current();
        $plan = $service->preview($calendar);
        $this->assertTrue($plan['activation_required']);
        $result = $service->apply($calendar, true, $plan['expected_state'], $this->admin->id);
        $this->assertTrue($result['calendar_state']['active']);
        $marker = AuditLog::where('action', PricingCalendarAuthority::ACTION)->sole();
        $this->assertSame($custom, collect($marker->old_values['presets'])->firstWhere('id', $preset->id)['calendar']);
        $this->assertSame($raw, [$preset->fresh()->calculation_settings, $vehicle->fresh()->calculation_settings]);
        $this->assertSame($calendar, app(PricingPresetPresenter::class)->present($preset)['calculation_settings']['prefs']['seasonCalendar']);
        $next = $service->preview($calendar);
        $versions = [$preset->fresh()->version, $vehicle->fresh()->pricing_version];
        $service->apply($calendar, true, $next['expected_state'], $this->admin->id);
        $this->assertSame(1, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
        $this->assertSame($versions, [$preset->fresh()->version, $vehicle->fresh()->pricing_version]);
    }

    public function test_global_calendar_wins_over_retained_preset_and_vehicle_calendars(): void
    {
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate($this->admin);
        $service = app(PricingSeasonCalendarService::class);
        $allHigh = array_fill(0, 12, 'high');
        $service->apply($allHigh, true, $service->preview($allHigh)['expected_state'], $this->admin->id);
        $data = $this->payload();
        $data['calculation_settings']['prefs']['seasonCalendar'] = array_fill(0, 12, 'low');
        $data['calculation_settings']['dayOverrides'] = ['high:3' => 1000, 'low:3' => 9000];
        $preset = app(PricingPresetService::class)->create($data, $this->admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true])->fresh();
        app(PricingPresetService::class)->attach($vehicle, $preset, $preset->version, null, $vehicle->pricing_version, 'en');
        $quote = app(PricingService::class)->quote($vehicle, RentalPeriod::fromStrings('2027-01-01', '2027-01-04'));
        $this->assertSame(1000, $quote->finalTotal);
        $this->assertSame('high', $quote->calculation['season']);
        $this->assertSame($this->state()['revision'], $quote->calendarRevision);
        $this->assertSame(array_fill(0, 12, 'low'), $vehicle->fresh()->calculation_settings['prefs']['seasonCalendar']);
    }

    public function test_stale_calendar_revision_cannot_create_a_preset_and_snapshots_remain_unchanged(): void
    {
        PricingCalendarSetup::activate($this->admin);
        $payload = $this->payload();
        $before = PricingPreset::count();
        $booking = Booking::factory()->create(['starts_on' => '2027-01-01', 'ends_on' => '2027-01-04',
            'prepayment_amount' => 1500, 'prepayment_currency' => 'THB', 'prepayment_received_at' => now(), 'prepayment_received_by_admin_id' => $this->admin->id,
            'deposit_amount' => 5000, 'deposit_currency' => 'THB', 'deposit_received_at' => now(), 'deposit_received_by_admin_id' => $this->admin->id]);
        $common = ['booking_id' => $booking->id, 'total_days' => 3, 'tier_key' => '1d', 'calculated_total' => '1250.123456',
            'rounded_total' => 1250, 'currency' => 'THB', 'breakdown' => [], 'calculated_at' => now()];
        BookingPriceSnapshot::create([...$common, 'version' => 1, 'final_total' => 1250, 'pricing_source' => 'automatic']);
        BookingPriceSnapshot::create([...$common, 'version' => 2, 'manual_total' => 1000, 'final_total' => 1000,
            'pricing_source' => 'manual_override', 'override_reason' => 'Synthetic agreed original total', 'overridden_by_admin_id' => $this->admin->id]);
        $snapshots = DB::table('booking_price_snapshots')->where('booking_id', $booking->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $this->assertCount(2, $snapshots);
        $bookingBefore = (array) DB::table('bookings')->where('id', $booking->id)->first();
        $service = app(PricingSeasonCalendarService::class);
        $calendar = $service->current();
        $calendar[0] = $calendar[0] === 'high' ? 'low' : 'high';
        $service->apply($calendar, true, $service->preview($calendar)['expected_state'], $this->admin->id);
        $this->postJson(route('pricing-presets.store'), $payload)->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_conflict');
        $this->assertSame($before, PricingPreset::count());
        $this->assertSame($snapshots, DB::table('booking_price_snapshots')->where('booking_id', $booking->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertSame($bookingBefore, (array) DB::table('bookings')->where('id', $booking->id)->first());
    }

    public function test_incomplete_months_are_not_filled_from_defaults(): void
    {
        DB::table('pricing_season_months')->where('month', 5)->delete();
        $this->getJson(route('pricing-presets.season-calendar.show'))->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_configuration_invalid');
        $this->assertSame(0, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
    }

    public function test_duplicate_activation_is_never_treated_as_missing(): void
    {
        PricingCalendarSetup::activate($this->admin);
        $row = DB::table('audit_logs')->where('action', PricingCalendarAuthority::ACTION)->first();
        $duplicate = (array) $row;
        unset($duplicate['id']);
        DB::table('audit_logs')->insert($duplicate);
        $this->getJson(route('pricing-presets.season-calendar.show'))->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_configuration_invalid');
    }

    public function test_malformed_single_activation_is_not_treated_as_missing_or_replaced(): void
    {
        PricingCalendarSetup::activate($this->admin);
        // Deliberately corrupt a synthetic immutable-log row through the raw
        // fixture connection; normal model updates remain prohibited.
        DB::table('audit_logs')->where('action', PricingCalendarAuthority::ACTION)->update(['new_values' => json_encode(['generation' => PricingCalendarAuthority::GENERATION, 'adopted_revision' => 'invalid'], JSON_THROW_ON_ERROR)]);
        $this->getJson(route('pricing-presets.season-calendar.show'))->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_configuration_invalid');
        $this->assertSame(1, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
    }

    public function test_reviewer_cannot_activate_or_preview_rate_drafts(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'booking_reviewer']));
        $this->postJson(route('pricing-presets.season-calendar.preview'), ['calendar' => $this->state(false)['months']])->assertForbidden();
        $this->postJson(route('pricing-presets.draft-preview'), $this->payload())->assertForbidden();
        $this->assertSame(0, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
    }

    public function test_copy_and_native_import_retain_source_maps_but_quote_the_same_global_calendar(): void
    {
        PricingCalendarSetup::activate($this->admin);
        $data = $this->payload();
        $data['calculation_settings']['prefs']['seasonCalendar'] = array_fill(0, 12, 'low');
        $data['calculation_settings']['dayOverrides'] = ['high:3' => 1000, 'low:3' => 9000];
        $preset = app(PricingPresetService::class)->create($data, $this->admin->id);
        $copy = $this->postJson(route('pricing-presets.copy', $preset), ['name' => 'Copied foreign map', 'source_version' => 1, 'calendar_revision' => $this->state()['revision']])->assertCreated()->json('data');
        $this->assertSame(array_fill(0, 12, 'low'), $copy['stored_season_calendar']);
        $this->assertSame($this->state()['months'], $copy['calculation_settings']['prefs']['seasonCalendar']);
        $this->getJson(route('pricing-presets.calculate', $copy['id']).'?starts_on=2027-01-01&ends_on=2027-01-04')->assertOk()->assertJsonPath('data.total', 1000);
        $imported = ['id' => 101, 'name' => 'Imported foreign map', 'prices' => $data['prices'], 'calculation_settings' => $data['calculation_settings'], 'vehicle_type' => null];
        $count = Vehicle::count();
        $preview = $this->postJson(route('pricing-presets.import-preview'), ['payload' => ['format' => 'drive-pricing-presets', 'version' => 1, 'presets' => [$imported], 'assignments' => []]])->assertOk();
        $saved = $this->postJson(route('pricing-presets.import-commit'), ['token' => $preview->json('token'), 'calendar_revision' => $this->state()['revision'], 'confirmed' => true,
            'preset_targets' => ['Imported foreign map' => null], 'mapping' => []])->assertOk()->json('data.0');
        $this->assertSame($count, Vehicle::count());
        $this->assertSame(array_fill(0, 12, 'low'), $saved['stored_season_calendar']);
        $this->assertSame($this->state()['months'], $saved['calculation_settings']['prefs']['seasonCalendar']);
        $this->getJson(route('pricing-presets.calculate', $saved['id']).'?starts_on=2027-01-01&ends_on=2027-01-04')->assertOk()->assertJsonPath('data.total', 1000);
    }

    public function test_import_cannot_commit_a_preview_from_an_old_calendar_revision(): void
    {
        PricingCalendarSetup::activate($this->admin);
        $data = $this->payload();
        $old = $this->state()['revision'];
        $imported = ['id' => 102, 'name' => 'Stale calendar import', 'prices' => $data['prices'], 'calculation_settings' => $data['calculation_settings']];
        $preview = $this->postJson(route('pricing-presets.import-preview'), ['payload' => ['format' => 'drive-pricing-presets', 'version' => 1, 'presets' => [$imported], 'assignments' => []]])->assertOk();
        $service = app(PricingSeasonCalendarService::class);
        $next = $service->current();
        $next[0] = 'low';
        $service->apply($next, true, $service->preview($next)['expected_state'], $this->admin->id);
        $count = PricingPreset::count();
        $this->postJson(route('pricing-presets.import-commit'), ['token' => $preview->json('token'), 'calendar_revision' => $old, 'confirmed' => true,
            'preset_targets' => ['Stale calendar import' => null], 'mapping' => []])->assertStatus(409)->assertJsonPath('error.code', 'pricing_calendar_conflict');
        $this->assertSame($count, PricingPreset::count());
    }
}
