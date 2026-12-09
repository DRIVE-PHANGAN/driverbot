<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Services\VehiclePricingService;
use App\Models\Booking;
use App\Models\BookingOfferLink;
use App\Models\Customer;
use App\Models\NotificationOutbox;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class BookingOfferLinkTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    private User $admin;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00', 'Asia/Bangkok'));
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.accepting_requests' => true, 'website.terms_version' => 'TEST-1',
            'website.demo' => false, 'website.indexable' => false,
            'website.policies.terms.en' => 'Test terms', 'website.policies.privacy.en' => 'Test privacy',
            'website.policies.terms.ru' => 'Test terms', 'website.policies.privacy.ru' => 'Test privacy',
            'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => '-100500',
        ]);
        $this->seed();
        PricingCalendarSetup::activate();
        $this->vehicle = Vehicle::factory()->create(['name' => 'Click 125cc, Black, 2023', 'is_active' => true, 'is_visible_for_booking' => true]);
        $this->admin = User::factory()->create();
        $this->customer = Customer::factory()->create(['name' => 'Anna Test', 'locale' => 'ru']);
        $prices = $enabled = [];
        foreach (['high', 'middle', 'low'] as $season) {
            foreach (['1d', '7d', '14d', '21d', 'month'] as $tier) {
                $prices[$season][$tier] = 1500;
                $enabled[$season][$tier] = true;
            }
        }
        app(VehiclePricingService::class)->replaceMatrix($this->vehicle, $prices, $enabled);
    }

    public function test_admin_creates_link_and_customer_confirms_booking(): void
    {
        $booking = $this->request();
        $url = $this->issue($booking);
        $this->assertStringStartsWith('https://rent.example.invalid/ru/offer/', $url);
        $path = (string) parse_url($url, PHP_URL_PATH);

        $this->get($path)->assertOk()->assertSee('Click 125cc, Black, 2023')->assertSee('Anna Test')
            ->assertSee('data-offer-confirm', false)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());

        $this->post($path, ['terms_version' => 'TEST-1'])->assertSessionHasErrors('terms_accepted');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());

        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1'])->assertRedirect($path)->assertSessionHas('offer_confirmed');
        $booking->refresh();
        $this->assertSame(BookingStatus::Approved, $booking->bookingStatus());
        $this->assertSame('TEST-1', $booking->terms_version);
        $this->assertNotNull($booking->terms_accepted_at);
        $this->assertTrue($booking->occupancy->blocks_availability);
        $this->assertDatabaseHas('booking_status_history', ['booking_id' => $booking->id, 'to_status' => 'approved', 'actor_type' => 'customer']);
        $this->assertNotNull(BookingOfferLink::query()->where('booking_id', $booking->id)->value('confirmed_at'));
        $this->assertTrue(NotificationOutbox::query()->where('event_type', 'booking.confirmed_by_client')->exists());

        $this->get($path)->assertOk()->assertSee('data-offer-state="confirmed"', false)->assertDontSee('data-offer-confirm', false);
        // A repeated submit is harmless.
        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1'])->assertSessionHasNoErrors();
    }

    public function test_vehicle_taken_by_someone_else_keeps_request_pending(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $other = $this->request('2026-08-11', '2026-08-13');
        app(BookingService::class)->approve($other, BookingActor::admin($this->admin->id));

        // Approving the competing request closes this one, so the link no longer offers confirmation.
        $this->assertSame(BookingStatus::CancelledUnavailable, $booking->refresh()->bookingStatus());
        $this->get($path)->assertOk()->assertSee('data-offer-state="closed"', false)->assertDontSee('data-offer-confirm', false);
        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1'])->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::CancelledUnavailable, $booking->refresh()->bookingStatus());
    }

    public function test_new_link_replaces_old_one_and_unknown_tokens_are_not_found(): void
    {
        $booking = $this->request();
        $old = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $new = (string) parse_url($this->issue($booking, 'en'), PHP_URL_PATH);
        $this->assertStringStartsWith('/en/offer/', $new);

        $this->get($old)->assertNotFound();
        $this->post($old, ['terms_accepted' => '1', 'terms_version' => 'TEST-1'])->assertNotFound();
        $this->get('/en/offer/'.str_repeat('a', 64))->assertNotFound();
        $this->get($new)->assertOk();
        $this->assertSame(1, BookingOfferLink::query()->whereNull('revoked_at')->count());
        $this->assertSame(64, strlen((string) BookingOfferLink::query()->value('token_hash')));
    }

    public function test_link_is_refused_for_closed_requests_and_expires_with_the_request(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $this->travelTo($booking->pendingExpiresAt()->addMinute());

        $this->get($path)->assertOk()->assertSee('data-offer-state="closed"', false);
        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1'])->assertSessionHasErrors('offer');
        $this->assertNotSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $this->actingAs($this->admin)->postJson("/bookings/{$booking->public_id}/offer-link")
            ->assertStatus(422)->assertJsonPath('error.code', 'offer_link_unavailable');
    }

    public function test_outdated_terms_version_is_not_accepted(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'OLD'])->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
    }

    public function test_guests_cannot_create_links(): void
    {
        $booking = $this->request();
        $this->postJson("/bookings/{$booking->public_id}/offer-link")->assertUnauthorized();
        $this->assertSame(0, BookingOfferLink::query()->count());
    }

    private function issue(Booking $booking, ?string $locale = null): string
    {
        $response = $this->actingAs($this->admin)->postJson("/bookings/{$booking->public_id}/offer-link", $locale === null ? [] : ['locale' => $locale])
            ->assertOk();
        auth()->logout();

        return (string) $response->json('data.url');
    }

    private function request(string $start = '2026-08-10', string $end = '2026-08-12'): Booking
    {
        return app(BookingService::class)->create(new CreateBookingData(
            customerId: $this->customer->id, vehicleId: $this->vehicle->id,
            startsOn: $start, endsOn: $end, source: BookingSource::AdminManual,
            rentalPolicyOverride: true, rentalPolicyOverrideReason: 'Offer link test fixture',
        ), BookingActor::admin($this->admin->id));
    }
}
