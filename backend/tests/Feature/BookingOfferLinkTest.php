<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingDatesData;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingDetailsService;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Customers\Services\ManualCustomerService;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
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
        // Messenger preview: booking number, vehicle, dates and price, no customer name.
        $page = $this->get($path)->getContent();
        $reference = strtoupper(substr(str_replace('-', '', (string) $booking->public_id), 0, 8));
        $this->assertMatchesRegularExpression('~<meta property="og:title" content="Бронь #'.$reference.' · Click 125cc, Black, 2023">~u', (string) $page);
        $this->assertMatchesRegularExpression('~<meta property="og:description" content="[0-9.]+–[0-9.]+ · [^"]*в сутки\)">~u', (string) $page);
        $this->assertMatchesRegularExpression('~<meta property="og:image" content="https?://[^"]+">~', (string) $page);
        $this->assertDoesNotMatchRegularExpression('~og:[a-z]+" content="[^"]*Anna Test~u', (string) $page);
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());

        $this->post($path, ['terms_version' => 'TEST-1'])->assertSessionHasErrors('terms_accepted');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());

        $confirmation = $this->confirmationData($path);
        $this->post($path, $confirmation)->assertRedirect($path)->assertSessionHas('offer_confirmed');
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
        $this->post($path, $confirmation)->assertSessionHasNoErrors();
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

    public function test_offer_and_error_responses_keep_secret_urls_private(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        foreach ([$path, '/en/offer/'.str_repeat('a', 64), '/ru/offer/short', '/zz/offer/'.str_repeat('b', 64)] as $url) {
            $response = $this->get($url);
            $response->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $this->app->instance('env', 'production');
        $this->post($path, [])->assertStatus(419)->assertHeader('Referrer-Policy', 'no-referrer');
        $this->app->instance('env', 'testing');
    }

    public function test_enabled_reviews_and_analytics_never_mount_on_offer(): void
    {
        config(['website.indexable' => true, 'website.block_outbound' => false,
            'website.places_reviews.enabled' => true, 'website.places_reviews.budget_scope' => 'test',
            'website.places_reviews.browser_key' => 'AIza'.str_repeat('x', 35), 'website.places_reviews.place_id' => 'synthetic-place-id',
            'website_analytics.enabled' => true, 'website_analytics.stream_reviewed' => true, 'website_analytics.measurement_id' => 'G-SYNTHETIC']);
        $path = (string) parse_url($this->issue($this->request()), PHP_URL_PATH);
        $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertDontSee('data-website-analytics', false)->assertDontSee('maps.googleapis.com/maps/api/js', false);
    }

    public function test_stale_dates_cannot_be_confirmed_but_refresh_can_confirm_current_offer(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $form = $this->confirmationData($path);
        app(BookingService::class)->changeDates($booking, new ChangeBookingDatesData('2026-08-12', '2026-08-15', rentalPolicyOverride: true, rentalPolicyOverrideReason: 'Synthetic changed offer'), BookingActor::admin($this->admin->id));
        $this->post($path, $form)->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        $this->post($path, $this->confirmationData($path))->assertSessionHasNoErrors();
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $this->assertSame('2026-08-12', substr((string) $booking->getRawOriginal('starts_on'), 0, 10));
    }

    public function test_stale_price_and_payment_conditions_cannot_be_confirmed(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $form = $this->confirmationData($path);
        app(BookingPriceSnapshotService::class)->override($booking, 2321, 'Synthetic changed offer price', $this->admin);
        $this->post($path, $form)->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        $form = $this->confirmationData($path);
        app(BookingDetailsService::class)->update($booking, ['expected_details_version' => (int) $booking->details_version,
            'payments' => ['prepayment' => ['amount' => '700', 'currency' => 'THB', 'received' => false],
                'deposit' => ['amount' => '500', 'currency' => 'USD', 'received' => false]]], $this->admin);
        $this->post($path, $form)->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        $this->post($path, $this->confirmationData($path))->assertSessionHasNoErrors();
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
    }

    public function test_missing_invalid_or_foreign_revision_cannot_approve(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $foreign = $this->confirmationData((string) parse_url($this->issue($this->request()), PHP_URL_PATH));
        foreach ([null, ['unexpected'], str_repeat('a', 64), $foreign['offer_revision']] as $revision) {
            $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1', 'offer_revision' => $revision])->assertSessionHasErrors('offer');
            $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        }
        $this->assertFalse(NotificationOutbox::query()->where('event_type', 'booking.confirmed_by_client')->exists());
    }

    public function test_revocation_after_initial_find_is_rechecked_before_approval(): void
    {
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);
        $form = $this->confirmationData($path);
        $token = basename($path);
        $actual = app(BookingOfferLinkService::class);
        $race = $this->getMockBuilder(BookingOfferLinkService::class)->setConstructorArgs([app(BookingService::class)])->onlyMethods(['find'])->getMock();
        $race->expects($this->once())->method('find')->willReturnCallback(function (string $value) use ($actual, $booking) {
            $stale = $actual->find($value);
            $actual->issue($booking, $this->admin->id);

            return $stale;
        });
        try {
            $race->confirm($token, 'TEST-1', null, $form['offer_revision']);
            $this->fail('A token revoked after the first read must not approve the request.');
        } catch (BookingException $exception) {
            $this->assertSame('offer_link_invalid', $exception->errorCode);
        }
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
    }

    public function test_reviewer_cannot_issue_an_offer_link(): void
    {
        $booking = $this->request();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->actingAs($reviewer)->postJson('/bookings/'.$booking->public_id.'/offer-link')->assertForbidden();
        $this->assertDatabaseCount('booking_offer_links', 0);
    }

    /** @return array{terms_accepted: string, terms_version: string, offer_revision: string} */
    public function test_customer_without_a_name_fills_in_name_and_phone_on_the_link(): void
    {
        $this->customer = app(ManualCustomerService::class)->placeholder();
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);

        $this->get($path)->assertOk()->assertSee('data-offer-details', false)->assertSee('name="phone"', false)
            ->assertDontSee(ManualCustomerService::PLACEHOLDER_NAME);

        // Name and phone are required before the booking can be confirmed.
        $confirmation = $this->confirmationData($path);
        $this->post($path, $confirmation)->assertSessionHasErrors(['name', 'phone']);
        $this->post($path, [...$confirmation, 'name' => 'Maria Guest', 'phone' => 'call me'])->assertSessionHasErrors('phone');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        $this->assertSame(ManualCustomerService::PLACEHOLDER_NAME, $this->customer->refresh()->name);

        $this->post($path, [...$confirmation, 'name' => ' Maria Guest ', 'phone' => '+66 81 234 5678', 'telegram_username' => '@maria_guest'])
            ->assertRedirect($path)->assertSessionHas('offer_confirmed');
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $customer = $this->customer->refresh();
        $this->assertSame('Maria Guest', $customer->name);
        $this->assertFalse(ManualCustomerService::awaitsDetails($customer));
        $this->assertDatabaseHas('customer_contacts', ['customer_id' => $customer->id, 'type' => 'phone', 'normalized_value' => '+66812345678']);
        $this->assertDatabaseHas('customer_contacts', ['customer_id' => $customer->id, 'type' => 'telegram_username', 'normalized_value' => 'maria_guest']);

        // The confirmed page no longer asks for details.
        $this->get($path)->assertOk()->assertDontSee('data-offer-details', false);
    }

    public function test_details_are_not_saved_when_the_confirmation_fails(): void
    {
        $this->customer = app(ManualCustomerService::class)->placeholder();
        $booking = $this->request();
        $path = (string) parse_url($this->issue($booking), PHP_URL_PATH);

        $this->post($path, [...$this->confirmationData($path), 'offer_revision' => str_repeat('a', 64), 'name' => 'Maria Guest', 'phone' => '+66812345678'])
            ->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        $this->assertTrue(ManualCustomerService::awaitsDetails($this->customer->refresh()));
        $this->assertDatabaseMissing('customer_contacts', ['customer_id' => $this->customer->id]);
    }

    private function confirmationData(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match('/name="offer_revision" value="([a-f0-9]{64})"/', $html, $match);

        return ['terms_accepted' => '1', 'terms_version' => 'TEST-1', 'offer_revision' => $match[1] ?? ''];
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
