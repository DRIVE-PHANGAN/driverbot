<?php

namespace Tests\Feature;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\CompletedBookingRange;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Integrations\Bot\Presenters\BotApiPresenter;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Website\PublicAvailability;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\Customer;
use App\Models\CustomerIdentity;
use App\Models\GoogleCalendarEvent;
use App\Models\GoogleCalendarOutbox;
use App\Models\NotificationOutbox;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class AdminBookingHistoryExtensionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $reviewer;

    private Vehicle $vehicle;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00', 'Asia/Bangkok'));
        $this->seed();
        $this->admin = User::factory()->create();
        $this->reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        PricingCalendarSetup::activate($this->admin);
        $this->customer = Customer::factory()->create();
        $this->vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $this->vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                    'package_total' => 300 * $tier->anchorDays(), 'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }
    }

    private function create(array $overrides = [], ?User $actor = null): Booking
    {
        return app(BookingService::class)->create(new CreateBookingData(...array_replace([
            'customerId' => $this->customer->id, 'vehicleId' => $this->vehicle->id,
            'startsOn' => '2026-11-10', 'endsOn' => '2026-11-15', 'pickupTime' => '12:00', 'returnTime' => '12:00',
            'source' => BookingSource::AdminManual, 'initialStatus' => BookingStatus::Approved,
        ], $overrides)), BookingActor::admin(($actor ?? $this->admin)->id));
    }

    private function payload(Booking $booking, array $changes = []): array
    {
        $context = app(BookingExtensionService::class)->context($booking);

        return array_replace(['idempotency_key' => (string) Str::uuid(), 'expected_state' => $context['expected_state'],
            'expected_price_snapshot_id' => $context['base_snapshot']['id'], 'expected_price_snapshot_version' => $context['base_snapshot']['version'],
            'ends_on' => '2026-11-17', 'return_time' => '12:00', 'surcharge' => 500, 'reason' => 'Agreed extension'], $changes);
    }

    public function test_reviewer_creates_one_hour_and_manual_price_without_generic_price_authority(): void
    {
        $booking = $this->create(['startsOn' => '2026-11-06', 'endsOn' => '2026-11-06', 'pickupTime' => '13:00', 'returnTime' => '14:00',
            'manualTotal' => 450, 'manualPriceReason' => 'Agreed at creation'], $this->reviewer);
        $this->assertSame(450, $booking->latestPriceSnapshot->final_total);
        $this->assertSame(1, $booking->latestPriceSnapshot->total_days);
        $this->actingAs($this->reviewer)->post('/bookings/'.$booking->public_id.'/price-overrides', ['manual_total' => 1, 'reason' => 'Forbidden'])->assertForbidden();
        $this->actingAs($this->reviewer)->get('/timeline')->assertOk();
        $this->actingAs($this->reviewer)->post('/timeline/maintenance', [])->assertForbidden();
    }

    public function test_completed_history_is_atomic_manual_and_silent_without_occupancy_or_payment_receipts(): void
    {
        CustomerIdentity::create(['customer_id' => $this->customer->id, 'provider' => 'telegram', 'external_id' => '556677']);
        $current = $this->create();
        $this->assertGreaterThan(0, NotificationOutbox::where('deduplication_key', 'like', 'booking:'.$current->public_id.':%')->count(),
            'The actual outbox selector must find the known-positive current booking.');
        $booking = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-03', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Recorded old rental',
            'manualTotal' => 900, 'manualPriceReason' => 'Original agreed total'], $this->reviewer);
        $this->assertTrue($booking->historical_entry);
        $this->assertSame('Recorded old rental', $booking->statusHistory()->firstOrFail()->reason);
        $this->assertNull($booking->completed_at);
        $this->assertNull($booking->activated_at);
        $range = CompletedBookingRange::fromBooking($booking);
        $this->assertFalse($range->completionTimeVerified);
        $this->assertSame('2026-11-03T12:00:00+07:00', $range->endsAt->toIso8601String());
        $this->assertFalse($booking->occupancy()->exists());
        $this->assertSame(900, $booking->latestPriceSnapshot->final_total);
        $this->assertSame(2, $booking->priceSnapshots()->count());
        $this->assertSame(0, NotificationOutbox::where('deduplication_key', 'like', 'booking:'.$booking->public_id.':%')->count());
        $this->assertNull($booking->prepayment_received_at);
        $this->assertSame('historical', $booking->historical_entry ? 'historical' : 'standard');
        $this->expectException(BookingException::class);
        app(BookingService::class)->restoreCompletion($booking, BookingActor::admin($this->admin->id), 'Not a real completion', $booking->statusHistory()->first()->id);
    }

    public function test_historical_active_overdue_is_not_auto_completed_and_retains_physical_interval(): void
    {
        $booking = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-03', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Vehicle still issued']);
        $this->assertSame(BookingStatus::Active, $booking->bookingStatus());
        $this->assertTrue($booking->occupancy->blocks_availability);
        $this->assertSame(0, NotificationOutbox::where('deduplication_key', 'like', 'booking:'.$booking->public_id.':%')->count());
    }

    public function test_real_early_completion_of_historical_active_releases_its_remaining_historical_interval(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00', 'Asia/Bangkok'));
        $booking = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-05', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Already issued rental']);
        $prices = $booking->priceSnapshots()->get()->toArray();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 11:00', 'Asia/Bangkok'));
        $completed = app(BookingService::class)->complete($booking, BookingActor::admin($this->admin->id));
        $range = CompletedBookingRange::fromBooking($completed);
        $this->assertTrue($range->completionTimeVerified);
        $this->assertSame('2026-11-03T11:00:00+07:00', $range->endsAt->toIso8601String());
        $this->assertSame($prices, $completed->priceSnapshots()->get()->toArray());
        $this->assertSame('2026-11-05', $completed->ends_on->format('Y-m-d'));
        $this->assertFalse($completed->occupancy()->exists());
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00', 'Asia/Bangkok'));
        $next = $this->create(['startsOn' => '2026-11-03', 'endsOn' => '2026-11-05', 'pickupTime' => '11:00',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Completed,
            'historicalConfirmed' => true, 'historicalReason' => 'Next physical rental after actual early return']);
        $this->assertSame(BookingStatus::Completed, $next->bookingStatus());
    }

    public function test_early_return_without_times_frees_the_bike_for_a_past_entry_and_conflicts_name_the_booking(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00', 'Asia/Bangkok'));
        $first = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-10', 'pickupTime' => null, 'returnTime' => null,
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Issued']);
        $this->travelTo(CarbonImmutable::parse('2026-11-03 11:00', 'Asia/Bangkok'));
        app(BookingService::class)->complete($first, BookingActor::admin($this->admin->id));
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00', 'Asia/Bangkok'));

        $history = fn (string $startsOn, string $endsOn): Booking => $this->create(['startsOn' => $startsOn, 'endsOn' => $endsOn,
            'pickupTime' => null, 'returnTime' => null, 'entryMode' => 'historical', 'initialStatus' => BookingStatus::Completed,
            'historicalConfirmed' => true, 'historicalReason' => 'Next rental after the early return']);
        $this->assertSame(BookingStatus::Completed, $history('2026-11-04', '2026-11-05')->bookingStatus());

        $quote = $this->actingAs($this->admin)->getJson('/bookings/quote?'.http_build_query(['vehicle_id' => $this->vehicle->id,
            'starts_on' => '2026-11-03', 'ends_on' => '2026-11-04']))->assertOk();
        $this->assertFalse($quote->json('available'));
        $this->assertSame($first->public_id, $quote->json('conflicts.0.booking_public_id'));

        try {
            $history('2026-11-03', '2026-11-03');
            $this->fail('The same-day entry without a time must name the booking in the way.');
        } catch (BookingException $exception) {
            $this->assertSame('historical_booking_conflict', $exception->errorCode);
            $this->assertStringContainsString('#'.$first->public_id, $exception->getMessage());
            $this->assertStringContainsString('2026-11-03 11:00', $exception->getMessage());
        }
    }

    public function test_admin_corrects_a_late_completion_to_the_real_return_and_the_next_rental_fits(): void
    {
        // Rental 23 Dec 12:00 - 28 Dec 12:00; the bike came back on the 27th, but
        // "Complete" was pressed at 00:41 on the 28th.
        $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00', 'Asia/Bangkok'));
        $first = $this->create(['startsOn' => '2026-11-23', 'endsOn' => '2026-11-28', 'pickupTime' => '12:00', 'returnTime' => '12:00',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Issued']);
        $this->travelTo(CarbonImmutable::parse('2026-11-28 00:41', 'Asia/Bangkok'));
        app(BookingService::class)->complete($first, BookingActor::admin($this->admin->id));
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Bangkok'));

        $quote = fn () => $this->actingAs($this->admin)->getJson('/bookings/quote?'.http_build_query(['vehicle_id' => $this->vehicle->id,
            'starts_on' => '2026-11-27', 'ends_on' => '2026-12-02', 'pickup_time' => '18:00', 'return_time' => '18:00']))->assertOk();
        $this->assertFalse($quote()->json('available'));
        $this->assertSame('completed', $quote()->json('conflicts.0.status'));

        // Not before the pickup, not in the future.
        $this->actingAs($this->admin)->patchJson("/bookings/{$first->public_id}/returned-at", ['returned_on' => '2026-11-23', 'returned_time' => '11:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'return_before_pickup');
        $this->actingAs($this->admin)->patchJson("/bookings/{$first->public_id}/returned-at", ['returned_on' => '2026-12-01', 'returned_time' => '10:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'return_in_future');

        $this->actingAs($this->admin)->patchJson("/bookings/{$first->public_id}/returned-at", ['returned_on' => '2026-11-27', 'returned_time' => '18:00'])
            ->assertOk()->assertJsonPath('completed_at', '2026-11-27T18:00:00+07:00');
        $this->assertTrue(AuditLog::query()->where('action', 'booking.return_time_corrected')->where('subject_id', $first->public_id)->exists());

        $this->assertTrue($quote()->json('available'));
        $next = $this->create(['startsOn' => '2026-11-27', 'endsOn' => '2026-12-02', 'pickupTime' => '18:00', 'returnTime' => '18:00',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Next rental']);
        $this->assertSame(BookingStatus::Active, $next->bookingStatus());

        // Only a completed rental can be corrected.
        $this->actingAs($this->admin)->patchJson("/bookings/{$next->public_id}/returned-at", ['returned_on' => '2026-11-28', 'returned_time' => '10:00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'booking_not_completed');
    }

    public function test_vehicle_page_bookings_tab_shows_now_upcoming_and_history(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00', 'Asia/Bangkok'));
        $past = $this->create(['startsOn' => '2026-11-18', 'endsOn' => '2026-11-22',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Issued']);
        $current = $this->create(['startsOn' => '2026-11-23', 'endsOn' => '2026-11-26',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Issued']);
        $next = $this->create(['startsOn' => '2026-12-01', 'endsOn' => '2026-12-05']);

        $this->actingAs($this->admin)->get(route('vehicles.edit', $this->vehicle))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('vehicles/Edit')
                ->where('bookings.now.state', 'rented')
                ->where('bookings.now.booking_public_id', $current->public_id)
                ->where('bookings.now.next_starts_at', fn ($value) => str_starts_with((string) $value, '2026-12-01'))
                ->has('bookings.upcoming', 2)
                ->where('bookings.upcoming.0.public_id', $current->public_id)
                ->where('bookings.upcoming.1.public_id', $next->public_id)
                ->has('bookings.history', 1)
                ->where('bookings.history.0.public_id', $past->public_id)
                ->where('bookings.history.0.status', 'completed')
                ->where('bookings.counts.completed', 1));
    }

    public function test_quote_for_a_handed_over_rental_starting_today_checks_real_returns_like_saving(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-24 10:00', 'Asia/Bangkok'));
        $first = $this->create(['startsOn' => '2026-11-23', 'endsOn' => '2026-11-28', 'pickupTime' => '12:00', 'returnTime' => '12:00',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Issued']);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:04', 'Asia/Bangkok'));
        app(BookingService::class)->complete($first, BookingActor::admin($this->admin->id));
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Bangkok'));

        $query = ['vehicle_id' => $this->vehicle->id, 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-02', 'pickup_time' => '08:00', 'return_time' => '08:00'];
        $handedOver = $this->actingAs($this->admin)->getJson('/bookings/quote?'.http_build_query([...$query, 'entry_mode' => 'historical']))->assertOk();
        $this->assertFalse($handedOver->json('available'));
        $this->assertSame($first->public_id, $handedOver->json('conflicts.0.booking_public_id'));
        $this->assertSame('completed', $handedOver->json('conflicts.0.status'));
    }

    public function test_real_late_completion_of_historical_active_prevents_rewriting_its_extra_physical_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-02 10:00', 'Asia/Bangkok'));
        $booking = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-03', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Already issued rental']);
        $this->travelTo(CarbonImmutable::parse('2026-11-05 11:00', 'Asia/Bangkok'));
        $completed = app(BookingService::class)->complete($booking, BookingActor::admin($this->admin->id));
        $this->assertSame('2026-11-05T11:00:00+07:00', app(BookingAvailabilityService::class)->bookingInterval($completed)->endsAt->setTimezone('Asia/Bangkok')->toIso8601String());
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00', 'Asia/Bangkok'));
        $this->expectException(BookingException::class);
        $this->expectExceptionMessage('The vehicle is taken at that time');
        $this->create(['startsOn' => '2026-11-03', 'endsOn' => '2026-11-05', 'pickupTime' => '12:00', 'returnTime' => '10:00',
            'entryMode' => 'historical', 'initialStatus' => BookingStatus::Completed,
            'historicalConfirmed' => true, 'historicalReason' => 'Conflicting record during actual late return']);
    }

    public function test_historical_overlap_checks_completed_history_but_exact_return_allows_next_pickup(): void
    {
        $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-03', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Old rental']);
        $next = $this->create(['startsOn' => '2026-11-03', 'endsOn' => '2026-11-05', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Next old rental']);
        $this->assertNotNull($next->id);
        $this->expectException(BookingException::class);
        $this->create(['startsOn' => '2026-11-02', 'endsOn' => '2026-11-04', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Conflicting record']);
    }

    public function test_same_day_handover_allows_equality_but_blocks_one_minute_overlap_and_unknown_hours(): void
    {
        $first = $this->create();
        $availability = app(BookingAvailabilityService::class);
        $this->assertTrue($availability->isAvailable($this->vehicle, '2026-11-15', '2026-11-18', pickupTime: '12:00', returnTime: '12:00'));
        $this->assertFalse($availability->isAvailable($this->vehicle, '2026-11-15', '2026-11-18', pickupTime: '11:59', returnTime: '12:00'));
        $this->assertFalse($availability->isAvailable($this->vehicle, '2026-11-15', '2026-11-18'));
        $second = $this->create(['startsOn' => '2026-11-15', 'endsOn' => '2026-11-18']);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_extension_preserves_old_manual_price_and_replay_never_double_charges_or_notifies(): void
    {
        $booking = $this->create(['manualTotal' => 1650, 'manualPriceReason' => 'Original manual price']);
        $base = $booking->latestPriceSnapshot;
        $old = $base->getRawOriginal();
        $input = $this->payload($booking);
        $service = app(BookingExtensionService::class);
        $result = $service->extend($booking, $this->admin, $input);
        $this->assertFalse($result['replayed']);
        $this->assertSame(2150, $result['booking']->latestPriceSnapshot->final_total);
        $this->assertSame(7, $result['booking']->latestPriceSnapshot->total_days);
        $this->assertSame($old, $base->fresh()->getRawOriginal());
        $this->assertSame('extension', $result['booking']->latestPriceSnapshot->getRawOriginal('pricing_source'));
        $auditCount = AuditLog::count();
        $notifications = NotificationOutbox::count();
        $replay = $service->extend($booking, $this->admin, $input);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(1, BookingExtension::count());
        $this->assertSame(3, $booking->priceSnapshots()->count());
        $this->assertSame($auditCount, AuditLog::count());
        $this->assertSame($notifications, NotificationOutbox::count());
    }

    public function test_different_operation_key_from_same_captured_state_is_stale_and_reused_key_cannot_change_amount(): void
    {
        $booking = $this->create();
        $input = $this->payload($booking);
        $service = app(BookingExtensionService::class);
        $service->extend($booking, $this->admin, $input);
        foreach ([array_replace($input, ['idempotency_key' => (string) Str::uuid()]), array_replace($input, ['surcharge' => 501])] as $index => $invalid) {
            try {
                $service->extend($booking, $this->admin, $invalid);
                $this->fail('Stale or reused operation accepted.');
            } catch (BookingException $exception) {
                $this->assertSame($index === 0 ? 'booking_extension_stale' : 'idempotency_key_reused', $exception->errorCode);
            }
        }
        $this->assertSame(1, BookingExtension::count());
    }

    public function test_time_only_zero_surcharge_extension_has_no_invented_extra_day_or_suggestion(): void
    {
        $booking = $this->create();
        $service = app(BookingExtensionService::class);
        $quote = $service->quote($booking, $this->admin, '2026-11-15', '14:00');
        $this->assertNull($quote['suggested_surcharge']);
        $this->assertSame(0, $quote['proposed']['added_days']);
        $result = $service->extend($booking, $this->admin, $this->payload($booking, ['ends_on' => '2026-11-15', 'return_time' => '14:00', 'surcharge' => 0]));
        $this->assertSame(1500, $result['booking']->latestPriceSnapshot->final_total);
        $this->assertSame(5, $result['booking']->latestPriceSnapshot->total_days);
        $this->assertSame('14:00', substr($result['booking']->return_time, 0, 5));
    }

    public function test_extension_collision_rolls_back_dates_snapshot_ledger_audit_and_notifications(): void
    {
        $booking = $this->create();
        $this->create(['startsOn' => '2026-11-16', 'endsOn' => '2026-11-20']);
        $counts = [AuditLog::count(), NotificationOutbox::count(), $booking->priceSnapshots()->count()];
        try {
            app(BookingExtensionService::class)->extend($booking, $this->admin, $this->payload($booking));
            $this->fail('Collision accepted.');
        } catch (BookingException $exception) {
            $this->assertSame('vehicle_unavailable', $exception->errorCode);
        }
        $this->assertSame('2026-11-15', $booking->fresh()->ends_on->toDateString());
        $this->assertSame($counts, [AuditLog::count(), NotificationOutbox::count(), $booking->priceSnapshots()->count()]);
        $this->assertSame(0, BookingExtension::count());
    }

    public function test_operator_create_and_owner_extend_accept_integer_strings_and_reject_blank_surcharge(): void
    {
        $this->withoutVite();
        $this->actingAs($this->reviewer)->post('/bookings', [
            'customer_mode' => 'existing', 'customer_id' => $this->customer->id, 'vehicle_id' => $this->vehicle->id,
            'starts_on' => '2026-11-10', 'ends_on' => '2026-11-15', 'pickup_time' => '12:00', 'return_time' => '12:00',
            'source' => 'admin_manual', 'initial_status' => 'approved', 'manual_total' => '1650', 'override_reason' => 'Agreed total',
        ])->assertRedirect();
        $booking = Booking::where('vehicle_id', $this->vehicle->id)->sole();
        $this->assertSame(1650, $booking->latestPriceSnapshot->final_total);
        $this->postJson('/bookings/'.$booking->public_id.'/extensions', $this->payload($booking))->assertForbidden();
        $this->actingAs($this->admin);
        $payload = $this->payload($booking, ['surcharge' => '']);
        $this->postJson('/bookings/'.$booking->public_id.'/extensions', $payload)->assertUnprocessable()->assertJsonValidationErrors('surcharge');
        $this->assertSame(0, BookingExtension::count());
        $payload['surcharge'] = '0';
        $this->postJson('/bookings/'.$booking->public_id.'/extensions', $payload)->assertOk()
            ->assertJsonPath('data.extension.previous_total', 1650)->assertJsonPath('data.extension.surcharge', 0)
            ->assertJsonPath('data.extension.new_total', 1650)->assertJsonPath('data.replayed', false);
        $this->postJson('/bookings/'.$booking->public_id.'/extensions', $payload)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertSame(1, BookingExtension::count());
    }

    public function test_completed_today_requires_real_return_time_and_unconfirmed_history_cannot_be_created(): void
    {
        foreach ([['returnTime' => null], ['historicalConfirmed' => false]] as $invalid) {
            try {
                $this->create(array_replace(['startsOn' => '2026-11-05', 'endsOn' => '2026-11-06', 'returnTime' => '11:00',
                    'entryMode' => 'historical', 'initialStatus' => BookingStatus::Completed,
                    'historicalConfirmed' => true, 'historicalReason' => 'Actual old rental'], $invalid));
                $this->fail('Incomplete historical confirmation accepted.');
            } catch (BookingException $exception) {
                $this->assertSame(422, $exception->httpStatus);
            }
        }
        $this->assertSame(0, Booking::count());
    }

    public function test_public_calendar_marks_partial_return_day_and_exact_selected_end_capabilities_without_private_data(): void
    {
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        $booking = $this->create(['returnTime' => '14:00']);
        $calendar = app(PublicAvailability::class)->calendar($this->vehicle, '2026-11-14', '2026-11-20', '2026-11-16');
        $days = array_column($calendar['day_availability'], null, 'date');
        $this->assertSame('busy', $days['2026-11-14']['state']);
        $this->assertSame('partial', $days['2026-11-15']['state']);
        $this->assertFalse($days['2026-11-15']['can_start']);
        $this->assertTrue($days['2026-11-16']['can_start']);
        $this->assertFalse($days['2026-11-18']['can_end']);
        $this->assertTrue($days['2026-11-19']['can_end']);
        $this->assertSame([['starts_on' => '2026-11-14', 'ends_on' => '2026-11-14']], $calendar['busy']);
        $json = json_encode($calendar);
        $this->assertStringNotContainsString($booking->public_id, $json);
        $this->assertStringNotContainsString('customer', $json);
    }

    public function test_global_calendar_activation_denies_rollback_even_to_current_policy_aware_code(): void
    {
        // Isolate pricing authority from the independent reviewer-generation guard.
        $this->reviewer->forceFill(['role' => 'full_admin'])->save();
        $this->artisan('operations:rollback-guard', ['target_backend' => base_path()])
            ->expectsOutputToContain('global pricing authority')->assertFailed();
    }

    public function test_damaged_interval_generation_cannot_reach_current_policy_filename_success(): void
    {
        $this->reviewer->forceFill(['role' => 'full_admin'])->save();
        Schema::table('vehicle_occupancies', fn ($table) => $table->dropColumn('interval_precision'));
        $this->artisan('operations:rollback-guard', ['target_backend' => base_path()])
            ->expectsOutputToContain('Pricing/interval generation inspection failed')->assertFailed();
    }

    public function test_confirming_a_rental_closes_only_physically_overlapping_pending_requests(): void
    {
        $touching = $this->create(['startsOn' => '2026-11-15', 'endsOn' => '2026-11-18', 'initialStatus' => BookingStatus::Pending]);
        $overlapping = $this->create(['startsOn' => '2026-11-15', 'endsOn' => '2026-11-18', 'pickupTime' => '11:59', 'initialStatus' => BookingStatus::Pending]);
        $confirmed = $this->create();
        $this->assertTrue(app(BookingAvailabilityService::class)->bookingInterval($overlapping, false)->overlaps(app(BookingAvailabilityService::class)->bookingInterval($confirmed, false)));
        $this->assertSame(BookingStatus::Pending, $touching->fresh()->bookingStatus());
        $this->assertSame(BookingStatus::CancelledUnavailable, $overlapping->fresh()->bookingStatus());
    }

    public function test_historical_google_events_skip_old_pickup_but_current_extension_and_completion_update_return(): void
    {
        config(['google_calendar.enabled' => true, 'google_calendar.driver' => 'local',
            'google_calendar.calendars.pickup' => 'synthetic-pickup', 'google_calendar.calendars.return' => 'synthetic-return']);
        CustomerIdentity::create(['customer_id' => $this->customer->id, 'provider' => 'telegram', 'external_id' => '445566']);
        $completed = $this->create(['startsOn' => '2026-11-01', 'endsOn' => '2026-11-03', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Completed, 'historicalConfirmed' => true, 'historicalReason' => 'Old completed rental']);
        $this->assertSame(0, GoogleCalendarEvent::where('booking_id', $completed->id)->count());
        $active = $this->create(['startsOn' => '2026-11-04', 'endsOn' => '2026-11-08', 'entryMode' => 'historical',
            'initialStatus' => BookingStatus::Active, 'historicalConfirmed' => true, 'historicalReason' => 'Still issued']);
        $this->assertSame(['return'], GoogleCalendarEvent::where('booking_id', $active->id)->pluck('event_type')->all());
        $result = app(BookingExtensionService::class)->extend($active, $this->admin, $this->payload($active, ['ends_on' => '2026-11-10']));
        $this->assertSame(2, GoogleCalendarOutbox::where('booking_id', $active->id)->count());
        $this->assertSame(1, NotificationOutbox::where('deduplication_key', 'like', 'booking:'.$active->public_id.':%')->where('event_type', 'booking.dates_changed')->count());
        app(BookingService::class)->complete($result['booking'], BookingActor::admin($this->admin->id));
        $this->assertSame(3, GoogleCalendarOutbox::where('booking_id', $active->id)->count());
        $this->assertSame(0, GoogleCalendarEvent::where('booking_id', $active->id)->where('event_type', 'pickup')->count());
    }

    public function test_customer_bot_extension_projection_contains_financial_arithmetic_without_private_reason_or_actor(): void
    {
        $booking = $this->create(['manualTotal' => 1650, 'manualPriceReason' => 'Original agreement']);
        $result = app(BookingExtensionService::class)->extend($booking, $this->admin,
            $this->payload($booking, ['reason' => 'PRIVATE-ADMIN-EXTENSION-REASON']));
        $data = app(BotApiPresenter::class)->booking($result['booking']);
        $this->assertSame(['previous_total' => 1650, 'surcharge' => 500, 'new_total' => 2150,
            'added_days' => 2, 'total_days' => 7, 'currency' => 'THB'], $data['price']['extension']);
        $this->assertStringNotContainsString('PRIVATE-ADMIN-EXTENSION-REASON', json_encode($data));
        $this->assertArrayNotHasKey('actor', $data['price']['extension']);
    }

    public function test_old_operation_replay_after_a_later_extension_never_rewinds_current_dates_or_charges_again(): void
    {
        $booking = $this->create(['manualTotal' => 1650, 'manualPriceReason' => 'Original agreement']);
        $service = app(BookingExtensionService::class);
        $firstInput = $this->payload($booking);
        $first = $service->extend($booking, $this->admin, $firstInput);
        $second = $service->extend($first['booking'], $this->admin, $this->payload($first['booking'], ['ends_on' => '2026-11-20', 'surcharge' => 700]));
        $counts = [AuditLog::count(), NotificationOutbox::count(), $booking->priceSnapshots()->count()];
        $replay = $service->extend($booking, $this->admin, [...$firstInput, 'idempotency_key' => strtoupper($firstInput['idempotency_key'])]);
        $this->assertTrue($replay['replayed']);
        $this->assertSame($first['extension']->id, $replay['extension']->id);
        $this->assertSame('2026-11-20', $replay['booking']->ends_on->toDateString());
        $this->assertSame(2850, $replay['booking']->latestPriceSnapshot->final_total);
        $this->assertSame($second['extension']->result_price_snapshot_id, $replay['booking']->latestPriceSnapshot->id);
        $this->assertSame(2, $booking->extensions()->count());
        $this->assertSame($counts, [AuditLog::count(), NotificationOutbox::count(), $booking->priceSnapshots()->count()]);
    }

    public function test_seconds_only_existing_time_change_invalidates_captured_extension_state(): void
    {
        $booking = $this->create();
        $input = $this->payload($booking);
        $booking->forceFill(['return_time' => '12:00:30'])->save();
        app(BookingAvailabilityService::class)->syncBookingOccupancy($booking);
        try {
            app(BookingExtensionService::class)->extend($booking, $this->admin, $input);
            $this->fail('A seconds-only end change was silently accepted with stale state.');
        } catch (BookingException $exception) {
            $this->assertSame('booking_extension_stale', $exception->errorCode);
        }
        $this->assertSame('12:00:30', $booking->fresh()->return_time);
        $this->assertSame(0, $booking->extensions()->count());
        $this->assertSame(1, $booking->priceSnapshots()->count());
    }

    public function test_extension_preserves_full_existing_seconds_in_ledger_and_audit_but_displays_minute_dto(): void
    {
        $booking = $this->create();
        $booking->forceFill(['return_time' => '12:00:30'])->save();
        app(BookingAvailabilityService::class)->syncBookingOccupancy($booking);
        $result = app(BookingExtensionService::class)->extend($booking, $this->admin,
            $this->payload($booking, ['return_time' => '14:00']));
        $ledger = $result['extension']->fresh();
        $this->assertSame('12:00:30', $ledger->previous_return_time);
        $this->assertSame('14:00:00', $ledger->return_time);
        foreach (['booking.extended', 'booking.dates_changed'] as $action) {
            $audit = AuditLog::where('subject_id', $booking->public_id)->where('action', $action)->sole();
            $this->assertSame('12:00:30', $audit->old_values['return_time']);
            $this->assertSame('14:00:00', $audit->new_values['return_time']);
        }
        $dto = app(AdminBookingPresenter::class)->extension($ledger);
        $this->assertSame('12:00', $dto['previous_return_time']);
        $this->assertSame('14:00', $dto['return_time']);
        $context = app(BookingExtensionService::class)->context($result['booking']);
        $this->assertSame('14:00', $context['previous']['return_time']);
        $this->assertSame(2000, $result['booking']->latestPriceSnapshot->final_total);
    }
}
