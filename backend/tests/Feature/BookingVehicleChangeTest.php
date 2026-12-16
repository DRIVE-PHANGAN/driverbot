<?php

namespace Tests\Feature;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingVehicleData;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarEventType;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GoogleCalendarEvent;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use App\Models\VehiclePriceTier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class BookingVehicleChangeTest extends TestCase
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

    public function test_admin_moves_a_booking_to_a_free_vehicle_and_keeps_the_agreed_price(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $snapshots = $booking->priceSnapshots()->count();

        $this->actingAs($this->admin)
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->other->id, 'price_mode' => 'keep'])
            ->assertRedirect(route('bookings.show', $booking))
            ->assertSessionHasNoErrors();

        $booking->refresh();
        $this->assertSame($this->other->id, (int) $booking->vehicle_id);
        $this->assertSame($snapshots, $booking->priceSnapshots()->count());
        $this->assertSame(600, (int) $booking->priceSnapshots()->firstOrFail()->final_total);
        $this->assertSame($this->other->id, (int) VehicleOccupancy::query()->where('booking_id', $booking->id)->value('vehicle_id'));
        $audit = AuditLog::query()->where('action', 'booking.vehicle_changed')->sole();
        $this->assertSame($this->admin->id, (int) $audit->actor_admin_id);
        $this->assertSame('Synthetic Click', $audit->old_values['vehicle_name']);
        $this->assertSame('Synthetic PCX', $audit->new_values['vehicle_name']);
        $this->assertSame('keep', $audit->new_values['price_mode']);

        // The old vehicle is free again for the same dates.
        $this->assertTrue(app(BookingAvailabilityService::class)
            ->isAvailable($this->vehicle, '2026-08-10', '2026-08-12'));

        $this->actingAs($this->admin)->get(route('bookings.show', $booking))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('booking.vehicle.name', 'Synthetic PCX')
                ->where('booking.actions.change_vehicle', true)
                ->where('booking.vehicle_changes.0.from', 'Synthetic Click')
                ->where('booking.vehicle_changes.0.to', 'Synthetic PCX')
                ->where('booking.vehicle_changes.0.price_mode', 'keep')
                ->where('booking.vehicle_changes.0.final_total', 600));
    }

    public function test_admin_can_accept_the_new_vehicle_price(): void
    {
        $booking = $this->createBooking(BookingStatus::Active);

        $this->actingAs($this->admin)
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->other->id, 'price_mode' => 'new'])
            ->assertSessionHasNoErrors();

        $booking->refresh();
        $this->assertSame(1000, (int) $booking->priceSnapshots()->firstOrFail()->final_total);
        $this->assertSame(BookingStatus::Active, $booking->bookingStatus());
        $audit = AuditLog::query()->where('action', 'booking.vehicle_changed')->sole();
        $this->assertSame(600, $audit->old_values['final_total']);
        $this->assertSame(1000, $audit->new_values['final_total']);
    }

    public function test_options_offer_only_free_vehicles_in_service_with_a_quote(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $busy = Vehicle::factory()->create(['name' => 'Busy', 'is_active' => true]);
        $this->addPrice($busy, 400);
        $this->createBooking(BookingStatus::Approved, $busy, '2026-08-11', '2026-08-11');
        Vehicle::factory()->create(['name' => 'Inactive', 'is_active' => false]);
        Vehicle::factory()->create(['name' => 'Archived', 'is_active' => true])->forceFill(['archived_at' => now()])->save();
        $unpriced = Vehicle::factory()->create(['name' => 'Unpriced', 'is_active' => true]);

        $vehicles = $this->actingAs($this->admin)
            ->getJson(route('bookings.vehicle-options', $booking))
            ->assertOk()
            ->json('data');

        $byName = collect($vehicles)->keyBy('name');
        $this->assertEqualsCanonicalizing(['Synthetic PCX', 'Unpriced'], $byName->keys()->all());
        $this->assertSame(1000, $byName['Synthetic PCX']['quote']['final_total']);
        $this->assertNull($byName['Unpriced']['quote']);
        $this->assertSame($unpriced->id, $byName['Unpriced']['id']);
    }

    public function test_an_occupied_vehicle_is_rejected_and_nothing_changes(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $this->createBooking(BookingStatus::Approved, $this->other, '2026-08-12', '2026-08-14');

        $this->actingAs($this->admin)
            ->from(route('bookings.show', $booking))
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->other->id, 'price_mode' => 'new'])
            ->assertSessionHasErrors('vehicle');

        $this->assertSame($this->vehicle->id, (int) $booking->refresh()->vehicle_id);
        $this->assertSame(1, $booking->priceSnapshots()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'booking.vehicle_changed')->count());
    }

    public function test_closed_bookings_and_the_same_vehicle_are_rejected(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $this->actingAs($this->admin)
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->vehicle->id, 'price_mode' => 'keep'])
            ->assertSessionHasErrors('vehicle');

        $this->bookings->cancelByAdmin($booking, BookingActor::admin($this->admin->id), 'Synthetic cancellation');
        $this->actingAs($this->admin)
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->other->id, 'price_mode' => 'keep'])
            ->assertSessionHasErrors('vehicle');
        $this->assertSame($this->vehicle->id, (int) $booking->refresh()->vehicle_id);
    }

    public function test_operator_cannot_change_the_vehicle_or_see_the_vehicle_quotes(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $operator = User::factory()->create(['role' => 'booking_reviewer']);

        $this->actingAs($operator)->getJson(route('bookings.vehicle-options', $booking))->assertForbidden();
        $this->actingAs($operator)
            ->patch(route('bookings.vehicle.update', $booking), ['vehicle_id' => $this->other->id, 'price_mode' => 'keep'])
            ->assertForbidden();
        $this->actingAs($operator)->get(route('bookings.show', $booking))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('booking.actions.change_vehicle', false)
                ->missing('booking.vehicle_changes'));
        $this->assertSame($this->vehicle->id, (int) $booking->refresh()->vehicle_id);
    }

    public function test_confirmed_move_closes_overlapping_requests_on_the_new_vehicle(): void
    {
        $booking = $this->createBooking(BookingStatus::Approved);
        $request = $this->bookings->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id, vehicleId: $this->other->id,
            startsOn: '2026-08-11', endsOn: '2026-08-13', source: BookingSource::Telegram,
            initialStatus: BookingStatus::Pending, termsAcceptedAt: now(), termsVersion: 'synthetic',
        ), BookingActor::admin($this->admin->id));

        $this->bookings->changeVehicle($booking, new ChangeBookingVehicleData($this->other->id, false),
            BookingActor::admin($this->admin->id));

        $this->assertSame(BookingStatus::CancelledUnavailable, $request->refresh()->bookingStatus());
    }

    public function test_vehicle_change_refreshes_both_google_calendar_events(): void
    {
        config(['google_calendar.enabled' => true, 'google_calendar.driver' => 'local']);
        config()->set('google_calendar.calendars.pickup', 'test-pickup-calendar');
        config()->set('google_calendar.calendars.return', 'test-return-calendar');
        $booking = $this->createBooking(BookingStatus::Approved);
        $before = $this->revisions($booking);

        $this->bookings->changeVehicle($booking, new ChangeBookingVehicleData($this->other->id, false),
            BookingActor::admin($this->admin->id));

        $after = $this->revisions($booking);
        foreach (GoogleCalendarEventType::cases() as $type) {
            $this->assertSame($before[$type->value] + 1, $after[$type->value]);
        }
    }

    /** @return array<string, int> */
    private function revisions(Booking $booking): array
    {
        return GoogleCalendarEvent::query()->where('booking_id', $booking->id)
            ->pluck('last_requested_revision', 'event_type')->map(fn ($value): int => (int) $value)->all();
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

    private function addPrice(Vehicle $vehicle, int $packageTotal): void
    {
        $season = PricingSeason::query()->where('key', PricingSeasonKey::Low->value)->firstOrFail();
        $tier = PricingTier::OneDay;
        VehiclePriceTier::query()->create([
            'vehicle_id' => $vehicle->id,
            'pricing_season_id' => $season->id,
            'tier_key' => $tier,
            'min_days' => $tier->minimumDays(),
            'max_days' => $tier->maximumDays(),
            'anchor_days' => $tier->anchorDays(),
            'package_total' => $packageTotal,
            'daily_rate' => (string) BigDecimal::of($packageTotal)->dividedBy($tier->anchorDays(), 6, RoundingMode::HalfUp),
            'currency' => 'THB',
            'is_active' => true,
        ]);
    }
}
