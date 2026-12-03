<?php

namespace Tests\Feature;

use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Website\PublicAvailability;
use App\Domain\Website\PublicSeasonCalendar;
use App\Models\PricingSeason;
use App\Models\PricingSeasonMonth;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PublicSeasonCalendarTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PricingCalendarSetup::activate();
    }

    public function test_legacy_seasons_follow_active_month_rows_across_year_boundaries(): void
    {
        $low = PricingSeason::query()->where('key', 'low')->firstOrFail();
        $high = PricingSeason::query()->where('key', 'high')->firstOrFail();
        PricingSeasonMonth::query()->where('month', 12)->update(['pricing_season_id' => $low->id]);
        $vehicle = Vehicle::factory()->create(['calculation_settings' => null]);
        $data = app(PublicSeasonCalendar::class)->forVehicle($vehicle, '2026-12-31', '2027-01-02');
        $this->assertSame(['2026-12-31' => 'low', '2027-01-01' => 'high', '2027-01-02' => 'high'], $data['seasons']);
        $this->assertSame('global', $data['season_source']);
        $high->update(['is_active' => false]);
        $this->expectException(PricingCalendarException::class);
        app(PublicSeasonCalendar::class)->forVehicle($vehicle, '2027-01-01', '2027-01-01');
    }

    public function test_calculator_vehicle_uses_global_calendar_even_when_stored_keys_differ_or_are_missing(): void
    {
        $calendar = array_fill(0, 12, 'middle');
        $calendar[1] = 'low';
        $calendar[2] = 'high';
        $vehicle = Vehicle::factory()->create(['calculation_settings' => ['prefs' => ['seasonCalendar' => $calendar]]]);
        $data = app(PublicSeasonCalendar::class)->forVehicle($vehicle, '2028-02-29', '2028-03-01');
        $this->assertSame(['2028-02-29' => 'high', '2028-03-01' => 'high'], $data['seasons']);
        $this->assertSame('global', $data['season_source']);
        $vehicle->calculation_settings = ['prefs' => ['seasonCalendar' => []]];
        $vehicle->save();
        $this->assertSame('high', app(PublicSeasonCalendar::class)->forVehicle($vehicle, '2028-02-29', '2028-02-29')['seasons']['2028-02-29']);
    }

    public function test_busy_days_keep_season_and_never_expose_private_occupancy_fields(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-04 10:00', 'Asia/Bangkok'));
        try {
            $vehicle = Vehicle::factory()->create(['calculation_settings' => ['prefs' => ['seasonCalendar' => array_fill(0, 12, 'high')]]]);
            VehicleOccupancy::query()->create(['vehicle_id' => $vehicle->id, 'type' => 'maintenance', 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-11', 'blocks_availability' => true, 'label' => 'PRIVATE-NEVER-EXPOSE']);
            $data = app(PublicAvailability::class)->calendar($vehicle, '2026-11-09', '2026-11-12');
            $this->assertSame('middle', $data['seasons']['2026-11-10']);
            $this->assertSame([['starts_on' => '2026-11-10', 'ends_on' => '2026-11-11']], $data['busy']);
            $this->assertStringNotContainsString('PRIVATE-NEVER-EXPOSE', json_encode($data));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
