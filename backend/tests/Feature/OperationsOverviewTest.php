<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingStatusMutationGuard;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Booking;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Dashboard agenda / attention and the bookings list sorted by the next pickup or return. */
class OperationsOverviewTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'Asia/Bangkok'));
        $this->admin = User::factory()->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_bookings_list_opens_upcoming_events_in_pickup_and_return_order(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'upcoming']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('bookings/Index')
                ->where('filters.scope', 'upcoming')
                ->where('filters.sort', 'event')
                ->where('filters.direction', 'asc')
                ->where('bookings.total', 5)
                ->where('bookings.data.0.public_id', $fixture['late_pickup']->public_id)
                ->where('bookings.data.0.next_event.overdue', true)
                ->where('bookings.data.1.public_id', $fixture['overdue_return']->public_id)
                ->where('bookings.data.1.next_event.type', 'return')
                ->where('bookings.data.2.public_id', $fixture['pickup_today']->public_id)
                ->where('bookings.data.2.next_event.time', '14:00')
                ->where('bookings.data.2.next_event.delivery_required', true)
                ->where('bookings.data.3.public_id', $fixture['return_tomorrow']->public_id)
                ->where('bookings.data.4.public_id', $fixture['request']->public_id)
                ->where('eventDays.2026-12-15', ['pickups' => 1, 'returns' => 0])
                ->where('eventDays.2026-12-16', ['pickups' => 0, 'returns' => 1])
                ->where('scopeCounts.today', 1)
                ->where('scopeCounts.tomorrow', 1)
                ->where('scopeCounts.week', 3)
                ->where('scopeCounts.overdue', 2)
                ->where('scopeCounts.requests', 1)
                ->where('summary.returns_today', 0));
    }

    public function test_bookings_list_filters_by_event_type_and_delivery(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'upcoming', 'event' => 'return']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bookings.total', 2)
                ->where('bookings.data.0.public_id', $fixture['overdue_return']->public_id)
                ->where('bookings.data.1.public_id', $fixture['return_tomorrow']->public_id));

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'week', 'delivery' => 'yes']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bookings.total', 1)
                ->where('bookings.data.0.public_id', $fixture['pickup_today']->public_id));

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'overdue', 'event' => 'pickup']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bookings.total', 1)
                ->where('bookings.data.0.public_id', $fixture['late_pickup']->public_id));
    }

    public function test_archive_keeps_newest_first_and_old_scope_links_still_work(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'archive']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.sort', 'created_at')
                ->where('filters.direction', 'desc')
                ->where('bookings.total', 1)
                ->where('bookings.data.0.public_id', $fixture['completed']->public_id)
                ->where('bookings.data.0.next_event', null));

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'active']))
            ->assertInertia(fn (Assert $page) => $page->where('bookings.total', 5));
    }

    public function test_bookings_list_remembers_the_last_tab_and_filters(): void
    {
        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'archive', 'search' => 'Alex', 'per_page' => 50]))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get('/bookings')
            ->assertRedirect('/bookings?scope=archive&sort=created_at&direction=desc&per_page=50');
    }

    public function test_dashboard_shows_agenda_attention_and_free_fleet_by_type(): void
    {
        $fixture = $this->fixture();
        Vehicle::factory()->create(['is_active' => true, 'type' => VehicleType::Car]);

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('today', '2026-12-15')
                ->has('agenda', 3)
                ->where('agenda.0.public_id', $fixture['pickup_today']->public_id)
                ->where('agenda.1.public_id', $fixture['return_tomorrow']->public_id)
                ->where('agenda.2.public_id', $fixture['request']->public_id)
                ->where('attention.overdue_returns.count', 1)
                ->where('attention.overdue_returns.items.0.public_id', $fixture['overdue_return']->public_id)
                ->where('attention.overdue_pickups.count', 1)
                ->where('attention.requests.count', 1)
                ->where('attention.requests.items.0.waiting_minutes', 180)
                ->where('attention.no_documents.count', 1)
                ->where('attention.no_price.count', 4)
                ->where('summary.overdue', 2)
                ->where('fleetByType', fn ($rows) => collect($rows)->firstWhere('type', 'car')['free'] === 1));
    }

    public function test_quick_action_from_the_dashboard_returns_to_the_dashboard(): void
    {
        $fixture = $this->fixture();

        $this->actingAs($this->admin)
            ->post(route('bookings.activate', $fixture['pickup_today']).'?return_to=%2Fdashboard')
            ->assertRedirect('/dashboard');

        $this->assertSame(BookingStatus::Active, $fixture['pickup_today']->fresh()->bookingStatus());
    }

    /** @return array<string, Booking> */
    private function fixture(): array
    {
        return [
            'late_pickup' => $this->booking(BookingStatus::Approved, '2026-12-13', '2026-12-18'),
            'overdue_return' => $this->booking(BookingStatus::Active, '2026-12-10', '2026-12-14', returnTime: '12:00:00'),
            'pickup_today' => $this->booking(BookingStatus::Approved, '2026-12-15', '2026-12-20', pickupTime: '14:00:00', delivery: true),
            'return_tomorrow' => $this->booking(BookingStatus::Active, '2026-12-12', '2026-12-16', returnTime: '09:00:00'),
            'request' => $this->booking(BookingStatus::Pending, '2026-12-19', '2026-12-22', createdAt: now()->subHours(3)),
            'completed' => $this->booking(BookingStatus::Completed, '2026-12-01', '2026-12-05'),
        ];
    }

    private function booking(
        BookingStatus $status,
        string $startsOn,
        string $endsOn,
        ?string $pickupTime = null,
        ?string $returnTime = null,
        bool $delivery = false,
        ?CarbonInterface $createdAt = null,
    ): Booking {
        $booking = app(BookingStatusMutationGuard::class)->run(fn (): Booking => Booking::factory()->create([
            'status' => $status,
            'starts_on' => $startsOn,
            'ends_on' => $endsOn,
            'pickup_time' => $pickupTime,
            'return_time' => $returnTime,
            'delivery_required' => $delivery,
            'delivery_address' => $delivery ? 'Haad Rin, villa 7' : null,
        ]));

        if ($createdAt !== null) {
            $booking->forceFill(['created_at' => $createdAt])->saveQuietly();
        }

        return $booking;
    }
}
