<?php

namespace Tests\Feature;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Data\SwapBookingVehicleData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePriceTier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class BookingVehicleSwapTest extends TestCase
{
    use RefreshDatabase;

    private BookingService $bookings;

    private User $admin;

    private Customer $customer;

    private Vehicle $vehicle;

    private Vehicle $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00:00', 'Asia/Bangkok'));
        $this->seed();
        PricingCalendarSetup::activate();
        $this->bookings = app(BookingService::class);
        $this->admin = User::factory()->create();
        $this->customer = Customer::factory()->create(['name' => 'Synthetic Rider']);
        $this->vehicle = Vehicle::factory()->create(['name' => 'Synthetic Click', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->other = Vehicle::factory()->create(['name' => 'Synthetic PCX', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->addPrice($this->vehicle, 300);
        $this->addPrice($this->other, 500);
    }

    public function test_swap_cuts_the_booking_and_continues_it_on_the_new_bike_with_the_total_split(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved, endsOn: '2026-08-20');
        $total = (int) $booking->priceSnapshots()->firstOrFail()->final_total;

        $response = $this->actingAs($this->admin)
            ->post(route('bookings.swap', $booking), ['vehicle_id' => $this->other->id, 'swap_on' => '2026-08-14', 'swap_time' => '12:00'])
            ->assertSessionHasNoErrors();

        $booking->refresh();
        $next = Booking::query()->where('swapped_from_booking_id', $booking->id)->sole();
        $response->assertRedirect(route('bookings.show', $next));

        $this->assertSame('2026-08-14', $booking->ends_on->format('Y-m-d'));
        $this->assertSame('12:00:00', $booking->getRawOriginal('return_time'));
        $this->assertSame($this->vehicle->id, (int) $booking->vehicle_id);
        $this->assertSame($this->other->id, (int) $next->vehicle_id);
        $this->assertSame('2026-08-14', $next->starts_on->format('Y-m-d'));
        $this->assertSame('12:00:00', $next->getRawOriginal('pickup_time'));
        $this->assertSame('2026-08-20', $next->ends_on->format('Y-m-d'));
        $this->assertSame(BookingStatus::Approved, $next->bookingStatus());
        $this->assertSame($booking->customer_id, $next->customer_id);

        // 4 of 10 days on the first bike, 6 on the second; together the agreed total.
        $first = (int) $booking->priceSnapshots()->firstOrFail()->final_total;
        $second = (int) $next->priceSnapshots()->firstOrFail()->final_total;
        $this->assertSame((int) round($total * 4 / 10), $first);
        $this->assertSame($total, $first + $second);

        // Each bike is busy only for its own part.
        $availability = app(BookingAvailabilityService::class);
        $this->assertTrue($availability->isAvailable($this->vehicle, '2026-08-15', '2026-08-19'));
        $this->assertFalse($availability->isAvailable($this->other, '2026-08-15', '2026-08-19'));
        $this->assertTrue($availability->isAvailable($this->other, '2026-08-10', '2026-08-13'));

        $audit = AuditLog::query()->where('action', 'booking.vehicle_swapped')->sole();
        $this->assertSame((string) $next->public_id, $audit->new_values['next_booking_public_id']);
        $this->assertSame('Synthetic PCX', $audit->new_values['next_vehicle_name']);

        foreach ([$booking, $next] as $piece) {
            $this->actingAs($this->admin)->get(route('bookings.show', $piece))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('booking.swap_chain.total.final_total', $total)
                    ->where('booking.swap_chain.starts_on', '2026-08-10')
                    ->where('booking.swap_chain.ends_on', '2026-08-20')
                    ->where('booking.swap_chain.bookings.0.vehicle_name', 'Synthetic Click')
                    ->where('booking.swap_chain.bookings.1.vehicle_name', 'Synthetic PCX')
                    ->where('booking.swap_chain.bookings.0.current', (int) $piece->id === (int) $booking->id));
        }
    }

    public function test_swap_options_list_only_bikes_free_from_the_swap_to_the_return(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved, endsOn: '2026-08-20');
        $this->createBooking(BookingStatus::Approved, $this->other, '2026-08-16', '2026-08-18');
        $third = Vehicle::factory()->create(['name' => 'Synthetic ADV', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->addPrice($third, 400);

        $names = $this->actingAs($this->admin)
            ->getJson(route('bookings.swap-options', [$booking, 'swap_on' => '2026-08-14', 'swap_time' => '12:00']))
            ->assertOk()->json('data.*.name');
        $this->assertContains('Synthetic ADV', $names);
        $this->assertNotContains('Synthetic PCX', $names);
        $this->assertNotContains('Synthetic Click', $names);

        // After the PCX is free again, it can take the last days.
        $names = $this->actingAs($this->admin)
            ->getJson(route('bookings.swap-options', [$booking, 'swap_on' => '2026-08-19', 'swap_time' => '12:00']))
            ->assertOk()->json('data.*.name');
        $this->assertContains('Synthetic PCX', $names);
    }

    public function test_swap_is_refused_outside_the_rental_for_busy_bikes_and_for_pending_requests(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved, endsOn: '2026-08-20');
        $this->createBooking(BookingStatus::Approved, $this->other, '2026-08-16', '2026-08-18');
        $actor = BookingActor::admin($this->admin->id);

        foreach (['2026-08-10', '2026-08-20', '2026-08-25'] as $day) {
            try {
                $this->bookings->swapVehicleFromDate($booking, new SwapBookingVehicleData($this->other->id, $day, '12:00'), $actor);
                $this->fail("Swap on {$day} should be refused.");
            } catch (BookingException $exception) {
                $this->assertSame('invalid_swap_date', $exception->errorCode);
            }
        }

        $this->expectException(BookingException::class);
        try {
            $this->bookings->swapVehicleFromDate($booking, new SwapBookingVehicleData($this->other->id, '2026-08-14', '12:00'), $actor);
        } finally {
            $booking->refresh();
            $this->assertSame('2026-08-20', $booking->ends_on->format('Y-m-d'));
            $this->assertFalse(Booking::query()->where('swapped_from_booking_id', $booking->id)->exists());
        }
    }

    public function test_pending_request_cannot_be_swapped(): void
    {
        $booking = $this->createBooking(BookingStatus::Pending, endsOn: '2026-08-20');

        $this->actingAs($this->admin)->get(route('bookings.show', $booking))
            ->assertInertia(fn (Assert $page) => $page->where('booking.actions.swap_vehicle', false)->where('booking.swap_chain', null));

        $this->actingAs($this->admin)
            ->post(route('bookings.swap', $booking), ['vehicle_id' => $this->other->id, 'swap_on' => '2026-08-14', 'swap_time' => '12:00'])
            ->assertSessionHasErrors('vehicle');
    }

    public function test_a_swap_that_already_happened_continues_an_active_rental(): void
    {
        $booking = $this->createBooking(BookingStatus::Active, startsOn: '2026-08-01', endsOn: '2026-08-10');
        $this->travelTo(CarbonImmutable::parse('2026-08-05 15:00:00', 'Asia/Bangkok'));

        $next = $this->bookings->swapVehicleFromDate($booking, new SwapBookingVehicleData($this->other->id, '2026-08-04', '11:00'), BookingActor::admin($this->admin->id));

        $this->assertSame(BookingStatus::Active, $next->bookingStatus());
        $this->assertSame('2026-08-04', $booking->refresh()->ends_on->format('Y-m-d'));
        $this->assertSame($booking->id, (int) $next->swapped_from_booking_id);
    }

    private function createBooking(BookingStatus $status, ?Vehicle $vehicle = null, string $startsOn = '2026-08-10', string $endsOn = '2026-08-12'): Booking
    {
        $booking = $this->bookings->create(new CreateBookingData(
            customerId: $this->customer->id,
            vehicleId: ($vehicle ?? $this->vehicle)->id,
            startsOn: $startsOn,
            endsOn: $endsOn,
            source: BookingSource::AdminManual,
            initialStatus: $status === BookingStatus::Active ? BookingStatus::Approved : $status,
            rentalPolicyOverride: true,
            rentalPolicyOverrideReason: 'Synthetic fixture',
        ), BookingActor::admin($this->admin->id));

        return $status === BookingStatus::Active
            ? $this->bookings->activate($booking, BookingActor::admin($this->admin->id))
            : $booking;
    }

    /** $dailyRate per day for short (1-6 days) and weekly (7-13 days) rentals. */
    private function addPrice(Vehicle $vehicle, int $dailyRate): void
    {
        $season = PricingSeason::query()->where('key', PricingSeasonKey::Low->value)->firstOrFail();
        foreach ([PricingTier::OneDay, PricingTier::SevenDays] as $tier) {
            VehiclePriceTier::query()->create([
                'vehicle_id' => $vehicle->id,
                'pricing_season_id' => $season->id,
                'tier_key' => $tier,
                'min_days' => $tier->minimumDays(),
                'max_days' => $tier->maximumDays(),
                'anchor_days' => $tier->anchorDays(),
                'package_total' => $dailyRate * $tier->anchorDays(),
                'daily_rate' => (string) $dailyRate,
                'currency' => 'THB',
                'is_active' => true,
            ]);
        }
    }
}
