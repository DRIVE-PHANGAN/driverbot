<?php

namespace Tests\Feature;

use App\Domain\Administration\Services\AdminAccountService;
use App\Domain\Availability\Services\MaintenanceService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\CustomerRentalPolicy;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Domain\Website\GuestBookingService;
use App\Domain\Website\PublicCatalog;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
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

    public function test_reviewer_reads_only_projection_and_can_approve_or_reject_pending(): void
    {
        $booking = $this->create();
        $booking->forceFill(['admin_note' => 'PRIVATE-NOTE', 'deposit_note' => 'PRIVATE-PAYMENT'])->save();
        $this->customer->contacts()->create(['type' => 'email', 'value' => 'test@example.invalid', 'normalized_value' => 'test@example.invalid', 'is_primary' => true]);
        $this->actingAs($this->reviewer)->get(route('bookings.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('bookings.data', 1)->missing('bookings.data.0.admin_note')->missing('bookings.data.0.payments'));
        $this->get(route('bookings.show', $booking))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('adminCapabilities.manage', false)->where('adminCapabilities.review_bookings', true)
            ->where('booking.customer.contacts.0.value', 'test@example.invalid')
            ->missing('booking.admin_note')->missing('booking.deposit_note')->missing('booking.documents')->missing('booking.price_snapshots')
            ->where('booking.actions.approve', true)->where('booking.actions.cancel', false));
        $this->post(route('bookings.approve', $booking))->assertRedirect();
        $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        $other = $this->create('2026-11-11', '2026-11-16');
        $this->post(route('bookings.reject', $other), ['reason' => 'Customer withdrew'])->assertRedirect();
        $this->assertSame(BookingStatus::Cancelled, $other->refresh()->bookingStatus());
        $this->assertDatabaseHas('booking_status_history', ['booking_id' => $other->id, 'actor_admin_id' => $this->reviewer->id, 'reason' => 'Customer withdrew']);
        $this->assertBookingFailure(fn () => app(BookingService::class)->rejectPending($booking, BookingActor::admin($this->reviewer->id), 'Not pending'), 'booking_not_pending');
        $this->post(route('bookings.reject', $booking), ['reason' => 'No longer pending'])->assertSessionHasErrors('action');
    }

    public function test_reviewer_cannot_mutate_business_routes_or_direct_domain_even_with_stale_user(): void
    {
        $booking = $this->create();
        $this->actingAs($this->reviewer);
        $this->get(route('bookings.create'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('adminCapabilities.create_bookings', true)->where('adminCapabilities.manage', false));
        foreach (['bookings.export', 'vehicles.index', 'categories.index', 'pricing-presets.index', 'customers.index', 'timeline.index'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        foreach (['cancel', 'activate', 'complete', 'no-show', 'price-recalculations', 'price-overrides'] as $action) {
            $this->post('/bookings/'.$booking->public_id.'/'.$action, ['reason' => 'Denied', 'manual_total' => 1])->assertForbidden();
        }
        $this->postJson('/bookings', ['customer_mode' => 'existing', 'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13',
            'pickup_time' => '12:00', 'return_time' => '12:00', 'source' => 'admin_manual', 'initial_status' => 'pending',
            'rental_policy_override' => true, 'rental_policy_override_reason' => 'Forged generic privilege'])->assertForbidden();
        $this->patch('/bookings/'.$booking->public_id.'/dates', ['starts_on' => '2026-11-04'])->assertForbidden();
        $this->assertBookingFailure(fn () => app(BookingService::class)->cancelByAdmin($booking, BookingActor::admin($this->reviewer->id), 'Denied'), 'admin_capability_forbidden');
        foreach (['activate', 'complete'] as $method) {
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

    public function test_reviewer_approval_preserves_existing_today_short_snapshot_but_not_expired_request(): void
    {
        $booking = $this->create('2026-11-04', '2026-11-05', BookingActor::admin($this->owner->id), true, 'Owner same-day exception');
        $snapshotId = $booking->priceSnapshots()->firstOrFail()->id;
        $this->actingAs($this->reviewer)->post(route('bookings.approve', $booking))->assertSessionHasNoErrors();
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
}
