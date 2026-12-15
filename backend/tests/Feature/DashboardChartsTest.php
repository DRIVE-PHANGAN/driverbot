<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Operations\Queries\DashboardCharts;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardChartsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_charts_count_fleet_load_revenue_and_sources(): void
    {
        $today = CarbonImmutable::parse('2026-12-15', 'Asia/Bangkok');
        $vehicles = Vehicle::factory()->count(4)->create(['is_active' => true]);
        Vehicle::factory()->create(['is_active' => false]);

        VehicleOccupancy::query()->create([
            'vehicle_id' => $vehicles[0]->id, 'type' => 'maintenance', 'blocks_availability' => true,
            'starts_on' => '2026-12-10', 'ends_on' => '2026-12-16',
        ]);
        VehicleOccupancy::query()->create([
            'vehicle_id' => $vehicles[1]->id, 'type' => 'maintenance', 'blocks_availability' => true,
            'starts_on' => '2026-12-15', 'ends_on' => '2026-12-15',
        ]);

        $paid = $this->booking([
            'vehicle_id' => $vehicles[0]->id, 'status' => BookingStatus::Completed,
            'starts_on' => '2026-12-10', 'ends_on' => '2026-12-16', 'source' => BookingSource::Website,
        ]);
        $this->snapshot($paid, 1, 5000);
        $this->snapshot($paid, 2, 6000);
        $older = $this->booking([
            'vehicle_id' => $vehicles[2]->id, 'status' => BookingStatus::Approved, 'starts_on' => '2026-11-03', 'ends_on' => '2026-11-05',
            'source' => BookingSource::Telegram,
        ]);
        $this->snapshot($older, 1, 900);
        $this->booking([
            'vehicle_id' => $vehicles[3]->id, 'status' => BookingStatus::Cancelled, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-02',
            'source' => BookingSource::Telegram,
        ]);

        $charts = app(DashboardCharts::class)->build($today);

        $this->assertCount(30, $charts['fleet_load']);
        $this->assertSame(['date' => '2026-12-15', 'busy' => 2, 'total' => 4], $charts['fleet_load'][0]);
        $this->assertSame(['date' => '2026-12-16', 'busy' => 1, 'total' => 4], $charts['fleet_load'][1]);
        $this->assertSame(0, $charts['fleet_load'][2]['busy']);

        $this->assertCount(12, $charts['months']);
        $this->assertSame(['month' => '2026-12', 'bookings' => 1, 'revenue' => 6000], $charts['months'][11]);
        $this->assertSame(['month' => '2026-11', 'bookings' => 1, 'revenue' => 900], $charts['months'][10]);
        $this->assertSame('2026-01', $charts['months'][0]['month']);

        $sources = collect($charts['sources'])->pluck('count', 'source')->all();
        $this->assertSame(2, $sources['telegram']);
        $this->assertSame(1, $sources['website']);
    }

    public function test_dashboard_page_receives_charts(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->has('charts.fleet_load', 30)
                ->has('charts.months', 12)
                ->has('charts.sources'));
    }

    /** @param array<string, mixed> $attributes */
    private function booking(array $attributes): Booking
    {
        return app(BookingStatusMutationGuard::class)->run(fn (): Booking => Booking::factory()->create($attributes));
    }

    private function snapshot(Booking $booking, int $version, int $total): void
    {
        BookingPriceSnapshot::query()->create([
            'booking_id' => $booking->id, 'version' => $version, 'total_days' => 1, 'tier_key' => '1d',
            'calculated_total' => $total, 'rounded_total' => $total, 'final_total' => $total, 'currency' => 'THB',
            'breakdown' => [], 'pricing_source' => 'automatic', 'calculated_at' => now(),
        ]);
    }
}
