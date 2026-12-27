<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingDatesData;
use App\Domain\Bookings\Data\ChangeBookingVehicleData;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingGroupService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Services\VehiclePricingService;
use App\Models\Booking;
use App\Models\BookingGroup;
use App\Models\BookingOfferLink;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\NotificationOutbox;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class BookingGroupTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Vehicle $click;

    private Vehicle $pcx;

    private Vehicle $nmax;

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
        $this->admin = User::factory()->create();
        $this->customer = Customer::factory()->create(['name' => 'Group Rider', 'locale' => 'en']);
        $this->click = $this->vehicle('Synthetic Click', 1000);
        $this->pcx = $this->vehicle('Synthetic PCX', 1500);
        $this->nmax = $this->vehicle('Synthetic NMAX', 2000);
    }

    public function test_admin_adds_a_free_bike_and_both_bookings_share_one_group(): void
    {
        $first = $this->request($this->click);

        $this->actingAs($this->admin)->post(route('bookings.group-vehicles.store', $first), ['vehicle_id' => $this->pcx->id])
            ->assertRedirect(route('bookings.show', $first))->assertSessionHasNoErrors();

        $group = BookingGroup::query()->sole();
        $members = $group->members();
        $this->assertSame([$this->click->id, $this->pcx->id], $members->pluck('vehicle_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame($this->customer->id, (int) $group->customer_id);
        $second = $members->last();
        $this->assertSame(BookingStatus::Pending, $second->bookingStatus());
        $this->assertSame('2026-08-10', $second->starts_on->format('Y-m-d'));
        $this->assertSame('2026-08-12', $second->ends_on->format('Y-m-d'));
        $this->assertSame('10:00:00', $second->getRawOriginal('pickup_time'));
        $this->assertSame((int) $first->customer_id, (int) $second->customer_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'booking.group_vehicle_added', 'subject_id' => $first->public_id]);

        $total = $members->sum(fn (Booking $member): int => (int) $member->latestPriceSnapshot->final_total);
        $this->actingAs($this->admin)->get(route('bookings.show', $first))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('booking.group.public_id', $group->public_id)
                ->where('booking.group.same_period', true)
                ->where('booking.group.total.final_total', $total)
                ->has('booking.group.bookings', 2)
                ->where('booking.group.bookings.0.current', true)
                ->where('booking.group.bookings.1.vehicle_name', 'Synthetic PCX')
                ->where('booking.actions.add_vehicle', true)
                ->where('booking.actions.approve_group', true));

        // A third bike joins the same group.
        app(BookingGroupService::class)->addVehicle($second, $this->nmax->id, BookingActor::admin($this->admin->id));
        $this->assertSame(1, BookingGroup::query()->count());
        $this->assertCount(3, $group->members());
    }

    public function test_bike_already_in_the_group_or_taken_by_someone_else_is_refused(): void
    {
        $first = $this->request($this->click);
        $groups = app(BookingGroupService::class);
        $groups->addVehicle($first, $this->pcx->id, BookingActor::admin($this->admin->id));

        $this->assertBookingError('booking_group_vehicle_duplicate', fn () => $groups->addVehicle($first, $this->pcx->id, BookingActor::admin($this->admin->id)));
        $this->assertBookingError('booking_group_vehicle_duplicate', fn () => app(BookingService::class)->changeVehicle(
            $first, new ChangeBookingVehicleData($this->pcx->id, false), BookingActor::admin($this->admin->id)));

        // Another customer already holds the NMAX for these dates.
        $other = $this->request($this->nmax, Customer::factory()->create());
        app(BookingService::class)->approve($other, BookingActor::admin($this->admin->id));
        $this->actingAs($this->admin)->post(route('bookings.group-vehicles.store', $first), ['vehicle_id' => $this->nmax->id])
            ->assertSessionHasErrors('vehicle');
        $this->assertCount(2, BookingGroup::query()->sole()->members());
    }

    public function test_bikes_cannot_be_added_to_a_closed_request(): void
    {
        $first = $this->request($this->click);
        app(BookingService::class)->approve($first, BookingActor::admin($this->admin->id));

        $this->assertBookingError('booking_group_closed', fn () => app(BookingGroupService::class)->addVehicle($first->refresh(), $this->pcx->id, BookingActor::admin($this->admin->id)));
        $this->assertSame(0, BookingGroup::query()->count());
        $this->assertSame(1, Booking::query()->count());
    }

    public function test_one_link_confirms_every_bike_and_sends_one_team_message(): void
    {
        [$first, $second] = $this->group();
        $path = $this->issue($first);
        $this->assertSame(1, BookingOfferLink::query()->whereNull('revoked_at')->count());
        $total = (int) $first->latestPriceSnapshot->final_total + (int) $second->latestPriceSnapshot->final_total;

        $this->get($path)->assertOk()->assertSee('data-offer-state="open"', false)
            ->assertSee('Synthetic Click')->assertSee('Synthetic PCX')->assertSee('Total for all bikes')
            ->assertSee(number_format($total, 0));

        $form = $this->confirmationData($path);
        $this->post($path, $form)->assertRedirect($path)->assertSessionHas('offer_confirmed');

        foreach ([$first, $second] as $booking) {
            $booking->refresh();
            $this->assertSame(BookingStatus::Approved, $booking->bookingStatus());
            $this->assertSame('TEST-1', $booking->terms_version);
            $this->assertTrue($booking->occupancy->blocks_availability);
        }
        $team = NotificationOutbox::query()->where('event_type', 'booking.confirmed_by_client')->get();
        $this->assertCount(1, $team);
        $this->assertSame('Synthetic Click, Synthetic PCX', $team->first()->payload['vehicles']);
        $this->assertSame($total, $team->first()->payload['final_total']);
        $this->get($path)->assertOk()->assertSee('data-offer-state="confirmed"', false)->assertDontSee('data-offer-confirm', false);
        // A repeated submit is harmless.
        $this->post($path, $form)->assertSessionHasNoErrors();
    }

    public function test_link_from_any_bike_replaces_the_previous_group_link(): void
    {
        [$first, $second] = $this->group();
        $old = $this->issue($first);
        $new = $this->issue($second);

        $this->get($old)->assertNotFound();
        $this->get($new)->assertOk()->assertSee('Synthetic Click')->assertSee('Synthetic PCX');
        $this->assertSame(1, BookingOfferLink::query()->whereNull('revoked_at')->count());
    }

    public function test_nothing_is_confirmed_when_one_bike_became_unavailable(): void
    {
        [$first, $second] = $this->group();
        $path = $this->issue($first);
        $form = $this->confirmationData($path);
        // Keep the PCX request open (an older request policy is not closed automatically)
        // while another customer's rental takes the PCX for the same dates.
        Booking::query()->whereKey($second->id)->update(['request_policy_version' => 0]);
        $other = $this->request($this->pcx, Customer::factory()->create());
        app(BookingService::class)->approve($other, BookingActor::admin($this->admin->id));
        $this->assertSame(BookingStatus::Pending, $second->refresh()->bookingStatus());

        $this->post($path, $form)->assertSessionHasErrors(['offer' => __('website.offer_group_vehicle_taken', [], 'en')]);

        $this->assertSame(BookingStatus::Pending, $first->refresh()->bookingStatus());
        $this->assertSame(BookingStatus::Pending, $second->refresh()->bookingStatus());
        $this->assertFalse((bool) $first->occupancy?->blocks_availability);
        $this->assertNull(BookingOfferLink::query()->value('confirmed_at'));
        $this->assertFalse(NotificationOutbox::query()->where('event_type', 'booking.confirmed_by_client')->exists());
    }

    public function test_closed_sibling_closes_the_offer(): void
    {
        [$first, $second] = $this->group();
        $path = $this->issue($first);
        $other = $this->request($this->pcx, Customer::factory()->create());
        app(BookingService::class)->approve($other, BookingActor::admin($this->admin->id));
        $this->assertSame(BookingStatus::CancelledUnavailable, $second->refresh()->bookingStatus());

        $this->get($path)->assertOk()->assertSee('data-offer-state="closed"', false)->assertDontSee('data-offer-confirm', false);
        $this->post($path, ['terms_accepted' => '1', 'terms_version' => 'TEST-1', 'offer_revision' => str_repeat('a', 64)])->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $first->refresh()->bookingStatus());
    }

    public function test_change_to_a_sibling_after_the_page_opened_asks_to_review_again(): void
    {
        [$first, $second] = $this->group();
        $path = $this->issue($first);
        $form = $this->confirmationData($path);
        app(BookingService::class)->changeVehicle($second, new ChangeBookingVehicleData($this->nmax->id, true), BookingActor::admin($this->admin->id));

        $this->post($path, $form)->assertSessionHasErrors('offer');
        $this->assertSame(BookingStatus::Pending, $first->refresh()->bookingStatus());
        $this->post($path, $this->confirmationData($path))->assertSessionHasNoErrors();
        $this->assertSame(BookingStatus::Approved, $first->refresh()->bookingStatus());
        $this->assertSame(BookingStatus::Approved, $second->refresh()->bookingStatus());
    }

    public function test_link_is_refused_while_bikes_have_different_dates(): void
    {
        [$first, $second] = $this->group();
        app(BookingService::class)->changeDates($second, new ChangeBookingDatesData('2026-08-10', '2026-08-13', '10:00', '10:00',
            rentalPolicyOverride: true, rentalPolicyOverrideReason: 'Synthetic longer rental'), BookingActor::admin($this->admin->id));

        $this->actingAs($this->admin)->postJson("/bookings/{$first->public_id}/offer-link")
            ->assertStatus(422)->assertJsonPath('error.code', 'booking_group_dates_differ');
        $this->actingAs($this->admin)->get(route('bookings.show', $first))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('booking.group.same_period', false));
    }

    public function test_admin_approves_every_bike_at_once_or_none(): void
    {
        CustomerIdentity::query()->create(['customer_id' => $this->customer->id, 'provider' => 'telegram', 'external_id' => '700100']);
        [$first, $second] = $this->group();
        Booking::query()->whereKey($second->id)->update(['request_policy_version' => 0]);
        $other = $this->request($this->pcx, Customer::factory()->create());
        app(BookingService::class)->approve($other, BookingActor::admin($this->admin->id));

        // One bike is already confirmed for someone else: nothing is confirmed and the whole request
        // is closed, so the customer is offered other dates or another bike.
        $this->actingAs($this->admin)->post(route('bookings.group-approve', $first))->assertSessionHasErrors('action');
        $this->assertSame(BookingStatus::CancelledUnavailable, $first->refresh()->bookingStatus());
        $this->assertSame(BookingStatus::CancelledUnavailable, $second->refresh()->bookingStatus());
        $this->assertSame(0, Booking::query()->whereKey([$first->id, $second->id])->where('status', BookingStatus::Approved->value)->count());
    }

    public function test_admin_approves_every_free_bike_of_a_group_together(): void
    {
        CustomerIdentity::query()->create(['customer_id' => $this->customer->id, 'provider' => 'telegram', 'external_id' => '700101']);
        [$first, $second] = $this->group();
        $this->actingAs($this->admin)->post(route('bookings.group-approve', $first))->assertSessionHasNoErrors();
        $this->assertSame(BookingStatus::Approved, $first->refresh()->bookingStatus());
        $this->assertSame(BookingStatus::Approved, $second->refresh()->bookingStatus());
        // The customer gets a separate confirmation for every bike.
        $this->assertSame(2, NotificationOutbox::query()->where('event_type', 'booking.approved')
            ->whereIn('payload->booking_public_id', [$first->public_id, $second->public_id])->count());
    }

    public function test_reviewers_and_guests_cannot_change_groups(): void
    {
        $first = $this->request($this->click);
        $this->post(route('bookings.group-vehicles.store', $first), ['vehicle_id' => $this->pcx->id])->assertRedirect();
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->actingAs($reviewer)->post(route('bookings.group-vehicles.store', $first), ['vehicle_id' => $this->pcx->id])->assertForbidden();
        $this->actingAs($reviewer)->post(route('bookings.group-approve', $first))->assertForbidden();
        $this->assertSame(0, BookingGroup::query()->count());
    }

    /** @return array{0: Booking, 1: Booking} */
    private function group(): array
    {
        $first = $this->request($this->click);
        $second = app(BookingGroupService::class)->addVehicle($first, $this->pcx->id, BookingActor::admin($this->admin->id));

        return [$first->refresh()->load('latestPriceSnapshot'), $second->load('latestPriceSnapshot')];
    }

    private function assertBookingError(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail("Expected booking error [{$code}].");
        } catch (BookingException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }

    /** @return array{terms_accepted: string, terms_version: string, offer_revision: string} */
    private function confirmationData(string $path): array
    {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match('/name="offer_revision" value="([a-f0-9]{64})"/', (string) $html, $match);

        return ['terms_accepted' => '1', 'terms_version' => 'TEST-1', 'offer_revision' => $match[1] ?? ''];
    }

    private function issue(Booking $booking): string
    {
        $response = $this->actingAs($this->admin)->postJson("/bookings/{$booking->public_id}/offer-link")->assertOk();
        auth()->logout();

        return (string) parse_url((string) $response->json('data.url'), PHP_URL_PATH);
    }

    private function request(Vehicle $vehicle, ?Customer $customer = null): Booking
    {
        return app(BookingService::class)->create(new CreateBookingData(
            customerId: ($customer ?? $this->customer)->id, vehicleId: $vehicle->id,
            startsOn: '2026-08-10', endsOn: '2026-08-12', source: BookingSource::AdminManual,
            pickupTime: '10:00', returnTime: '10:00', helmetsQuantity: 2,
        ), BookingActor::admin($this->admin->id));
    }

    private function vehicle(string $name, int $price): Vehicle
    {
        $vehicle = Vehicle::factory()->create(['name' => $name, 'is_active' => true, 'is_visible_for_booking' => true]);
        $prices = $enabled = [];
        foreach (['high', 'middle', 'low'] as $season) {
            foreach (['1d', '7d', '14d', '21d', 'month'] as $tier) {
                $prices[$season][$tier] = $price;
                $enabled[$season][$tier] = true;
            }
        }
        app(VehiclePricingService::class)->replaceMatrix($vehicle, $prices, $enabled);

        return $vehicle;
    }
}
