<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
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

class BookingReofferTest extends TestCase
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
        $this->vehicle = Vehicle::factory()->create(['name' => 'Synthetic ADV', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->other = Vehicle::factory()->create(['name' => 'Synthetic PCX', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->addPrice($this->vehicle, 300);
        $this->addPrice($this->other, 500);
    }

    public function test_a_request_closed_as_unavailable_gets_a_new_request_with_another_vehicle(): void
    {
        $closed = $this->closedRequest();

        $response = $this->actingAs($this->admin)
            ->post(route('bookings.reoffer', $closed), ['vehicle_id' => $this->other->id, 'price_mode' => 'keep'])
            ->assertSessionHasNoErrors();

        $offer = Booking::query()->whereKeyNot($closed->id)->where('customer_id', $this->customer->id)
            ->where('status', BookingStatus::Pending->value)->sole();
        $response->assertRedirect(route('bookings.show', $offer));

        $this->assertSame($this->other->id, (int) $offer->vehicle_id);
        $this->assertSame('2026-08-10', $offer->starts_on->format('Y-m-d'));
        $this->assertSame('2026-08-12', $offer->ends_on->format('Y-m-d'));
        $this->assertSame(BookingSource::Telegram, $offer->source);
        $this->assertSame(2, (int) $offer->helmets_quantity);
        $this->assertTrue((bool) $offer->delivery_required);
        $this->assertSame('Synthetic Bungalows', $offer->delivery_address);
        $this->assertSame('Natalia Synthetic', $offer->contact_name);
        $this->assertSame('@synthetic_rider', $offer->contact_telegram);
        $this->assertNotNull($offer->pendingExpiresAt());
        // The agreed price of the closed request is kept.
        $this->assertSame(600, (int) $offer->priceSnapshots()->firstOrFail()->final_total);
        $this->assertSame($this->other->id, (int) VehicleOccupancy::query()->where('booking_id', $offer->id)->value('vehicle_id'));

        // The closed request is untouched.
        $closed->refresh();
        $this->assertSame(BookingStatus::CancelledUnavailable, $closed->bookingStatus());
        $this->assertSame($this->vehicle->id, (int) $closed->vehicle_id);

        $audit = AuditLog::query()->where('action', 'booking.reoffered')->sole();
        $this->assertSame((string) $closed->public_id, $audit->subject_id);
        $this->assertSame((string) $offer->public_id, $audit->new_values['booking_public_id']);
        $this->assertSame('keep', $audit->new_values['price_mode']);

        $this->actingAs($this->admin)->get(route('bookings.show', $closed))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('booking.actions.reoffer', true)
                ->where('booking.reoffers.offered.0.public_id', (string) $offer->public_id)
                ->where('booking.reoffers.offered.0.vehicle_name', 'Synthetic PCX'));

        $this->actingAs($this->admin)->get(route('bookings.show', $offer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('booking.actions.reoffer', false)
                ->where('booking.actions.offer_link', true)
                ->where('booking.reoffers.replaces.public_id', (string) $closed->public_id)
                ->where('booking.reoffers.replaces.vehicle_name', 'Synthetic ADV'));
    }

    public function test_the_new_request_can_take_the_new_vehicle_price(): void
    {
        $closed = $this->closedRequest();

        $this->actingAs($this->admin)
            ->post(route('bookings.reoffer', $closed), ['vehicle_id' => $this->other->id, 'price_mode' => 'new'])
            ->assertSessionHasNoErrors();

        $offer = Booking::query()->whereKeyNot($closed->id)->where('vehicle_id', $this->other->id)->sole();
        $this->assertSame(1000, (int) $offer->priceSnapshots()->firstOrFail()->final_total);
    }

    public function test_an_open_booking_cannot_be_reoffered(): void
    {
        $pending = $this->createBooking(BookingStatus::Pending, $this->vehicle);

        $this->actingAs($this->admin)
            ->post(route('bookings.reoffer', $pending), ['vehicle_id' => $this->other->id, 'price_mode' => 'new'])
            ->assertSessionHasErrors('vehicle');

        $this->assertSame(1, Booking::query()->count());
        $this->actingAs($this->admin)->get(route('bookings.show', $pending))
            ->assertInertia(fn (Assert $page) => $page->where('booking.actions.reoffer', false));
    }

    public function test_an_occupied_vehicle_is_rejected_and_no_request_is_created(): void
    {
        $closed = $this->closedRequest();
        $this->createBooking(BookingStatus::Approved, $this->other, '2026-08-11', '2026-08-13');
        $count = Booking::query()->count();

        $this->actingAs($this->admin)
            ->post(route('bookings.reoffer', $closed), ['vehicle_id' => $this->other->id, 'price_mode' => 'new'])
            ->assertSessionHasErrors('vehicle');

        $this->assertSame($count, Booking::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'booking.reoffered')->count());
    }

    public function test_a_closed_request_whose_dates_have_passed_is_not_offered_again(): void
    {
        $closed = $this->closedRequest();
        $this->travelTo(CarbonImmutable::parse('2026-08-11 10:00:00', 'Asia/Bangkok'));

        $this->actingAs($this->admin)->get(route('bookings.show', $closed))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('booking.actions.reoffer', false));
    }

    /** A pending Telegram request loses its vehicle when another rental on it is confirmed. */
    private function closedRequest(): Booking
    {
        $request = $this->bookings->create(new CreateBookingData(
            customerId: $this->customer->id,
            vehicleId: $this->vehicle->id,
            startsOn: '2026-08-10',
            endsOn: '2026-08-12',
            source: BookingSource::Telegram,
            initialStatus: BookingStatus::Pending,
            clientComment: 'Synthetic comment',
            helmetsQuantity: 2,
            deliveryRequired: true,
            deliveryAddress: 'Synthetic Bungalows',
            rentalPolicyOverride: true,
            rentalPolicyOverrideReason: 'Synthetic fixture',
        ), BookingActor::admin($this->admin->id));
        $request->forceFill(['contact_name' => 'Natalia Synthetic', 'contact_telegram' => '@synthetic_rider'])->save();

        $this->createBooking(BookingStatus::Approved, $this->vehicle, '2026-08-10', '2026-08-12');

        $request->refresh();
        $this->assertSame(BookingStatus::CancelledUnavailable, $request->bookingStatus());

        return $request;
    }

    private function createBooking(BookingStatus $status, Vehicle $vehicle, string $startsOn = '2026-08-10', string $endsOn = '2026-08-12'): Booking
    {
        return $this->bookings->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id,
            vehicleId: $vehicle->id,
            startsOn: $startsOn,
            endsOn: $endsOn,
            source: BookingSource::AdminManual,
            initialStatus: $status,
            rentalPolicyOverride: true,
            rentalPolicyOverrideReason: 'Synthetic fixture',
        ), BookingActor::admin($this->admin->id));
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
