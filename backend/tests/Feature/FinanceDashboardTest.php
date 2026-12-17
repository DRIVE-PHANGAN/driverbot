<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Finance\Queries\VehicleFinanceReport;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FinanceDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_login(): void
    {
        $this->get('/finance')->assertRedirect(route('login'));
    }

    public function test_full_administrators_without_the_right_are_refused(): void
    {
        $admin = User::factory()->create();

        $this->actingAs($admin)->get('/finance')->assertForbidden();
        $this->actingAs($admin)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('adminCapabilities.view_finance', false));
    }

    public function test_booking_reviewers_are_refused_even_with_the_flag(): void
    {
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $reviewer->forceFill(['can_view_finance' => true])->save();

        $this->actingAs($reviewer)->get('/finance')->assertForbidden();
    }

    public function test_the_right_cannot_be_mass_assigned(): void
    {
        $admin = User::factory()->create();
        $admin->fill(['can_view_finance' => true])->save();

        $this->assertFalse($admin->fresh()->can_view_finance);
    }

    public function test_the_command_grants_and_revokes_access(): void
    {
        $owner = User::factory()->create();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);

        $this->artisan('admin:finance-access', ['email' => $owner->email])->assertSuccessful();
        $this->assertTrue($owner->fresh()->can_view_finance);
        $this->actingAs($owner->fresh())->withSession(['auth.password_confirmed_at' => time()])->get('/finance')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('finance/Index')
                ->where('adminCapabilities.view_finance', true)
                ->where('filters.type', 'scooter'));

        $this->artisan('admin:finance-access', ['email' => $reviewer->email])->assertFailed();
        $this->assertFalse($reviewer->fresh()->can_view_finance);

        $this->artisan('admin:finance-access', ['email' => $owner->email, '--revoke' => true])->assertSuccessful();
        $this->actingAs($owner->fresh())->get('/finance')->assertForbidden();
    }

    public function test_revenue_is_prorated_to_the_days_inside_the_period(): void
    {
        $scooter = Vehicle::factory()->create(['name' => 'Scoopy']);
        $idle = Vehicle::factory()->create(['name' => 'Idle']);
        $car = Vehicle::factory()->create(['type' => VehicleType::Car]);

        // Ten rental days, four of them in January: 28 Jan - 7 Feb.
        $this->booking($scooter, '2027-01-28', '2027-02-07', 10000, BookingStatus::Completed, ['incident_amount_thb' => 500]);
        // Fully inside January and not started yet.
        $this->booking($scooter, '2027-01-10', '2027-01-15', 2500, BookingStatus::Approved);
        // Money that never happened must not count.
        $this->booking($scooter, '2027-01-20', '2027-01-25', 9999, BookingStatus::Cancelled);
        $this->booking($scooter, '2027-01-20', '2027-01-25', 9999, BookingStatus::Pending);
        $this->booking($car, '2027-01-05', '2027-01-06', 7000, BookingStatus::Completed);
        VehicleOccupancy::query()->create([
            'vehicle_id' => $idle->id, 'type' => 'maintenance', 'starts_on' => '2027-01-30', 'ends_on' => '2027-02-02',
            'blocks_availability' => true, 'label' => 'Service',
        ]);

        $report = app(VehicleFinanceReport::class)->build(
            CarbonImmutable::parse('2027-01-01', 'UTC'), CarbonImmutable::parse('2027-01-31', 'UTC'), 'scooter',
        );

        $this->assertSame(31, $report['period']['days']);
        $this->assertCount(2, $report['vehicles']);
        $first = $report['vehicles'][0];
        $this->assertSame('Scoopy', $first['name']);
        $this->assertSame(6500, $first['revenue']);
        $this->assertSame(2500, $first['upcoming_revenue']);
        $this->assertSame(9, $first['rented_days']);
        $this->assertSame(2, $first['bookings']);
        $this->assertSame(722, $first['average_per_day']);
        $this->assertSame(29.0, $first['utilization']);
        // The damaged rental was returned in February, so January carries no incident.
        $this->assertSame(0, $first['incidents']);
        $this->assertSame(2, $report['vehicles'][1]['maintenance_days']);
        $this->assertSame(0, $report['vehicles'][1]['revenue']);
        $this->assertSame(6500, $report['totals']['revenue']);
        $this->assertSame(2, $report['totals']['vehicles']);
        $this->assertSame(14.5, $report['totals']['utilization']);

        $february = app(VehicleFinanceReport::class)->build(
            CarbonImmutable::parse('2027-02-01', 'UTC'), CarbonImmutable::parse('2027-02-28', 'UTC'), null,
        );
        $this->assertSame(6000, $february['totals']['revenue']);
        $this->assertSame(500, $february['totals']['incidents']);
        $this->assertCount(3, $february['vehicles']);
    }

    /** @param array<string, mixed> $extra */
    public function test_purchase_and_service_records_are_owner_only_and_feed_the_report(): void
    {
        $this->seed();
        $owner = User::factory()->create();
        $owner->forceFill(['can_view_finance' => true])->save();
        $other = User::factory()->create();
        $scooter = Vehicle::factory()->create(['name' => 'Scoopy']);
        $this->booking($scooter, '2027-01-10', '2027-01-20', 10000, BookingStatus::Completed);

        $this->actingAs($other)->put("/finance/vehicles/{$scooter->id}/purchase", ['purchase_price_thb' => 1])->assertForbidden();
        $this->actingAs($other)->post("/finance/vehicles/{$scooter->id}/service-records", [
            'performed_on' => '2027-01-12', 'description' => 'Oil', 'cost_thb' => 1,
        ])->assertForbidden();

        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->put("/finance/vehicles/{$scooter->id}/purchase", [
            'purchase_price_thb' => 40000, 'purchased_on' => '2027-01-05',
        ])->assertRedirect();
        $this->post("/finance/vehicles/{$scooter->id}/service-records", [
            'performed_on' => '2027-01-12', 'description' => 'Oil and filter', 'cost_thb' => 650,
        ])->assertRedirect();
        $this->post("/finance/vehicles/{$scooter->id}/service-records", [
            'performed_on' => '2026-11-02', 'description' => 'Tyres', 'cost_thb' => 1350,
        ])->assertRedirect();
        $this->post("/finance/vehicles/{$scooter->id}/service-records", [
            'performed_on' => '2027-01-12', 'description' => '', 'cost_thb' => -5,
        ])->assertSessionHasErrors(['description', 'cost_thb']);

        $report = app(VehicleFinanceReport::class)->build(
            CarbonImmutable::parse('2027-01-01', 'UTC'), CarbonImmutable::parse('2027-01-31', 'UTC'), 'scooter',
        );
        $row = $report['vehicles'][0];
        $this->assertSame(40000, $row['purchase_price']);
        $this->assertSame(650, $row['service_cost']);
        $this->assertSame(9350, $row['net']);
        $this->assertSame(2000, $row['lifetime_service_cost']);
        $this->assertSame(10000, $row['lifetime_revenue']);
        // (10000 earned - 2000 service) of 40000 paid.
        $this->assertSame(20.0, $row['payback']);
        $this->assertCount(2, $row['service_records']);
        $this->assertSame(40000, $report['totals']['purchases']);
        $this->assertSame(40650, $report['totals']['expenses']);
        $this->assertSame(-30650, $report['totals']['net']);
        $this->assertSame(2027, $report['year']);
        $this->assertSame(10000, $report['months'][0]['revenue']);
        $this->assertSame(0, $report['months'][1]['revenue']);
        $this->assertContains($report['months'][0]['season'], ['high', 'middle', 'low']);

        $recordId = $row['service_records'][0]['id'];
        $this->actingAs($other)->delete("/finance/service-records/{$recordId}")->assertForbidden();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->delete("/finance/service-records/{$recordId}")->assertRedirect();
        $this->assertDatabaseMissing('vehicle_service_records', ['id' => $recordId]);
    }

    private function booking(Vehicle $vehicle, string $from, string $to, int $total, BookingStatus $status, array $extra = []): Booking
    {
        // Confirmed statuses are normally written only by the booking service.
        $booking = app(BookingStatusMutationGuard::class)->run(function () use ($vehicle, $from, $to, $status, $extra): Booking {
            $booking = Booking::factory()->create(['vehicle_id' => $vehicle->id, 'starts_on' => $from, 'ends_on' => $to, 'status' => $status]);
            if ($extra !== []) {
                $booking->forceFill($extra)->save();
            }

            return $booking;
        });
        $booking->priceSnapshots()->create([
            'version' => 1, 'total_days' => 1, 'tier_key' => '1d', 'calculated_total' => $total, 'rounded_total' => $total,
            'final_total' => $total, 'currency' => 'THB', 'pricing_source' => 'automatic', 'breakdown' => [], 'calculated_at' => now(),
        ]);

        return $booking;
    }
}
