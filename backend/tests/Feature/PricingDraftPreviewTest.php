<?php

namespace Tests\Feature;

use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\PricingPreset;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PricingDraftPreviewTest extends TestCase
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

    private function payload(): array
    {
        $settings = PricingCalculator::defaults();
        $settings['dayOverrides'] = ['high:3' => 1000];

        return ['name' => 'Synthetic override', 'vehicle_type' => null,
            'calendar_revision' => app(PricingCalendarAuthority::class)->snapshot()['revision'],
            'prices' => array_fill_keys(PricingCalculator::SEASONS, ['1d' => 400, '7d' => 2400, '14d' => 4400, '21d' => 6300, 'month' => 7500]),
            'calculation_settings' => $settings];
    }

    private function counts(): array
    {
        return array_map(fn ($table) => DB::table($table)->count(), ['pricing_presets', 'pricing_preset_prices', 'bookings', 'booking_price_snapshots', 'audit_logs']);
    }

    public function test_draft_effective_and_auto_use_same_validated_settings_without_any_writes(): void
    {
        $before = $this->counts();
        $payload = [...$this->payload(), 'days' => 3, 'season' => 'high'];
        $this->postJson(route('pricing-presets.draft-preview'), $payload)->assertOk()
            ->assertJsonPath('matrix.high.2', 1000)->assertJsonPath('auto_matrix.high.2', 1050)->assertJsonPath('data.total', 1000);
        $payload['calculation_settings']['dayOverrides'] = [];
        $this->postJson(route('pricing-presets.draft-preview'), $payload)->assertOk()->assertJsonPath('matrix.high.2', 1050);
        $this->assertSame($before, $this->counts());
    }

    public function test_save_get_reopen_calculate_and_linked_vehicle_retain_three_day_override(): void
    {
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        $payload = $this->payload();
        $saved = $this->postJson(route('pricing-presets.store'), $payload)->assertCreated()->assertJsonPath('data.calculation_settings.dayOverrides.high:3', 1000)->json('data');
        $this->getJson(route('pricing-presets.index'))->assertOk()->assertJsonFragment(['high:3' => 1000]);
        $this->getJson(route('pricing-presets.calculate', $saved['id']).'?days=3&season=high')->assertOk()->assertJsonPath('matrix.high.2', 1000)->assertJsonPath('data.total', 1000);
        $preset = PricingPreset::findOrFail($saved['id']);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true])->fresh();
        app(PricingPresetService::class)->attach($vehicle, $preset, $preset->version, null, $vehicle->pricing_version, 'en');
        $next = $payload;
        $next['calculation_settings']['dayOverrides']['high:3'] = 1150;
        $this->patchJson(route('pricing-presets.update', $preset), [...$next, 'version' => $preset->version, 'expected_linked_vehicles_count' => 1])->assertOk();
        $this->assertSame(1150, $vehicle->fresh()->calculation_settings['dayOverrides']['high:3']);
        $this->getJson(route('pricing-presets.calculate', $preset).'?days=3&season=high')->assertOk()->assertJsonPath('data.total', 1150);
        $quote = app(PricingService::class)->quote($vehicle->fresh(), RentalPeriod::fromStrings('2027-01-01', '2027-01-04'));
        $this->assertSame(1150, $quote->finalTotal);
        $this->assertTrue($quote->calculation['manual_total']);
    }

    public function test_invalid_override_is_precise_field_error_and_failed_save_changes_nothing(): void
    {
        $before = $this->counts();
        $payload = $this->payload();
        $payload['calculation_settings']['dayOverrides']['high:3'] = 1.5;
        $this->postJson(route('pricing-presets.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('calculation_settings.dayOverrides.high:3');
        $this->postJson(route('pricing-presets.draft-preview'), $payload)->assertUnprocessable()->assertJsonValidationErrors('calculation_settings.dayOverrides.high:3');
        $this->assertSame($before, $this->counts());
    }

    public function test_zero_override_is_explicit_and_stale_draft_version_is_rejected(): void
    {
        $payload = $this->payload();
        $payload['calculation_settings']['dayOverrides']['high:3'] = 0;
        $this->postJson(route('pricing-presets.draft-preview'), [...$payload, 'days' => 3, 'season' => 'high'])->assertOk()->assertJsonPath('data.total', 0);
        $preset = app(PricingPresetService::class)->create($payload, $this->admin->id);
        $this->postJson(route('pricing-presets.draft-preview'), [...$payload, 'preset_id' => $preset->id, 'preset_version' => 9])->assertStatus(409)->assertJsonPath('error.code', 'pricing_preset_version_conflict');
    }

    public function test_long_period_auto_is_server_quote_without_overrides_not_a_365_day_matrix(): void
    {
        $before = $this->counts();
        $payload = $this->payload();
        $payload['calculation_settings']['dayOverrides']['high:32'] = 1000;
        $this->postJson(route('pricing-presets.draft-preview'), [...$payload, 'days' => 32, 'season' => 'high'])->assertOk()
            ->assertJsonPath('data.total', 1000)->assertJsonPath('auto_data.total', 7700)
            ->assertJsonPath('auto_data.monthly_proration_days', 31)->assertJsonCount(31, 'auto_matrix.high');
        $payload['calculation_settings']['dayOverrides']['high:365'] = 1234;
        $this->postJson(route('pricing-presets.draft-preview'), [...$payload, 'days' => 365, 'season' => 'high'])->assertOk()
            ->assertJsonPath('data.total', 1234)->assertJsonPath('auto_data.total', 88300);
        $this->assertSame($before, $this->counts());
    }
}
