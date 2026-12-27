<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Finance\Queries\FinanceYearSheet;
use App\Domain\Finance\Services\FinanceLedger;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Booking;
use App\Models\FinanceAsset;
use App\Models\FinanceEntry;
use App\Models\FinanceGroup;
use App\Models\User;
use App\Models\Vehicle;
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
        $this->expense($scooter, '2027-02-03', 'Oil', 450);
        $this->expense($scooter, '2027-02-20', 'Tyre', 1300);
        $this->expense($scooter, '2026-12-31', 'Last year', 999);
        $this->expense($retired, '2027-05-01', 'Sold check', 200);

        app(FinanceLedger::class)->ensureVehicleRows();
        $sheet = app(FinanceYearSheet::class)->build(2027, 'scooter', FinanceYearSheet::GROUP_ALL);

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

    public function test_delivery_fees_count_as_booking_income(): void
    {
        $scooter = Vehicle::factory()->create(['name' => 'Scoopy']);
        // Ten rental days, four in January and six in February; 600 THB delivery on top.
        $booking = $this->booking($scooter, '2027-01-28', '2027-02-07', 10000, BookingStatus::Completed);
        $booking->forceFill(['delivery_start_fee_thb' => 300, 'delivery_finish_fee_thb' => 300])->save();

        app(FinanceLedger::class)->ensureVehicleRows();
        $sheet = app(FinanceYearSheet::class)->build(2027, 'scooter', FinanceYearSheet::GROUP_ALL);
        $row = $sheet['rows'][0];

        $this->assertSame(4240, $row['cells'][0]['income']);
        $this->assertSame(6360, $row['cells'][1]['income']);
        $this->assertSame(10600, $row['income']);
        $line = $row['cells'][0]['bookings'][0];
        $this->assertSame(['total' => 10600, 'delivery' => 600, 'share' => 4240], ['total' => $line['total'], 'delivery' => $line['delivery'], 'share' => $line['share']]);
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

    public function test_groups_keep_partner_rows_out_of_the_owner_sheet(): void
    {
        $mine = Vehicle::factory()->create(['name' => 'Mine', 'sort_order' => 1]);
        $partners = Vehicle::factory()->create(['name' => 'Partners', 'sort_order' => 2]);
        $this->booking($mine, '2027-03-01', '2027-03-03', 2000, BookingStatus::Completed);
        $this->booking($partners, '2027-03-01', '2027-03-03', 5000, BookingStatus::Completed);
        app(FinanceLedger::class)->ensureVehicleRows();

        $partnerGroup = FinanceGroup::query()->create(['name' => 'Partner', 'in_owner_balance' => false, 'owner_share_percent' => 0, 'sort_order' => 10]);
        FinanceAsset::query()->where('vehicle_id', $partners->id)->update(['finance_group_id' => $partnerGroup->id]);
        $extra = FinanceAsset::query()->create(['finance_group_id' => FinanceGroup::query()->min('id'), 'kind' => 'general', 'label' => 'EXTRA', 'sort_order' => 999]);
        FinanceEntry::query()->create(['finance_asset_id' => $extra->id, 'entry_on' => '2027-03-15', 'direction' => 'expense', 'category' => 'ads', 'amount_thb' => 300]);
        FinanceEntry::query()->create(['finance_asset_id' => $extra->id, 'entry_on' => '2027-03-20', 'direction' => 'income', 'category' => 'rental_offline', 'amount_thb' => 700, 'note' => 'Cash']);
        // A sold bike that is no longer in the fleet, bought this year.
        $sold = FinanceAsset::query()->create(['finance_group_id' => FinanceGroup::query()->min('id'), 'kind' => 'vehicle', 'label' => 'GPX SOLD', 'purchase_price_thb' => 30000, 'purchased_on' => '2027-02-10', 'sold_on' => '2027-09-01', 'sort_order' => 500]);

        $owner = app(FinanceYearSheet::class)->build(2027);
        $this->assertSame(['Mine', 'GPX SOLD', 'EXTRA'], array_column($owner['rows'], 'name'));
        $this->assertSame(2700, $owner['totals']['income']);
        $this->assertSame(30300, $owner['totals']['service']);
        $this->assertSame('purchase', $owner['rows'][1]['cells'][1]['records'][0]['category']);
        $this->assertFalse($owner['rows'][1]['is_active']);
        $this->assertSame('Cash', $owner['rows'][2]['cells'][2]['income_entries'][0]['description']);

        $partner = app(FinanceYearSheet::class)->build(2027, null, (string) $partnerGroup->id);
        $this->assertSame(['Partners'], array_column($partner['rows'], 'name'));
        $this->assertSame(5000, $partner['totals']['income']);

        $everything = app(FinanceYearSheet::class)->build(2027, null, FinanceYearSheet::GROUP_ALL);
        $this->assertSame(7700, $everything['totals']['income']);
        // Rows without a fleet vehicle have no type, so a type filter leaves them out.
        $this->assertSame(['Mine'], array_column(app(FinanceYearSheet::class)->build(2027, 'scooter')['rows'], 'name'));
        // The sold bike is gone from the years after it was sold.
        $this->assertNotContains('GPX SOLD', array_column(app(FinanceYearSheet::class)->build(2028)['rows'], 'name'));
    }

    private function expense(Vehicle $vehicle, string $date, string $note, int $amount): void
    {
        app(FinanceLedger::class)->ensureVehicleRows();
        FinanceEntry::query()->create([
            'finance_asset_id' => FinanceAsset::query()->where('vehicle_id', $vehicle->id)->value('id'),
            'entry_on' => $date, 'direction' => 'expense', 'category' => 'service', 'amount_thb' => $amount, 'note' => $note,
        ]);
    }
}
