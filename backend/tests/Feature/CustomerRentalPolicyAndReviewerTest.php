<?php

namespace Tests\Feature;

use App\Domain\Administration\Services\AdminAccountService;
use App\Domain\Availability\Services\MaintenanceService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Website\GuestBookingService;
use App\Domain\Website\PublicCatalog;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class CustomerRentalPolicyAndReviewerTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    private Customer $customer;

    private User $owner;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00:00', 'Asia/Bangkok'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'website.enabled' => true, 'website.accepting_requests' => true,
            'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.terms_version' => 'TEST-1', 'website.policies.terms.en' => 'Terms',
            'website.policies.privacy.en' => 'Privacy', 'notifications.telegram.bot_token' => null,
            'notifications.telegram.admin_chat_id' => null]);
        $this->seed();
        $this->customer = Customer::factory()->create();
        $this->owner = User::factory()->create();
        PricingCalendarSetup::activate($this->owner);
        $this->reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true, 'category_id' => null]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $this->vehicle->priceTiers()->create([
                    'pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(),
                    'anchor_days' => $tier->anchorDays(), 'package_total' => 300 * $tier->anchorDays(),
                    'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true,
                ]);
            }
        }
    }

    public function test_bangkok_tomorrow_at_all_cutoffs_and_month_leap_boundaries(): void
    {
        foreach ([
            ['2026-11-04 04:59:00 UTC', '2026-11-05'],
            ['2026-11-04 05:00:00 UTC', '2026-11-05'],
            ['2026-11-04 16:59:00 UTC', '2026-11-05'],
            ['2026-11-04 17:00:00 UTC', '2026-11-06'],
            ['2028-02-28 17:00:00 UTC', '2028-03-01'],
            ['2026-12-31 17:00:00 UTC', '2027-01-02'],
        ] as [$now, $expected]) {
            $this->travelTo(CarbonImmutable::parse($now));
            $this->assertSame($expected, CustomerRentalPolicy::earliest()->toDateString());
        }
    }

    public function test_domain_and_public_quotes_reject_today_and_four_days_and_preserve_price_math(): void
    {
        foreach ([['2026-11-04', '2026-11-09', 'rental_start_too_early'], ['2026-11-05', '2026-11-09', 'minimum_rental_days']] as [$start, $end, $code]) {
            $this->assertBookingFailure(fn () => $this->create($start, $end), $code);
            $this->assertBookingFailure(fn () => app(PublicCatalog::class)->quote($this->vehicle, $start, $end), $code);
            $this->assertBookingFailure(fn () => app(PricingService::class)->quoteCustomer($this->vehicle, RentalPeriod::fromStrings($start, $end)), $code);
        }
        $booking = $this->create();
        $this->assertSame(5, $booking->priceSnapshots()->firstOrFail()->total_days);
        $this->assertSame(1500, $booking->priceSnapshots()->firstOrFail()->final_total);
        $this->assertSame(1500, app(PublicCatalog::class)->quote($this->vehicle, '2026-11-05', '2026-11-10')['final_total']);
        // Historical calculation remains usable, independent of new admission rules.
        $this->assertSame(600, app(PricingService::class)->quoteForPolicyOverride($this->vehicle, RentalPeriod::fromStrings('2026-10-01', '2026-10-03'), $this->owner->id)->finalTotal);
    }

    public function test_editable_global_category_minimum_and_time_boundary(): void
    {
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 1]);
        $policy = app(CustomerRentalPolicy::class);
        $this->assertSame(1, $policy->minimumDays());
        $category = Category::factory()->create();
        RentalPolicy::query()->whereKey(1)->update(['category_minimum_days' => [$category->id => 7]]);
        $this->assertSame(7, $policy->minimumDays($category->id));
        RentalPolicy::query()->whereKey(1)->update(['category_minimum_days' => [$category->id => 1]]);
        $this->assertSame(1, $policy->minimumDays($category->id));
        RentalPolicy::query()->whereKey(1)->update(['minimum_days' => 6]);
        $this->assertSame(6, $policy->minimumDays());
        $this->assertBookingFailure(fn () => $this->create(), 'minimum_rental_days');
        RentalPolicy::query()->whereKey(1)->update(['minimum_days' => 5]);
        $this->assertBookingFailure(fn () => $policy->assertAllowed($this->vehicle,
            RentalPeriod::fromStrings('2026-11-05', '2026-11-10'), '12:00', '11:59'), 'minimum_rental_days');
        $policy->assertAllowed($this->vehicle, RentalPeriod::fromStrings('2026-11-05', '2026-11-10'), '12:00', '12:00');
    }

    public function test_admin_admission_is_separate_but_explicit_generic_override_still_requires_current_owner_and_reason(): void
    {
        $ordinaryAdmin = $this->create('2026-11-04', '2026-11-05', BookingActor::admin($this->owner->id));
        $this->assertSame(300, $ordinaryAdmin->priceSnapshots()->sole()->final_total);
        $this->assertSame(0, AuditLog::where('action', 'booking.rental_policy_overridden')->count());
        $this->assertBookingFailure(fn () => $this->create('2026-11-04', '2026-11-05', override: true), 'booking_actor_forbidden');
        $this->assertBookingFailure(fn () => $this->create('2026-11-04', '2026-11-05', BookingActor::admin($this->owner->id), true, ''), 'rental_policy_override_reason_required');
        $booking = $this->create('2026-11-04', '2026-11-05', BookingActor::admin($this->owner->id), true, 'Owner agreed exception');
        $this->assertSame(300, $booking->priceSnapshots()->firstOrFail()->final_total);
        $audit = AuditLog::query()->where('action', 'booking.rental_policy_overridden')->firstOrFail();
        $this->assertSame($this->owner->id, $audit->actor_admin_id);
        $this->assertSame('Owner agreed exception', $audit->new_values['reason']);
        $this->owner->forceFill(['role' => 'booking_reviewer'])->save();
        $this->assertBookingFailure(fn () => $this->create('2026-11-05', '2026-11-06', BookingActor::admin($this->owner->id), true, 'Stale owner'), 'admin_capability_forbidden');
    }

    public function test_operator_reads_contacts_and_internal_note_but_no_saved_amounts_or_decision_actions(): void
    {
        $booking = $this->create();
        $booking->forceFill(['admin_note' => 'Delivery at pier, agreed 999 THB', 'deposit_note' => 'PRIVATE-PAYMENT'])->save();
        $this->customer->contacts()->create(['type' => 'email', 'value' => 'test@example.invalid', 'normalized_value' => 'test@example.invalid', 'is_primary' => true]);
        $this->actingAs($this->reviewer)->get(route('bookings.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('bookings.data', 1)->where('bookings.data.0.admin_note', 'Delivery at pier, agreed 999 THB')
            ->missing('bookings.data.0.price')->missing('bookings.data.0.payments'));
        $this->get(route('bookings.show', $booking))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('adminCapabilities.manage', false)->where('adminCapabilities.review_bookings', true)
            ->where('adminCapabilities.extend_bookings', false)->where('adminCapabilities.complete_rentals', true)
            ->where('booking.customer.contacts.0.value', 'test@example.invalid')
            ->where('booking.admin_note', 'Delivery at pier, agreed 999 THB')
            ->missing('booking.price')->missing('booking.deposit_note')->missing('booking.documents')->missing('booking.price_snapshots')
            ->missing('booking.extension_context')->missing('booking.extensions')->missing('booking.status_history.0.reason')
            ->where('booking.actions.approve', false)->where('booking.actions.reject', false)->where('booking.actions.complete', false)
            ->where('booking.actions.extend', false)->where('booking.actions.cancel', false));
        foreach (['approve', 'reject'] as $action) {
            $this->post(route('bookings.'.$action, $booking), ['reason' => 'Denied'])->assertForbidden();
        }
        $actor = BookingActor::admin($this->reviewer->id);
        $this->assertBookingFailure(fn () => app(BookingService::class)->approve($booking, $actor), 'admin_capability_forbidden');
        $this->assertBookingFailure(fn () => app(BookingService::class)->rejectPending($booking, $actor, 'Denied'), 'admin_capability_forbidden');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
        // Both normal HTML bootstrapping and Inertia JSON use this same safe projection.
        $this->get(route('bookings.show', $booking))->assertDontSee('PRIVATE-PAYMENT')->assertDontSee('final_total');
        $this->getJson(route('bookings.show', $booking), ['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()) ?? ''])->assertOk()->assertJsonMissingPath('props.booking.price');
        $this->actingAs($this->owner)->get(route('bookings.show', $booking))->assertInertia(fn (Assert $page) => $page
            ->where('booking.price.final_total', 1500)->where('booking.admin_note', 'Delivery at pier, agreed 999 THB'));
    }

    public function test_operator_enters_short_rental_agreed_price_only_at_creation_and_can_search_contacts(): void
    {
        $this->actingAs($this->reviewer)->getJson(route('bookings.quote', [
            'vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-04', 'ends_on' => '2026-11-04',
            'pickup_time' => '12:00', 'return_time' => '13:00',
        ]))->assertOk()->assertJsonPath('quote.final_total', 300);
        $this->post('/bookings', ['customer_mode' => 'existing', 'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-04', 'ends_on' => '2026-11-04',
            'pickup_time' => '12:00', 'return_time' => '13:00', 'source' => 'admin_manual', 'initial_status' => 'approved',
            'manual_total' => '448877', 'override_reason' => 'Agreed for this short rental'])->assertRedirect()->assertSessionHasNoErrors();
        $booking = Booking::query()->sole();
        $this->assertSame(448877, $booking->latestPriceSnapshot->final_total);
        $this->get(route('bookings.show', $booking))->assertOk()->assertDontSee('448877')->assertInertia(fn (Assert $page) => $page
            ->missing('booking.price')->missing('booking.price_snapshots'));
        $this->get(route('bookings.index'))->assertOk()->assertDontSee('448877');
        $this->getJson(route('bookings.customers.search', ['search' => $this->customer->name]))->assertOk()
            ->assertJsonPath('data.0.id', $this->customer->id)->assertJsonMissingPath('data.0.price');
    }

    public function test_operator_projection_hides_existing_extension_payment_and_validation_amounts(): void
    {
        $booking = $this->create();
        app(BookingService::class)->approve($booking, BookingActor::admin($this->owner->id));
        $extensions = app(BookingExtensionService::class);
        $context = $extensions->context($booking->fresh());
        $extensions->extend($booking->fresh(), $this->owner, [
            'idempotency_key' => (string) Str::uuid(), 'expected_state' => $context['expected_state'],
            'expected_price_snapshot_id' => $context['base_snapshot']['id'], 'expected_price_snapshot_version' => $context['base_snapshot']['version'],
            'ends_on' => '2026-11-12', 'return_time' => '12:00', 'surcharge' => 999872, 'reason' => 'FINANCIAL-REASON-SECRET',
        ]);
        $booking->forceFill(['prepayment_amount' => 778899, 'deposit_amount' => 665544])->save();
        $this->actingAs($this->reviewer)->get(route('bookings.show', $booking))->assertOk()
            ->assertDontSee('999872')->assertDontSee('778899')->assertDontSee('665544')->assertDontSee('FINANCIAL-REASON-SECRET')
            ->assertInertia(fn (Assert $page) => $page->missing('booking.price')->missing('booking.payments')
                ->missing('booking.extension_context')->missing('booking.extensions')->missing('booking.status_history.0.context'));
        $this->get(route('bookings.index', ['search' => $this->customer->name]))->assertOk()->assertDontSee('999872')->assertDontSee('778899');
        $this->postJson(route('bookings.extensions.store', $booking), ['expected_price_snapshot_id' => 0])->assertForbidden()
            ->assertDontSee('999872')->assertDontSee('1001372')->assertDontSee('FINANCIAL-REASON-SECRET');
    }

    public function test_operator_can_finish_only_active_rental_and_completion_keeps_saved_terms_and_price(): void
    {
        $booking = $this->create();
        $service = app(BookingService::class);
        $owner = BookingActor::admin($this->owner->id);
        $service->approve($booking, $owner);
        $service->activate($booking->fresh(), $owner);
        $before = $booking->fresh();
        $prices = $before->priceSnapshots()->get()->toArray();
        $this->actingAs($this->reviewer)->get(route('bookings.show', $booking))->assertInertia(fn (Assert $page) => $page
            ->where('booking.actions.complete', true)->where('booking.completion_is_early', true)->has('booking.planned_return'));
        $this->post(route('bookings.complete', $booking))->assertRedirect()->assertSessionHasNoErrors();
        $after = $booking->fresh();
        $this->assertSame(BookingStatus::Completed, $after->bookingStatus());
        $this->assertNotNull($after->completed_at);
        $this->assertFalse($after->occupancy()->exists());
        $this->assertSame($before->getRawOriginal('starts_on'), $after->getRawOriginal('starts_on'));
        $this->assertSame($before->getRawOriginal('ends_on'), $after->getRawOriginal('ends_on'));
        $this->assertSame($before->paymentsSummary(), $after->paymentsSummary());
        $this->assertSame($prices, $after->priceSnapshots()->get()->toArray());
        $this->assertDatabaseHas('booking_status_history', ['booking_id' => $booking->id, 'actor_admin_id' => $this->reviewer->id,
            'from_status' => 'active', 'to_status' => 'completed']);
        $count = $after->statusHistory()->count();
        $this->postJson(route('bookings.complete', $booking))->assertForbidden();
        $this->post(route('bookings.restore-completion', $booking), ['reason' => 'Denied'])->assertForbidden();
        $this->assertSame($count, $after->statusHistory()->count());
        $pending = $this->create('2026-11-11', '2026-11-16');
        $this->postJson(route('bookings.complete', $pending))->assertForbidden();
        $this->assertBookingFailure(fn () => $service->complete($pending, BookingActor::admin($this->reviewer->id)), 'admin_capability_forbidden');
        // Revocation is read from the database, even when the actor was created earlier.
        $service->approve($pending, $owner);
        $service->activate($pending->fresh(), $owner);
        $staleActor = BookingActor::admin($this->reviewer->id);
        User::query()->whereKey($this->reviewer->id)->update(['is_active' => false]);
        $this->assertBookingFailure(fn () => $service->complete($pending->fresh(), $staleActor), 'admin_capability_forbidden');
        $this->assertSame(BookingStatus::Active, $pending->refresh()->bookingStatus());
    }

    public function test_reviewer_cannot_mutate_business_routes_or_direct_domain_even_with_stale_user(): void
    {
        $booking = $this->create();
        $this->actingAs($this->reviewer);
        $this->get(route('bookings.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('adminCapabilities.create_bookings', true)->where('adminCapabilities.manage', false));
        foreach (['bookings.export', 'vehicles.index', 'categories.index', 'pricing-presets.index', 'customers.index', 'timeline-colors.edit'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        foreach (['cancel', 'activate', 'no-show', 'price-recalculations', 'price-overrides'] as $action) {
            $this->post('/bookings/'.$booking->public_id.'/'.$action, ['reason' => 'Denied', 'manual_total' => 1])->assertForbidden();
        }
        $this->postJson('/bookings', ['customer_mode' => 'existing', 'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13',
            'pickup_time' => '12:00', 'return_time' => '12:00', 'source' => 'admin_manual', 'initial_status' => 'pending',
            'rental_policy_override' => true, 'rental_policy_override_reason' => 'Forged generic privilege'])->assertForbidden();
        foreach (['quote', 'extension-quote'] as $action) {
            $this->getJson('/bookings/'.$booking->public_id.'/'.$action, ['starts_on' => '2026-11-05', 'ends_on' => '2026-11-10'])->assertForbidden();
        }
        $this->postJson('/bookings/'.$booking->public_id.'/extensions', [])->assertForbidden();
        $this->postJson(route('bookings.complete', $booking))->assertForbidden();
        $this->assertBookingFailure(fn () => app(BookingExtensionService::class)->quote($booking, $this->reviewer, '2026-11-17', '12:00'), 'admin_capability_forbidden');
        $this->postJson('/bookings', ['customer_mode' => 'existing', 'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-20', 'ends_on' => '2026-11-21',
            'pickup_time' => '12:00', 'return_time' => '12:00', 'source' => 'admin_manual', 'initial_status' => 'approved',
            'deposit_note' => 'Forbidden deposit work'])->assertForbidden();
        $this->patch('/bookings/'.$booking->public_id.'/admin-note', ['admin_note' => 'Denied'])->assertForbidden();
        $this->patch('/bookings/'.$booking->public_id.'/details', [])->assertForbidden();
        $this->patch('/bookings/'.$booking->public_id.'/dates', ['starts_on' => '2026-11-04'])->assertForbidden();
        $this->assertBookingFailure(fn () => app(BookingService::class)->cancelByAdmin($booking, BookingActor::admin($this->reviewer->id), 'Denied'), 'admin_capability_forbidden');
        foreach (['activate'] as $method) {
            $this->assertBookingFailure(fn () => app(BookingService::class)->{$method}($booking, BookingActor::admin($this->reviewer->id)), 'admin_capability_forbidden');
        }
        $this->assertBookingFailure(fn () => app(BookingService::class)->updateAdminNote($booking, 'Denied', BookingActor::admin($this->reviewer->id)), 'admin_capability_forbidden');
        $this->assertBookingFailure(fn () => app(MaintenanceService::class)->create($this->vehicle->id,
            '2026-11-10', '2026-11-13', 'Denied', BookingActor::admin($this->reviewer->id)), 'admin_capability_forbidden');
        $this->assertBookingFailure(fn () => app(BookingPriceSnapshotService::class)->override($booking, 1, 'Denied', $this->reviewer), 'admin_capability_forbidden');
        $this->get(route('profile.edit'))->assertOk();
        // DB authority wins over a formerly authenticated full-admin object.
        $this->actingAs($this->owner);
        User::query()->whereKey($this->owner->id)->update(['role' => 'booking_reviewer']);
        $this->get(route('vehicles.index'))->assertForbidden();
        $this->assertSame(1, $booking->priceSnapshots()->count());
    }

    public function test_reviewer_reads_timeline_but_cannot_change_maintenance_blocks(): void
    {
        $this->create();
        app(MaintenanceService::class)->create($this->vehicle->id, '2026-11-20', '2026-11-22', 'Oil change', BookingActor::admin($this->owner->id));
        $occupancy = VehicleOccupancy::query()->where('vehicle_id', $this->vehicle->id)->where('label', 'Oil change')->firstOrFail();
        $this->actingAs($this->reviewer);
        $this->get(route('timeline.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('timeline/Index')
            ->where('adminCapabilities.view_timeline', true)
            ->where('adminCapabilities.manage', false)
            ->has('timeline.rows'));
        $this->post(route('timeline.maintenance.store'), ['vehicle_id' => $this->vehicle->id,
            'starts_on' => '2026-11-25', 'ends_on' => '2026-11-26', 'label' => 'Denied'])->assertForbidden();
        $this->delete(route('timeline.maintenance.destroy', $occupancy))->assertForbidden();
        $this->assertDatabaseHas('vehicle_occupancies', ['id' => $occupancy->id]);
        $this->assertSame(0, VehicleOccupancy::query()->where('label', 'Denied')->count());
    }

    public function test_guest_idempotent_replay_after_cutover_does_not_revalidate_or_reprice(): void
    {
        $data = ['idempotency_key' => (string) Str::uuid(), 'name' => 'Guest', 'phone_country' => 'US', 'preferred_contact_channel' => 'phone',
            'phone' => '+12025550123', 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-10'];
        $service = app(GuestBookingService::class);
        $first = $service->create($this->vehicle->id, 'en', hash('sha256', 'synthetic-owner'), $data);
        $this->travelTo(CarbonImmutable::parse('2026-11-05 09:00:00', 'Asia/Bangkok'));
        $again = $service->create($this->vehicle->id, 'en', hash('sha256', 'synthetic-owner'), $data);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, $again->priceSnapshots()->count());
        $this->assertSame(1500, $again->priceSnapshots()->firstOrFail()->final_total);
    }

    public function test_reviewer_login_home_and_dashboard_land_on_bookings_and_logout_still_works(): void
    {
        $this->withSession(['url.intended' => '/vehicles'])->post(route('login.store'), [
            'email' => $this->reviewer->email, 'password' => 'password',
        ])->assertRedirect('/bookings');
        $this->get('/')->assertRedirect('/bookings');
        $this->get('/dashboard')->assertRedirect('/bookings');
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_owner_approval_preserves_existing_today_short_snapshot_but_not_expired_request(): void
    {
        $booking = $this->create('2026-11-04', '2026-11-05', BookingActor::admin($this->owner->id), true, 'Owner same-day exception');
        $snapshotId = $booking->priceSnapshots()->firstOrFail()->id;
        $this->actingAs($this->owner)->post(route('bookings.approve', $booking))->assertSessionHasNoErrors();
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $this->assertSame($snapshotId, $booking->priceSnapshots()->sole()->id);
        $this->assertSame(300, $booking->priceSnapshots()->sole()->final_total);
        $other = $this->create('2026-11-11', '2026-11-16');
        $this->travelTo($other->pendingExpiresAt());
        $this->post(route('bookings.approve', $other))->assertSessionHasErrors('action');
        $this->post(route('bookings.reject', $other), ['reason' => 'Too late'])->assertSessionHasErrors('action');
        $this->assertSame(BookingStatus::Pending, $other->refresh()->bookingStatus());
    }

    public function test_booking_contact_projection_prioritizes_unverified_manual_corrections_without_losing_other_channels(): void
    {
        $booking = $this->create();
        foreach ([['phone', '+66111111111'], ['telegram_username', 'old_user'], ['email', 'retained@example.invalid'], ['whatsapp', '+66222222222']] as [$type, $value]) {
            $this->customer->contacts()->create(['type' => $type, 'value' => $value, 'normalized_value' => $value,
                'verified_at' => now(), 'is_primary' => true]);
        }
        $booking->forceFill(['contact_phone' => '+66333333333', 'contact_telegram' => 'corrected_user'])->save();
        $this->actingAs($this->reviewer)->get(route('bookings.show', $booking))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('booking.customer.phone', '+66333333333')->has('booking.customer.contacts', 4)
            ->where('booking.customer.contacts.0.type', 'phone')->where('booking.customer.contacts.0.value', '+66333333333')
            ->where('booking.customer.contacts.0.verified', false)->where('booking.customer.contacts.0.source', 'booking')
            ->where('booking.customer.contacts.1.value', 'corrected_user')->where('booking.customer.contacts.1.verified', false)
            ->where('booking.customer.contacts.2.value', 'retained@example.invalid')->where('booking.customer.contacts.3.type', 'whatsapp'));
    }

    public function test_operator_does_not_count_as_a_remaining_owner_or_gain_account_deletion(): void
    {
        $this->assertBookingFailure(fn () => app(AdminAccountService::class)->delete($this->reviewer), 'admin_capability_forbidden');
        $this->actingAs($this->owner)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasErrors('password');
        $this->assertNotNull($this->owner->fresh());
        $this->assertNotNull($this->reviewer->fresh());
    }

    private function create(string $start = '2026-11-05', string $end = '2026-11-10', ?BookingActor $actor = null, bool $override = false, ?string $reason = null): Booking
    {
        return app(BookingService::class)->create(new CreateBookingData(
            customerId: $this->customer->id, vehicleId: $this->vehicle->id, startsOn: $start, endsOn: $end,
            source: BookingSource::Website, pickupTime: '12:00', returnTime: '12:00',
            termsAcceptedAt: now(), termsVersion: 'TEST-1', rentalPolicyOverride: $override, rentalPolicyOverrideReason: $reason,
        ), $actor ?? BookingActor::customer($this->customer->id));
    }

    private function assertBookingFailure(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Expected booking error '.$code);
        } catch (BookingException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }

    public function test_timeline_booking_window_uses_the_booking_page_projection(): void
    {
        $booking = $this->create();
        $booking->forceFill(['prepayment_amount' => 778899])->save();

        $this->actingAs($this->owner)->getJson(route('timeline.bookings.show', $booking))->assertOk()
            ->assertJsonPath('can_manage', true)
            ->assertJsonPath('booking.public_id', (string) $booking->public_id)
            ->assertJsonPath('booking.payments.prepayment.amount', '778899.00')
            ->assertJsonStructure(['booking' => ['customer' => ['name', 'phone'], 'vehicle' => ['name'], 'starts_on', 'ends_on', 'price']])
            ->assertJsonPath('detail.public_id', (string) $booking->public_id)
            ->assertJsonPath('detail.payments.prepayment.amount', '778899.00')
            ->assertJsonStructure(['detail' => ['actions', 'details_version', 'price_snapshots'], 'status_colors']);

        $this->actingAs($this->reviewer)->getJson(route('timeline.bookings.show', $booking))->assertOk()
            ->assertJsonPath('can_manage', false)
            ->assertJsonMissingPath('booking.price')
            ->assertJsonMissingPath('booking.payments')
            ->assertJsonMissingPath('detail.payments')
            ->assertJsonMissingPath('detail.price_snapshots')
            ->assertDontSee('778899');
    }
}
