<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Finance\Queries\FinanceYearSheet;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleServiceRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FinanceYearSheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_finance_administrators_open_the_year_sheet(): void
    {
        $this->get('/finance/year')->assertRedirect(route('login'));

        $admin = User::factory()->create();
        $this->actingAs($admin)->get('/finance/year')->assertForbidden();

        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $reviewer->forceFill(['can_view_finance' => true])->save();
        $this->actingAs($reviewer)->get('/finance/year')->assertForbidden();

        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->get('/finance/year?year=2027&type=all')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('finance/YearSheet')
                ->where('filters.year', 2027)
                ->where('filters.type', 'all')
                ->where('sheet.year', 2027)
                ->has('sheet.months', 12));

        $this->actingAs($owner)->get('/finance/year?year=1999')->assertSessionHasErrors('year');
    }

    public function test_cells_split_rentals_by_month_and_add_up(): void
    {
        $scooter = Vehicle::factory()->create(['name' => 'Scoopy', 'sort_order' => 1]);
        $idle = Vehicle::factory()->create(['name' => 'Idle', 'sort_order' => 2]);
        $retired = Vehicle::factory()->create(['name' => 'Old', 'is_active' => false, 'sort_order' => 3]);
        $car = Vehicle::factory()->create(['type' => VehicleType::Car]);

        // Ten rental days, four in January and six in February.
        $this->booking($scooter, '2027-01-28', '2027-02-07', 10000, BookingStatus::Completed);
        $this->booking($scooter, '2027-01-10', '2027-01-13', 1501, BookingStatus::Approved);
        // A rental from the previous year only brings its January days.
        $this->booking($scooter, '2026-12-30', '2027-01-02', 3000, BookingStatus::Completed);
        $this->booking($scooter, '2027-03-01', '2027-03-05', 9999, BookingStatus::Cancelled);
        $this->booking($car, '2027-01-05', '2027-01-06', 7000, BookingStatus::Completed);
        VehicleServiceRecord::query()->create(['vehicle_id' => $scooter->id, 'performed_on' => '2027-02-03', 'description' => 'Oil', 'cost_thb' => 450]);
        VehicleServiceRecord::query()->create(['vehicle_id' => $scooter->id, 'performed_on' => '2027-02-20', 'description' => 'Tyre', 'cost_thb' => 1300]);
        VehicleServiceRecord::query()->create(['vehicle_id' => $scooter->id, 'performed_on' => '2026-12-31', 'description' => 'Last year', 'cost_thb' => 999]);
        VehicleServiceRecord::query()->create(['vehicle_id' => $retired->id, 'performed_on' => '2027-05-01', 'description' => 'Sold check', 'cost_thb' => 200]);

        $sheet = app(FinanceYearSheet::class)->build(2027, 'scooter');

        $this->assertSame(['Scoopy', 'Idle', 'Old'], array_column($sheet['rows'], 'name'));
        [$row, $idleRow, $retiredRow] = $sheet['rows'];

        // 4000 + 1501 + 1000 (one of the three days of the December rental; the return day is not billed).
        $this->assertSame(6501, $row['cells'][0]['income']);
        $this->assertCount(3, $row['cells'][0]['bookings']);
        $this->assertSame(6000, $row['cells'][1]['income']);
        $this->assertSame(1750, $row['cells'][1]['service']);
        $this->assertCount(2, $row['cells'][1]['records']);
        $this->assertSame(0, $row['cells'][2]['income']);
        $this->assertSame(12501, $row['income']);
        $this->assertSame(1750, $row['service']);
        $this->assertSame(10751, $row['net']);

        $january = collect($row['cells'][0]['bookings'])->firstWhere('total', 10000);
        $this->assertSame(['days' => 4, 'share' => 4000], ['days' => $january['days'], 'share' => $january['share']]);

        $this->assertSame(0, $idleRow['income']);
        $this->assertTrue($idleRow['is_active']);
        // A retired vehicle stays in the year in which it still cost money.
        $this->assertFalse($retiredRow['is_active']);
        $this->assertSame(200, $retiredRow['cells'][4]['service']);

        $this->assertSame(6501, $sheet['totals']['months'][0]['income']);
        $this->assertSame(4250, $sheet['totals']['months'][1]['net']);
        $this->assertSame(12501, $sheet['totals']['income']);
        $this->assertSame(1950, $sheet['totals']['service']);
        $this->assertSame(10551, $sheet['totals']['net']);

        // Retired vehicles without money in a year are left out of that year.
        $earlier = app(FinanceYearSheet::class)->build(2025, 'scooter');
        $this->assertSame(['Scoopy', 'Idle'], array_column($earlier['rows'], 'name'));

        $all = app(FinanceYearSheet::class)->build(2027, null);
        $this->assertSame(19501, $all['totals']['income']);
    }

    private function booking(Vehicle $vehicle, string $from, string $to, int $total, BookingStatus $status): Booking
    {
        // Confirmed statuses are normally written only by the booking service.
        $booking = app(BookingStatusMutationGuard::class)->run(fn (): Booking => Booking::factory()->create([
            'vehicle_id' => $vehicle->id, 'starts_on' => $from, 'ends_on' => $to, 'status' => $status,
        ]));
        $booking->priceSnapshots()->create([
            'version' => 1, 'total_days' => 1, 'tier_key' => '1d', 'calculated_total' => $total, 'rounded_total' => $total,
            'final_total' => $total, 'currency' => 'THB', 'pricing_source' => 'automatic', 'breakdown' => [], 'calculated_at' => now(),
        ]);

        return $booking;
    }
}
