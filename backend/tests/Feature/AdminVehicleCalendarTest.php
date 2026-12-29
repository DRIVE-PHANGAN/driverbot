<?php

namespace Tests\Feature;

use App\Domain\Availability\Enums\OccupancyType;
use App\Domain\Availability\Presenters\AdminVehicleCalendar;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Models\Booking;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminVehicleCalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_booking_page_calendar_shows_this_booking_taken_requested_and_free_days(): void
    {
        $vehicle = Vehicle::factory()->create();
        $booking = $this->booking(['vehicle_id' => $vehicle->id, 'status' => BookingStatus::Pending,
            'starts_on' => '2027-01-18', 'ends_on' => '2027-01-23']);
        $other = $this->booking(['vehicle_id' => $vehicle->id, 'status' => BookingStatus::Pending,
            'starts_on' => '2027-01-26', 'ends_on' => '2027-01-28']);
        VehicleOccupancy::query()->create(['vehicle_id' => $vehicle->id, 'booking_id' => $other->id, 'type' => OccupancyType::Booking,
            'starts_on' => '2027-01-26', 'ends_on' => '2027-01-28', 'blocks_availability' => true]);
        VehicleOccupancy::query()->create(['vehicle_id' => $vehicle->id, 'type' => OccupancyType::Maintenance,
            'starts_on' => '2027-01-20', 'ends_on' => '2027-01-20', 'blocks_availability' => true]);
        $request = $this->booking(['vehicle_id' => $vehicle->id, 'status' => BookingStatus::Pending,
            'starts_on' => '2027-02-02', 'ends_on' => '2027-02-04']);

        $calendar = app(AdminVehicleCalendar::class)->forBooking($booking->refresh());
        $days = collect($calendar['days'])->keyBy('date');

        $this->assertSame('2027-01-01', $calendar['from']);
        $this->assertSame('2027-02-28', $calendar['to']);
        $this->assertSame('this', $days['2027-01-18']['state']);
        $this->assertSame('conflict', $days['2027-01-20']['state']);
        $this->assertSame('busy', $days['2027-01-27']['state']);
        $this->assertSame($other->public_id, $days['2027-01-27']['booking']);
        $this->assertSame('request', $days['2027-02-03']['state']);
        $this->assertSame($request->public_id, $days['2027-02-03']['booking']);
        $this->assertSame('free', $days['2027-01-10']['state']);
    }

    /** @param array<string, mixed> $attributes */
    private function booking(array $attributes): Booking
    {
        return app(BookingStatusMutationGuard::class)->run(fn (): Booking => Booking::factory()->create($attributes));
    }
}
