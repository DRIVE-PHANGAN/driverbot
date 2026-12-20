<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePriceTier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class BookingQuoteConflictsTest extends TestCase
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

    public function test_dates_dialog_checks_real_hand_over_times_and_names_who_is_in_the_way(): void
    {
        $other = Customer::factory()->create(['name' => 'Synthetic Neighbour']);
        $actor = BookingActor::admin($this->admin->id);
        $this->bookings->create(new CreateBookingData(
            customerId: $other->id, vehicleId: $this->vehicle->id, startsOn: '2026-08-10', endsOn: '2026-08-14',
            source: BookingSource::AdminManual, initialStatus: BookingStatus::Approved, pickupTime: '10:00', returnTime: '10:00',
        ), $actor);
        $mine = $this->bookings->create(new CreateBookingData(
            customerId: $this->customer->id, vehicleId: $this->vehicle->id, startsOn: '2026-08-16', endsOn: '2026-08-20',
            source: BookingSource::AdminManual, initialStatus: BookingStatus::Approved, pickupTime: '12:00', returnTime: '12:00',
        ), $actor);
        $quote = fn (array $query) => $this->actingAs($this->admin)
            ->getJson(route('bookings.booking-quote', [$mine, ...$query]))->assertOk();

        // The neighbour returns the bike at 10:00 on the 14th, so a 12:00 pick-up that day is free.
        $quote(['starts_on' => '2026-08-14', 'ends_on' => '2026-08-20', 'pickup_time' => '12:00', 'return_time' => '12:00'])
            ->assertJsonPath('available', true)
            ->assertJsonPath('conflicts', []);

        // A day earlier really overlaps: the dialog names the booking, its status and exact times.
        $quote(['starts_on' => '2026-08-13', 'ends_on' => '2026-08-20', 'pickup_time' => '12:00', 'return_time' => '12:00'])
            ->assertJsonPath('available', false)
            ->assertJsonPath('conflicts.0.customer_name', 'Synthetic Neighbour')
            ->assertJsonPath('conflicts.0.status', 'approved')
            ->assertJsonPath('conflicts.0.starts_at', '2026-08-10 10:00')
            ->assertJsonPath('conflicts.0.ends_at', '2026-08-14 10:00')
            ->assertJsonCount(1, 'conflicts');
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
