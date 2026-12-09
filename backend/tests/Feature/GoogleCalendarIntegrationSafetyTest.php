<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\ChangeBookingDatesData;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingEventRecorder;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Integrations\GoogleCalendar\Enums\GoogleCalendarEventType;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarBookingSyncService;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarEventPayloadBuilder;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarOutboxService;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarOutboxWorker;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarReconciliationService;
use App\Domain\Integrations\GoogleCalendar\Services\GoogleCalendarReconciliationWorker;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\GoogleCalendarEvent;
use App\Models\GoogleCalendarOutbox;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePriceTier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class GoogleCalendarIntegrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00:00', 'Asia/Bangkok'));
    }

    public function test_default_disabled_actual_booking_create_cancel_never_writes_calendar_rows(): void
    {
        $this->assertFalse((bool) config('google_calendar.enabled'));
        $booking = $this->realBooking();
        app(BookingService::class)->cancelByAdmin($booking, BookingActor::admin(User::factory()->create()->id), 'Synthetic cancellation');
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->bookingStatus());
        $this->assertDatabaseCount('google_calendar_events', 0);
        $this->assertDatabaseCount('google_calendar_outbox', 0);
        $this->assertDatabaseCount('google_calendar_reconciliations', 0);
        $this->assertSame(['claimed' => 0, 'processed' => 0, 'failed' => 0], app(GoogleCalendarOutboxWorker::class)->processBatch());
        Http::assertNothingSent();
    }

    public function test_enabled_missing_ids_preserves_creation_cancel_intent_and_heals_current_delete(): void
    {
        config(['google_calendar.enabled' => true, 'google_calendar.driver' => 'google',
            'google_calendar.calendars.pickup' => null, 'google_calendar.calendars.return' => null]);
        $booking = $this->realBooking();
        $this->assertSame(2, GoogleCalendarEvent::query()->whereNull('calendar_id')->where('last_error', GoogleCalendarBookingSyncService::CONFIGURATION_ERROR)->count());
        $this->assertDatabaseCount('google_calendar_outbox', 0);
        app(BookingService::class)->cancelByAdmin($booking, BookingActor::admin(User::factory()->create()->id), 'Synthetic cancellation');
        $this->assertSame(BookingStatus::Cancelled, $booking->fresh()->bookingStatus());
        $this->artisan('google-calendar:process-outbox')->assertFailed();
        $this->configured();
        $this->artisan('google-calendar:backfill', $this->apply('deferred'))->assertSuccessful();
        $this->assertSame(2, GoogleCalendarOutbox::query()->where('operation', 'delete')->count());
        $this->assertSame(0, GoogleCalendarEvent::query()->whereNull('calendar_id')->count());
        Http::assertNothingSent();
    }

    public function test_unbound_intent_cannot_be_claimed_reconciled_or_sent_even_after_ids_are_fixed(): void
    {
        config(['google_calendar.enabled' => true, 'google_calendar.calendars.pickup' => null, 'google_calendar.calendars.return' => null]);
        $booking = $this->fixture(BookingStatus::Approved);
        app(GoogleCalendarBookingSyncService::class)->recordStatusChange($booking, null, BookingStatus::Approved);
        app(GoogleCalendarReconciliationService::class)->request($booking, GoogleCalendarEventType::Pickup);
        $this->configured();
        $this->assertNull(app(GoogleCalendarOutboxWorker::class)->claimNext());
        $this->assertNull(app(GoogleCalendarReconciliationWorker::class)->claimNext());
        $this->assertNull(app(GoogleCalendarOutboxService::class)->reconcile($booking, GoogleCalendarEventType::Pickup, 'synthetic'));
        $this->assertDatabaseCount('google_calendar_outbox', 0);
        $this->assertSame(0, GoogleCalendarEvent::query()->sum('last_requested_revision'));
        config(['google_calendar.calendars.pickup' => null]);
        $this->artisan('google-calendar:convergence-status')->expectsOutputToContain('pickup_calendar_id_not_configured')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_old_approved_without_mapping_is_queued_on_eligible_date_change(): void
    {
        $booking = $this->realBooking(BookingStatus::Approved);
        $this->configured();
        app(BookingService::class)->changeDates($booking, new ChangeBookingDatesData('2026-08-11', '2026-08-14', '10:00', '12:00'), BookingActor::admin(User::factory()->create()->id));
        $this->assertDatabaseCount('google_calendar_events', 2);
        $this->assertDatabaseCount('google_calendar_outbox', 2);
    }

    public function test_old_approved_pickup_only_edit_initializes_both_events(): void
    {
        $booking = $this->realBooking(BookingStatus::Approved);
        $this->configured();
        app(BookingService::class)->changeDates($booking, new ChangeBookingDatesData('2026-08-10', '2026-08-13', '11:00', '12:00'), BookingActor::admin(User::factory()->create()->id));
        $this->assertDatabaseCount('google_calendar_events', 2);
        $this->assertDatabaseCount('google_calendar_outbox', 2);
    }

    public function test_backfill_dry_run_scope_pagination_and_idempotent_mutation_audit(): void
    {
        $this->configured();
        // Keep IDs offset even on SQLite, as PostgreSQL sequences are in the joined suite.
        $this->fixture(BookingStatus::Expired, '2026-01-01', '2026-01-04');
        $bookingIds = [];
        for ($i = 0; $i < 105; $i++) {
            $bookingIds[] = $this->fixture(BookingStatus::Active, '2026-01-01', '2026-01-04')->id;
        }
        // PostgreSQL sequences survive transaction rollback/committed race fixtures.
        // The cursor is the actual 100th booking ID, never a row-count assumption.
        $firstPageCursor = $bookingIds[99];
        $this->fixture(BookingStatus::Pending, '2026-08-03', '2026-08-06', ['pending_expires_at' => now()->subSecond()]);
        $this->artisan('google-calendar:backfill', ['--limit' => 100])->expectsOutputToContain('has_more=true')->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_events', 0);
        $this->artisan('google-calendar:backfill', [...$this->apply(), '--limit' => 100])->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 200);
        $this->artisan('google-calendar:backfill', [...$this->apply(), '--after-id' => $firstPageCursor])->expectsOutputToContain('has_more=false')->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 210);
        $audit = AuditLog::query()->where('action', 'google_calendar.backfill_queued')->count();
        $this->artisan('google-calendar:backfill', [...$this->apply(), '--after-id' => $firstPageCursor])->expectsOutputToContain('5 unchanged')->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 210);
        $this->assertSame($audit, AuditLog::query()->where('action', 'google_calendar.backfill_queued')->count());
    }

    public function test_mapped_repair_after_disabled_restore_uses_new_history_generation_then_noops(): void
    {
        $this->configured();
        $booking = $this->fixture(BookingStatus::Active);
        $events = app(BookingEventRecorder::class);
        $events->recordStatus($booking, null, BookingStatus::Active, BookingActor::system());
        DB::table('bookings')->where('id', $booking->id)->update(['status' => 'completed']);
        $events->recordStatus($booking->fresh(), BookingStatus::Active, BookingStatus::Completed, BookingActor::system());
        config(['google_calendar.enabled' => false]);
        DB::table('bookings')->where('id', $booking->id)->update(['status' => 'active']);
        $events->recordStatus($booking->fresh(), BookingStatus::Completed, BookingStatus::Active, BookingActor::system(), 'Synthetic restore', ['action' => 'restored_completion']);
        $this->assertDatabaseCount('google_calendar_outbox', 4);
        $this->configured();
        $this->artisan('google-calendar:backfill', $this->apply('mapped'))->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 6);
        $fingerprint = GoogleCalendarEvent::query()->where('event_type', 'pickup')->value('last_desired_fingerprint');
        $this->artisan('google-calendar:backfill', $this->apply('mapped'))->expectsOutputToContain('1 unchanged')->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 6);
        $this->assertSame($fingerprint, GoogleCalendarEvent::query()->where('event_type', 'pickup')->value('last_desired_fingerprint'));
    }

    public function test_fingerprint_revision_and_outbox_roll_back_atomically(): void
    {
        $this->configured();
        $booking = $this->fixture(BookingStatus::Approved);
        try {
            DB::transaction(function () use ($booking): void {
                app(GoogleCalendarBookingSyncService::class)->recordStatusChange($booking, null, BookingStatus::Approved, 'backfill:atomic');
                $this->assertNotNull(GoogleCalendarEvent::query()->first()->last_desired_fingerprint);
                throw new \RuntimeException('Synthetic rollback');
            });
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic rollback', $e->getMessage());
        }
        $this->assertDatabaseCount('google_calendar_events', 0);
        $this->assertDatabaseCount('google_calendar_outbox', 0);
    }

    public function test_status_labels_all_day_and_bangkok_times_are_distinct(): void
    {
        foreach ([[BookingStatus::Pending, 'PENDING APPROVAL / AWAITING CONFIRMATION'], [BookingStatus::Approved, 'APPROVED'],
            [BookingStatus::Active, 'ACTIVE'], [BookingStatus::Completed, 'COMPLETED'], [BookingStatus::NoShow, 'NO SHOW']] as [$status, $label]) {
            $booking = $this->fixture($status);
            $payload = app(GoogleCalendarEventPayloadBuilder::class)->build($booking, GoogleCalendarEventType::Pickup);
            $this->assertStringStartsWith('Status: '.$label."\n", $payload['description']);
            $this->assertStringEndsWith('| 🏍 '.$label, $payload['summary']);
            $this->assertSame(['date' => '2026-08-10'], $payload['start']);
            DB::table('bookings')->where('id', $booking->id)->update(['pickup_time' => '10:00:00']);
            $timed = app(GoogleCalendarEventPayloadBuilder::class)->build($booking->fresh(), GoogleCalendarEventType::Pickup);
            $this->assertSame('Asia/Bangkok', $timed['start']['timeZone']);
            $this->assertStringEndsWith('+07:00', $timed['start']['dateTime']);
        }
    }

    public function test_nonpayload_payment_or_note_edits_do_not_invalidate_backfill_fingerprint(): void
    {
        $this->configured();
        $booking = $this->fixture(BookingStatus::Approved);
        $this->artisan('google-calendar:backfill', $this->apply())->assertSuccessful();
        DB::table('bookings')->where('id', $booking->id)->update(['admin_note' => 'Synthetic note', 'prepayment_amount' => '1500.00', 'details_version' => 2]);
        $this->artisan('google-calendar:backfill', $this->apply())->expectsOutputToContain('1 unchanged')->assertSuccessful();
        $this->assertDatabaseCount('google_calendar_outbox', 2);
    }

    public function test_eligible_scope_keeps_current_approved_and_live_pending_but_excludes_closed_requests(): void
    {
        $this->configured();
        $approved = $this->fixture(BookingStatus::Approved, '2026-07-20', '2026-08-03');
        $pending = $this->fixture(BookingStatus::Pending, '2026-08-01', '2026-08-04', ['pending_expires_at' => now()->addHour()]);
        $past = $this->fixture(BookingStatus::Approved, '2026-07-01', '2026-07-04');
        $closed = $this->fixture(BookingStatus::Pending, '2026-08-10', '2026-08-13', ['pending_expires_at' => now()->subSecond()]);
        $this->artisan('google-calendar:backfill', [...$this->apply(), '--from' => '2026-08-02'])->assertSuccessful();
        $this->assertDatabaseHas('google_calendar_events', ['booking_id' => $approved->id]);
        $this->assertDatabaseHas('google_calendar_events', ['booking_id' => $pending->id]);
        $this->assertDatabaseMissing('google_calendar_events', ['booking_id' => $past->id]);
        $this->assertDatabaseMissing('google_calendar_events', ['booking_id' => $closed->id]);
    }

    public function test_bound_calendar_ids_are_not_moved_after_configuration_changes(): void
    {
        $this->configured();
        $booking = $this->fixture(BookingStatus::Approved);
        $this->artisan('google-calendar:backfill', $this->apply())->assertSuccessful();
        config(['google_calendar.calendars.pickup' => 'changed-pickup', 'google_calendar.calendars.return' => 'changed-return']);
        $this->artisan('google-calendar:backfill', $this->apply('mapped'))->expectsOutputToContain('1 unchanged')->assertSuccessful();
        $this->assertDatabaseHas('google_calendar_events', ['booking_id' => $booking->id, 'event_type' => 'pickup', 'calendar_id' => 'synthetic-pickup']);
        $this->assertDatabaseHas('google_calendar_events', ['booking_id' => $booking->id, 'event_type' => 'return', 'calendar_id' => 'synthetic-return']);
        $this->assertDatabaseCount('google_calendar_outbox', 2);
    }

    public function test_real_restore_completion_updates_same_event_ids_without_touching_price_or_payments(): void
    {
        $this->configured();
        $booking = $this->realBooking(BookingStatus::Approved);
        $service = app(BookingService::class);
        $actor = BookingActor::admin(User::factory()->create()->id);
        DB::table('bookings')->where('id', $booking->id)->update(['prepayment_amount' => '1500.00', 'prepayment_currency' => 'THB', 'prepayment_received_at' => now()]);
        $active = $service->activate($booking->fresh(), $actor);
        $completed = $service->complete($active, $actor);
        $token = (int) $completed->statusHistory()->reorder('id', 'desc')->first()->id;
        $ids = GoogleCalendarEvent::query()->where('booking_id', $booking->id)->orderBy('event_type')->pluck('google_event_id')->all();
        $priceIds = $completed->priceSnapshots()->pluck('id')->all();
        $fields = ['starts_on', 'ends_on', 'pickup_time', 'return_time', 'contact_snapshot', 'prepayment_amount', 'prepayment_currency', 'prepayment_received_at'];
        $before = array_intersect_key($completed->getRawOriginal(), array_flip($fields));
        $restored = $service->restoreCompletion($completed, $actor, 'Synthetic mistaken completion', $token, 'synthetic-restore');
        $this->assertSame(BookingStatus::Active, $restored->bookingStatus());
        $this->assertSame($priceIds, $restored->priceSnapshots()->pluck('id')->all());
        $this->assertSame($before, array_intersect_key($restored->getRawOriginal(), array_flip($fields)));
        $this->assertSame($ids, GoogleCalendarEvent::query()->where('booking_id', $booking->id)->orderBy('event_type')->pluck('google_event_id')->all());
        $this->assertSame(2, GoogleCalendarEvent::query()->where('booking_id', $booking->id)->where('last_requested_revision', 4)->count());
        $this->assertStringStartsWith("Status: ACTIVE\n", app(GoogleCalendarEventPayloadBuilder::class)->build($restored, GoogleCalendarEventType::Pickup)['description']);
        $service->restoreCompletion($restored, $actor, 'Synthetic repeated restore', $token, 'synthetic-restore-repeat');
        $this->assertSame(8, GoogleCalendarOutbox::query()->where('booking_id', $booking->id)->count());
    }

    public function test_rollback_guard_refuses_google_rows_and_partial_migration_generation(): void
    {
        $target = storage_path('framework/testing/calendar-target-'.bin2hex(random_bytes(6)));
        mkdir($target.'/app/Domain/Bookings/Services', 0777, true);
        file_put_contents($target.'/artisan', '<?php // inert target fixture');
        file_put_contents($target.'/app/Domain/Bookings/Services/PendingRequestPolicy.php', '<?php // inert policy marker');
        $this->artisan('operations:rollback-guard', ['target_backend' => $target])->assertSuccessful();
        DB::table('migrations')->where('migration', '2026_11_05_000005_add_google_calendar_remote_verification')->delete();
        $this->artisan('operations:rollback-guard', ['target_backend' => $target])->expectsOutputToContain('Google Calendar schema')->assertFailed();
    }

    public function test_rollback_guard_rejects_never_published_configuration_intent(): void
    {
        $target = storage_path('framework/testing/calendar-intent-target-'.bin2hex(random_bytes(6)));
        mkdir($target.'/app/Domain/Bookings/Services', 0777, true);
        file_put_contents($target.'/artisan', '<?php // inert target fixture');
        file_put_contents($target.'/app/Domain/Bookings/Services/PendingRequestPolicy.php', '<?php // inert policy marker');
        config(['google_calendar.enabled' => true]);
        $booking = $this->fixture(BookingStatus::Approved);
        app(GoogleCalendarBookingSyncService::class)->recordStatusChange($booking, null, BookingStatus::Approved);
        $this->artisan('operations:rollback-guard', ['target_backend' => $target])->expectsOutputToContain('persisted Google Calendar')->assertFailed();
    }

    private function configured(): void
    {
        config(['google_calendar.enabled' => true, 'google_calendar.driver' => 'local', 'google_calendar.calendars.pickup' => 'synthetic-pickup', 'google_calendar.calendars.return' => 'synthetic-return']);
    }

    private function apply(string $scope = 'eligible'): array
    {
        return ['--scope' => $scope, '--apply' => true, '--confirm' => 'QUEUE_GOOGLE_CALENDAR_BACKFILL'];
    }

    private function fixture(BookingStatus $status, string $start = '2026-08-10', string $end = '2026-08-13', array $extra = []): Booking
    {
        $booking = Booking::factory()->create(['starts_on' => $start, 'ends_on' => $end]);
        DB::table('bookings')->where('id', $booking->id)->update(['status' => $status->value, ...$extra]);

        return $booking->fresh();
    }

    private function realBooking(BookingStatus $status = BookingStatus::Pending): Booking
    {
        $this->seed();
        PricingCalendarSetup::activate();
        $customer = Customer::factory()->create();
        $vehicle = Vehicle::factory()->create(['is_active' => true]);
        $admin = User::factory()->create();
        $season = PricingSeason::query()->where('key', PricingSeasonKey::Low->value)->firstOrFail();
        VehiclePriceTier::query()->create(['vehicle_id' => $vehicle->id, 'pricing_season_id' => $season->id, 'tier_key' => PricingTier::OneDay, 'min_days' => 1, 'max_days' => 6, 'anchor_days' => 1, 'package_total' => 300, 'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);

        return app(BookingService::class)->create(new CreateBookingData(customerId: $customer->id, vehicleId: $vehicle->id, startsOn: '2026-08-10', endsOn: '2026-08-13', source: BookingSource::AdminManual, initialStatus: $status, pickupTime: '10:00', returnTime: '12:00'), BookingActor::admin($admin->id));
    }
}
