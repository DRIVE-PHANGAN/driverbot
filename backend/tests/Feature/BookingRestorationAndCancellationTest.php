<?php

namespace Tests\Feature;

use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\Services\MaintenanceService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Bookings\Services\CustomerCancellationPolicy;
use App\Domain\Integrations\Bot\Presenters\BotApiPresenter;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\CustomerAccount;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BookingRestorationAndCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private BookingService $bookings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00:00', 'Asia/Bangkok'));
        config(['website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'customer_auth.enabled' => false, 'business.manager_telegram' => null,
            'notifications.telegram.bot_token' => null, 'notifications.telegram.admin_chat_id' => null]);
        $this->admin = User::factory()->create();
        $this->bookings = app(BookingService::class);
    }

    #[DataProvider('cutoffProvider')]
    public function test_server_and_bot_use_exact_same_17_day_boundary(string $at, bool $allowed): void
    {
        $booking = $this->booking(BookingStatus::Approved);
        $this->travelTo(CarbonImmutable::parse($at));
        $policy = app(CustomerCancellationPolicy::class)->describe($booking);
        $bot = app(BotApiPresenter::class)->booking($booking);
        $this->assertSame($allowed, $policy['can_cancel']);
        $this->assertSame($policy, $bot['cancellation']);
        $before = $booking->paymentsSummary();
        if ($allowed) {
            $cancelled = $this->bookings->cancelByClient($booking, BookingActor::customer($booking->customer_id));
            $this->assertSame(BookingStatus::CancelledByClient, $cancelled->bookingStatus());
        } else {
            $this->failure(fn () => $this->bookings->cancelByClient($booking, BookingActor::customer($booking->customer_id)), 'client_cancellation_requires_manager');
            $this->assertSame(BookingStatus::Approved, $booking->refresh()->bookingStatus());
        }
        $this->assertSame($before, $booking->refresh()->paymentsSummary());
    }

    public static function cutoffProvider(): iterable
    {
        yield 'one second before' => ['2026-10-24 04:59:59 UTC', true];
        yield 'exactly 17 days' => ['2026-10-24 05:00:00 UTC', true];
        yield 'one second after' => ['2026-10-24 05:00:01 UTC', false];
        yield 'one day before pickup' => ['2026-11-09 05:00:00 UTC', false];
    }

    public function test_missing_pickup_time_requires_support_and_never_assumes_midnight(): void
    {
        $booking = $this->booking(BookingStatus::Approved, ['pickup_time' => null]);
        $policy = app(CustomerCancellationPolicy::class)->describe($booking);
        $this->assertFalse($policy['can_cancel']);
        $this->assertTrue($policy['requires_manager']);
        $this->assertSame('pickup_time_missing', $policy['unavailable_reason']);
        $this->assertNull($policy['support_url']);
        $this->failure(fn () => $this->bookings->cancelByClient($booking, BookingActor::customer($booking->customer_id)), 'client_cancellation_requires_manager');
        config(['business.manager_telegram' => '@actual_test_support']);
        $this->assertSame('https://t.me/actual_test_support', app(CustomerCancellationPolicy::class)->describe($booking)['support_url']);
        config(['business.manager_telegram' => 'javascript:alert(1)']);
        $this->assertNull(app(CustomerCancellationPolicy::class)->support()['support_url']);
    }

    public function test_pending_has_no_17_day_limit_but_expiry_is_checked_at_request_time(): void
    {
        $booking = $this->booking(BookingStatus::Pending, ['starts_on' => '2026-11-05', 'pending_expires_at' => now()->addSecond()]);
        $this->assertTrue(app(CustomerCancellationPolicy::class)->describe($booking)['can_cancel']);
        $this->travel(1)->seconds();
        $this->failure(fn () => $this->bookings->cancelByClient($booking, BookingActor::customer($booking->customer_id)), 'booking_request_expired');
        $this->assertSame(BookingStatus::Pending, $booking->refresh()->bookingStatus());
    }

    public function test_closed_status_and_wrong_customer_cannot_cancel(): void
    {
        foreach ([BookingStatus::Active, BookingStatus::Completed, BookingStatus::Cancelled] as $status) {
            $booking = $this->booking($status);
            $this->failure(fn () => $this->bookings->cancelByClient($booking, BookingActor::customer($booking->customer_id)), 'client_cancellation_unavailable');
        }
        $pending = $this->booking(BookingStatus::Pending);
        $this->failure(fn () => $this->bookings->cancelByClient($pending, BookingActor::customer(Customer::factory()->create()->id)), 'booking_customer_mismatch');
    }

    public function test_guest_proof_is_required_and_paid_cancellation_replays_without_duplicate_history(): void
    {
        // A short window keeps this test about the cancellation flow, not the 17-day rule.
        config(['booking_rules.customer_cancellation_days' => 1]);
        $booking = $this->booking(BookingStatus::Approved);
        $this->submission($booking);
        $path = '/en/requests/'.$booking->public_id.'/cancel';
        $payload = ['confirmation' => 1, 'reason' => 'Plans changed'];
        $this->postJson($path, $payload)->assertNotFound();
        $this->withSession(['website_owner' => 'wrong-owner'])->postJson($path, $payload)->assertNotFound();
        $before = $booking->paymentsSummary();
        $this->withSession(['website_owner' => 'synthetic-owner'])->postJson($path, $payload)->assertOk()->assertJsonPath('data.status', 'cancelled_by_client');
        $this->postJson($path, $payload)->assertOk();
        $this->assertSame(1, $booking->statusHistory()->count());
        $this->assertSame('Plans changed', $booking->refresh()->cancellation_reason);
        $this->assertSame($before, $booking->paymentsSummary());
        $this->get($path)->assertMethodNotAllowed();
        Http::assertNothingSent();
    }

    public function test_account_owned_submission_does_not_fall_back_to_guest_after_missing_link(): void
    {
        $booking = $this->booking(BookingStatus::Pending);
        $account = CustomerAccount::query()->create(['customer_id' => $booking->customer_id]);
        $this->submission($booking, $account->id);
        $this->withSession(['website_owner' => 'synthetic-owner'])->postJson('/en/requests/'.$booking->public_id.'/cancel', ['confirmation' => 1])->assertNotFound();
        $this->get('/en/requests/'.$booking->public_id)->assertNotFound();
    }

    public function test_real_html_status_after_cancellation_shows_success_support_and_snapshot_daily_average(): void
    {
        // A short window keeps this test about the cancellation flow, not the 17-day rule.
        config(['booking_rules.customer_cancellation_days' => 1]);
        $booking = $this->booking(BookingStatus::Approved);
        $this->submission($booking);
        $booking->priceSnapshots()->create(['version' => 1, 'total_days' => 5, 'tier_key' => '1d', 'calculated_total' => 1650, 'rounded_total' => 1650,
            'final_total' => 1650, 'currency' => 'THB', 'pricing_source' => 'manual_override', 'manual_total' => 1650, 'breakdown' => [], 'calculated_at' => now()]);
        $snapshotBefore = $booking->priceSnapshots()->sole()->getRawOriginal();
        config(['business.manager_telegram' => '@synthetic_test_support']);
        $url = '/en/requests/'.$booking->public_id;
        $this->withSession(['website_owner' => 'synthetic-owner'])->post($url.'/cancel', ['confirmation' => 1])->assertStatus(303)->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Your booking is cancelled.')
            ->assertSee('Cancelled by you')->assertSee('https://t.me/synthetic_test_support', false)
            ->assertSee('330.00')->assertDontSee('data-cancel-booking', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($snapshotBefore, $booking->priceSnapshots()->sole()->getRawOriginal());
    }

    public function test_unknown_times_have_honest_localized_html_and_support_remains_available_after_start(): void
    {
        $booking = $this->booking(BookingStatus::Approved, ['pickup_time' => null, 'return_time' => null]);
        $this->submission($booking);
        foreach (['en' => 'Not set', 'ru' => 'Не указано', 'uk' => 'Не вказано'] as $locale => $unknown) {
            $this->withSession(['website_owner' => 'synthetic-owner'])->get('/'.$locale.'/requests/'.$booking->public_id)->assertOk()
                ->assertSee($unknown)->assertDontSee('12:00')->assertDontSee('href="https://t.me/', false);
        }
        $active = $this->booking(BookingStatus::Active);
        $this->submission($active);
        config(['business.manager_telegram' => '@synthetic_test_support']);
        $this->get('/en/requests/'.$active->public_id)->assertOk()->assertSee('https://t.me/synthetic_test_support', false)->assertDontSee('data-cancel-booking', false);
    }

    public function test_confirmation_csrf_and_rate_limit_protect_the_post_route(): void
    {
        $booking = $this->booking(BookingStatus::Pending);
        $this->submission($booking);
        $path = '/en/requests/'.$booking->public_id.'/cancel';
        $this->withSession(['website_owner' => 'synthetic-owner'])->postJson($path)->assertUnprocessable();
        for ($i = 0; $i < 7; $i++) {
            $this->postJson($path, ['confirmation' => 1])->assertOk();
        }
        $this->postJson($path, ['confirmation' => 1])->assertTooManyRequests();
        app()->bind(PreventRequestForgery::class, fn () => new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.2'])->postJson($path, ['confirmation' => 1])->assertStatus(419);
    }

    public function test_restore_preserves_history_payments_dates_and_snapshot_then_retries_safely(): void
    {
        $booking = $this->booking(BookingStatus::Active);
        app(BookingAvailabilityService::class)->syncBookingOccupancy($booking);
        $booking->priceSnapshots()->create(['version' => 1, 'total_days' => 3, 'tier_key' => '1d', 'calculated_total' => 900, 'rounded_total' => 900, 'final_total' => 900, 'currency' => 'THB', 'pricing_source' => 'automatic', 'breakdown' => [], 'calculated_at' => now()]);
        $completed = $this->bookings->complete($booking, BookingActor::admin($this->admin->id));
        $completionId = $completed->statusHistory()->sole()->id;
        $before = $completed->getRawOriginal();
        $price = $completed->priceSnapshots()->get()->toArray();
        $restored = $this->bookings->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Accidental click', $completionId);
        $this->assertSame(BookingStatus::Active, $restored->bookingStatus());
        $this->assertNull($restored->completed_at);
        $this->assertTrue($restored->occupancy->blocks_availability);
        foreach (['starts_on', 'ends_on', 'pickup_time', 'return_time', 'contact_name', 'contact_phone', 'prepayment_amount', 'deposit_amount', 'prepayment_received_at', 'deposit_received_at'] as $field) {
            $this->assertSame($before[$field], $restored->getRawOriginal($field));
        }
        $this->assertSame($price, $restored->priceSnapshots()->get()->toArray());
        $count = DB::table('audit_logs')->count();
        $this->bookings->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Retry', $completionId);
        $this->assertSame(2, $booking->statusHistory()->count());
        $this->assertSame($count, DB::table('audit_logs')->count());
        $this->assertDatabaseHas('booking_status_history', ['id' => $completionId, 'to_status' => 'completed']);
        $fact = $booking->statusHistory()->reorder('id', 'desc')->first();
        $this->assertSame('restored_completion', $fact->contextValues()['action']);
        $this->assertSame('Accidental click', $fact->reason);
        // A retry from the old dialog must not undo a later legitimate completion.
        $this->bookings->complete($restored, BookingActor::admin($this->admin->id));
        $this->failure(fn () => $this->bookings->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Stale dialog', $completionId), 'completion_history_missing');
    }

    #[DataProvider('restoreCollisionProvider')]
    public function test_restore_refuses_booking_and_maintenance_collision_without_partial_artifacts(bool $maintenance): void
    {
        $booking = $this->booking(BookingStatus::Active);
        $completed = $this->bookings->complete($booking, BookingActor::admin($this->admin->id));
        $completionId = $completed->statusHistory()->sole()->id;
        if ($maintenance) {
            app(MaintenanceService::class)->create($booking->vehicle_id, '2026-11-11', '2026-11-12', 'Synthetic maintenance', BookingActor::admin($this->admin->id));
        } else {
            // No occupancy row: conservative check must still see this active booking.
            $this->booking(BookingStatus::Active, ['vehicle_id' => $booking->vehicle_id]);
        }
        $before = DB::table('audit_logs')->count();
        $this->failure(fn () => $this->bookings->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Restore', $completionId), 'vehicle_unavailable');
        $this->assertSame(BookingStatus::Completed, $booking->refresh()->bookingStatus());
        $this->assertNotNull($booking->completed_at);
        $this->assertSame(1, $booking->statusHistory()->count());
        $this->assertSame($before, DB::table('audit_logs')->count());
        $this->assertNull($booking->occupancy);
    }

    public static function restoreCollisionProvider(): iterable
    {
        yield 'another active booking' => [false];
        yield 'maintenance' => [true];
    }

    public function test_restore_requires_manage_reason_token_and_real_completion_history(): void
    {
        $booking = $this->booking(BookingStatus::Completed, ['completed_at' => now()]);
        $this->failure(fn () => $this->bookings->restoreCompletion($booking, BookingActor::admin($this->admin->id), 'Legacy restore', 1), 'completion_history_missing');
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->failure(fn () => $this->bookings->restoreCompletion($booking, BookingActor::admin($reviewer->id), 'Not allowed', 1), 'admin_capability_forbidden');
        $this->actingAs($reviewer)->post(route('bookings.restore-completion', $booking), ['reason' => 'Forbidden', 'completion_history_id' => 1])->assertForbidden();
        $this->actingAs($this->admin)->post(route('bookings.restore-completion', $booking), ['reason' => 'No token'])->assertSessionHasErrors('completion_history_id');
        $this->post(route('bookings.restore-completion', $booking), ['completion_history_id' => 1])->assertSessionHasErrors('reason');
        $this->failure(fn () => $this->bookings->restoreCompletion($booking, BookingActor::admin($this->admin->id), '', 1), 'booking_reason_required');
    }

    public function test_full_admin_restore_http_endpoint_uses_real_controller_and_history_token(): void
    {
        $booking = $this->booking(BookingStatus::Active);
        $completed = $this->bookings->complete($booking, BookingActor::admin($this->admin->id));
        $token = $completed->statusHistory()->sole()->id;
        $this->actingAs($this->admin)->post(route('bookings.restore-completion', $booking), ['reason' => 'Mistaken completion', 'completion_history_id' => $token])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(BookingStatus::Active, $booking->refresh()->bookingStatus());
        $this->post(route('bookings.restore-completion', $booking), ['reason' => 'Retry', 'completion_history_id' => $token])->assertSessionHasNoErrors();
        $this->assertSame(2, $booking->statusHistory()->count());
    }

    private function booking(BookingStatus $status, array $overrides = []): Booking
    {
        return app(BookingStatusMutationGuard::class)->run(fn () => Booking::factory()->create([
            'customer_id' => Customer::factory()->create()->id, 'vehicle_id' => Vehicle::factory()->create()->id,
            'status' => $status, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-13', 'pickup_time' => '12:00:00', 'return_time' => '12:00:00',
            'request_policy_version' => 2, 'pending_expires_at' => $status === BookingStatus::Pending ? now()->addHour() : null,
            'prepayment_amount' => 1500, 'prepayment_currency' => 'THB', 'prepayment_received_at' => now(),
            'deposit_amount' => 200, 'deposit_currency' => 'USD', 'deposit_received_at' => now(),
            'contact_name' => 'Synthetic guest', 'contact_phone' => '+12025550123', ...$overrides,
        ]));
    }

    private function submission(Booking $booking, ?int $accountId = null): void
    {
        DB::table('website_booking_requests')->insert(['booking_id' => $booking->id, 'owner_hash' => hash('sha256', 'synthetic-owner'),
            'idempotency_key' => (string) Str::uuid(), 'payload_hash' => str_repeat('x', 64), 'contact_channel' => 'phone', 'customer_account_id' => $accountId]);
    }

    private function failure(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Expected '.$code);
        } catch (BookingException $exception) {
            $this->assertSame($code, $exception->errorCode);
        }
    }
}
