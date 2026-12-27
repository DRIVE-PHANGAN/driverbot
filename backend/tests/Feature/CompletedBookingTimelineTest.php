<?php

namespace Tests\Feature;

use App\Domain\Availability\Presenters\AdminTimelinePresenter;
use App\Domain\Availability\Queries\AdminTimelineQuery;
use App\Domain\Availability\Services\BookingAvailabilityService;
use App\Domain\Availability\ValueObjects\CompletedBookingRange;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Models\Booking;
use App\Models\Category;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompletedBookingTimelineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 14:00', 'Asia/Bangkok'));
        $this->admin = User::factory()->create();
        $category = Category::factory()->create(['vehicle_type' => 'scooter']);
        $this->vehicle = Vehicle::factory()->create(['category_id' => $category->id, 'type' => 'scooter', 'is_active' => true, 'is_visible_for_booking' => true]);
    }

    public function test_legacy_history_without_occupancy_is_openable_clipped_and_never_blocks_free_selection(): void
    {
        $booking = $this->booking(BookingStatus::Completed, ['pickup_time' => null, 'return_time' => null, 'completed_at' => null]);
        $url = route('timeline.index', ['starts_on' => '2026-11-11', 'ends_on' => '2026-11-12', 'vehicle_id' => $this->vehicle->id]);
        $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('timeline.stats.occupied', 0)->where('timeline.stats.occupancies', 0)->where('timeline.stats.available', 1)
            ->where('timeline.rows.0.occupancies.0.id', 'completed:'.$booking->public_id)
            ->where('timeline.rows.0.occupancies.0.booking_public_id', $booking->public_id)
            ->where('timeline.rows.0.occupancies.0.status', 'completed')->where('timeline.rows.0.occupancies.0.is_history', true)
            ->where('timeline.rows.0.occupancies.0.blocks_availability', false)
            ->where('timeline.rows.0.occupancies.0.start_index', 0)->where('timeline.rows.0.occupancies.0.span_days', 2)
            ->where('timeline.rows.0.occupancies.0.continues_before', true)->where('timeline.rows.0.occupancies.0.continues_after', true)
            ->where('timeline.rows.0.occupancies.0.starts_at', null)->where('timeline.rows.0.occupancies.0.ends_at', null)
            ->where('timeline.rows.0.occupancies.0.completed_at', null)
            ->has('timeline.rows.0.blocked_ranges', 0)->has('timeline.rows.0.partial_day_indices', 0));
        $this->get(route('bookings.show', $booking))->assertOk();
        $this->assertFalse($booking->occupancy()->exists());
        $this->assertTrue(app(BookingAvailabilityService::class)->isAvailable($this->vehicle, '2026-11-10', '2026-11-15'));
        $this->get($url.'&available_only=1&status=completed')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('timeline.stats.available', 1)->has('timeline.rows.0.occupancies', 1));
    }

    #[DataProvider('completionPeriods')]
    public function test_verified_completion_uses_actual_span_for_early_and_midnight_returns(string $completedAt, string $startsOn, string $endsOn, int $spans, string $effectiveEnd, bool $historical = false): void
    {
        $booking = $this->booking(BookingStatus::Active, ['historical_entry' => $historical]);
        $this->travelTo(CarbonImmutable::parse($completedAt, 'Asia/Bangkok'));
        app(BookingService::class)->complete($booking, BookingActor::admin($this->admin->id));
        $timeline = $this->projection(['starts_on' => $startsOn, 'ends_on' => $endsOn, 'status' => 'completed']);
        $this->assertCount(1, $timeline['rows']);
        $entry = $timeline['rows'][0]['occupancies'][0];
        $this->assertSame($spans, $entry['span_days']);
        $this->assertSame($effectiveEnd, $entry['ends_on']);
        $this->assertSame('2026-11-15', $entry['scheduled_ends_on']);
        $this->assertTrue($entry['completion_time_verified']);
        $this->assertSame($completedAt, CarbonImmutable::parse($entry['ends_at'])->format('Y-m-d H:i:s'));
        $this->assertSame(0, $timeline['stats']['occupied']);
    }

    public static function completionPeriods(): iterable
    {
        yield 'early' => ['2026-11-11 09:00:00', '2026-11-10', '2026-11-20', 2, '2026-11-11'];
        yield 'midnight half-open' => ['2026-11-12 00:00:00', '2026-11-10', '2026-11-20', 2, '2026-11-11'];
        yield 'historical active early' => ['2026-11-11 09:00:00', '2026-11-10', '2026-11-20', 2, '2026-11-11', true];
        yield 'historical active midnight half-open' => ['2026-11-12 00:00:00', '2026-11-10', '2026-11-20', 2, '2026-11-11', true];
    }

    #[DataProvider('lateCompletions')]
    public function test_complete_pressed_after_the_planned_return_keeps_the_planned_end(string $completedAt, bool $historical = false): void
    {
        $booking = $this->booking(BookingStatus::Active, ['historical_entry' => $historical]);
        $planned = app(BookingAvailabilityService::class)->bookingInterval($booking, false);
        $this->travelTo(CarbonImmutable::parse($completedAt, 'Asia/Bangkok'));
        app(BookingService::class)->complete($booking, BookingActor::admin($this->admin->id));
        $this->assertSame([], $this->projection(['starts_on' => '2026-11-16', 'ends_on' => '2026-11-20', 'status' => 'completed'])['rows']);
        $entry = $this->projection(['starts_on' => '2026-11-10', 'ends_on' => '2026-11-20', 'status' => 'completed'])['rows'][0]['occupancies'][0];
        $this->assertSame('2026-11-15', $entry['ends_on']);
        $this->assertSame('2026-11-15', $entry['scheduled_ends_on']);
        $this->assertFalse($entry['completion_time_verified']);
        $this->assertTrue(CarbonImmutable::parse($entry['ends_at'])->equalTo($planned->endsAt));
        $this->assertSame($completedAt, CarbonImmutable::parse($entry['completed_at'])->format('Y-m-d H:i:s'));
    }

    public static function lateCompletions(): iterable
    {
        yield 'late' => ['2026-11-18 09:00:00'];
        yield 'late Bangkok midnight' => ['2026-11-18 00:30:00'];
        yield 'historical active late' => ['2026-11-18 09:00:00', true];
    }

    public function test_history_filter_omits_post_completion_days_and_preserves_vehicle_visibility_filters(): void
    {
        $booking = $this->booking(BookingStatus::Active);
        $this->travelTo(CarbonImmutable::parse('2026-11-11 09:00', 'Asia/Bangkok'));
        app(BookingService::class)->complete($booking, BookingActor::admin($this->admin->id));
        $this->assertSame([], $this->projection(['starts_on' => '2026-11-12', 'status' => 'completed'])['rows']);
        $this->assertSame([], $this->projection(['visibility' => 'hidden', 'status' => 'completed'])['rows']);
        $this->assertSame([], $this->projection(['vehicle_type' => 'car', 'status' => 'completed'])['rows']);
        $this->assertSame([], $this->projection(['status' => 'active'])['rows']);
        $this->assertCount(1, $this->projection(['visibility' => 'visible', 'status' => 'completed'])['rows']);
        $this->actingAs($this->admin)->get(route('timeline.index', ['starts_on' => '2026-11-10', 'ends_on' => '2026-11-15', 'status' => 'completed']))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('filters.status', 'completed')->where('options.statuses', fn ($statuses) => $statuses->contains('completed')));
    }

    public function test_unverified_and_historical_completion_timestamps_do_not_fabricate_actual_return(): void
    {
        foreach ([false, true] as $historical) {
            $booking = $this->booking(BookingStatus::Completed, ['historical_entry' => $historical, 'completed_at' => '2026-11-11 02:00:00']);
            $entry = collect($this->projection()['rows'][0]['occupancies'])->firstWhere('booking_public_id', $booking->public_id);
            $this->assertSame('2026-11-15', $entry['ends_on']);
            $this->assertSame('2026-11-15T12:00:00+07:00', $entry['ends_at']);
            $this->assertFalse($entry['completion_time_verified']);
            $this->assertSame($historical, $entry['return_time_recorded']);
            $booking->forceFill(['completed_at' => CarbonImmutable::parse('2026-11-18 09:00', 'Asia/Bangkok')])->save();
            $this->assertSame([], $this->projection(['starts_on' => '2026-11-18', 'ends_on' => '2026-11-18', 'status' => 'completed'])['rows']);
        }
    }

    public function test_malformed_legacy_same_day_hours_keep_a_positive_conservative_history_span(): void
    {
        $this->booking(BookingStatus::Completed, ['starts_on' => '2026-11-10', 'ends_on' => '2026-11-10', 'pickup_time' => '12:00', 'return_time' => '12:00']);
        $entry = $this->projection()['rows'][0]['occupancies'][0];
        $this->assertSame(1, $entry['span_days']);
        $this->assertSame('conservative', $entry['interval_precision']);
        $this->assertNull($entry['starts_at']);
        $this->assertNull($entry['ends_at']);
        $legacy = new Booking(['starts_on' => '2026-11-10', 'ends_on' => '2026-11-09']);
        $range = CompletedBookingRange::fromBooking($legacy);
        $this->assertTrue($range->startsOn->equalTo($range->endsOn));
        $this->assertNull($range->endsAt);
    }

    public function test_complete_refresh_restore_replaces_history_with_blocking_occupancy_once(): void
    {
        $booking = $this->booking(BookingStatus::Active);
        $service = app(BookingService::class);
        $completed = $service->complete($booking, BookingActor::admin($this->admin->id));
        $token = $completed->statusHistory()->reorder('id', 'desc')->firstOrFail()->id;
        $history = $this->projection();
        $this->assertSame('completed', $history['rows'][0]['occupancies'][0]['status']);
        $this->assertSame(0, $history['stats']['occupancies']);
        $service->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Mistaken completion', $token);
        $service->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Retry', $token);
        $restored = $this->projection();
        $this->assertCount(1, $restored['rows'][0]['occupancies']);
        $this->assertSame('active', $restored['rows'][0]['occupancies'][0]['status']);
        $this->assertSame(1, $restored['stats']['occupancies']);
        $this->assertNotEmpty($restored['rows'][0]['blocked_ranges']);
        $this->assertSame([], $this->projection(['status' => 'completed'])['rows']);
    }

    public function test_completed_archive_counts_and_search_are_visible_without_changing_active_dashboard_metrics_or_roles(): void
    {
        $completed = $this->booking(BookingStatus::Completed);
        $active = $this->booking(BookingStatus::Active, ['starts_on' => '2026-11-20', 'ends_on' => '2026-11-25']);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summary.completed', 1)->where('summary.active', 1)
            ->where('agenda', fn ($agenda) => collect($agenda)->pluck('public_id')->doesntContain($completed->public_id)));
        $this->assertSame(BookingStatus::Active, $active->fresh()->bookingStatus());
        foreach ([$this->admin, User::factory()->create(['role' => 'booking_reviewer'])] as $user) {
            $this->actingAs($user)->get(route('bookings.index', ['scope' => 'archive', 'status' => 'completed', 'search' => $completed->public_id]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page->where('summary.completed', 1)->where('summary.active', 1)
                ->where('bookings.total', 1)->where('bookings.data.0.public_id', $completed->public_id));
        }
        // Operators read the schedule but stay out of owner-only pages.
        $this->get(route('timeline.index'))->assertOk();
        $this->get(route('vehicles.index'))->assertForbidden();
    }

    public function test_completed_history_query_count_stays_constant_as_rows_grow(): void
    {
        $this->booking(BookingStatus::Completed);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->projection();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $one = $count();
        for ($i = 0; $i < 12; $i++) {
            $this->booking(BookingStatus::Completed);
        }
        $this->assertSame($one, $count());
        $this->assertLessThanOrEqual(10, $one);
    }

    private function booking(BookingStatus $status, array $attributes = []): Booking
    {
        $booking = app(BookingStatusMutationGuard::class)->run(fn () => Booking::factory()->create(array_replace([
            'vehicle_id' => $this->vehicle->id, 'status' => $status, 'starts_on' => '2026-11-10', 'ends_on' => '2026-11-15',
            'pickup_time' => '12:00', 'return_time' => '12:00', 'completed_at' => null,
        ], $attributes)));
        app(BookingAvailabilityService::class)->syncBookingOccupancy($booking);

        return $booking;
    }

    private function projection(array $filters = []): array
    {
        $filters = array_replace(['starts_on' => '2026-11-10', 'ends_on' => '2026-11-20', 'vehicle_id' => $this->vehicle->id], $filters);
        $result = app(AdminTimelineQuery::class)->get($filters);

        return app(AdminTimelinePresenter::class)->present($result['vehicles'], $result['occupancies'], $result['blockingOccupancies'],
            $filters['starts_on'], $filters['ends_on'], $result['completedBookings']);
    }
}
