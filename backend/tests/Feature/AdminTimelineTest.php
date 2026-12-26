<?php

namespace Tests\Feature;

use App\Domain\Availability\Presenters\AdminTimelinePresenter;
use App\Domain\Availability\Queries\AdminTimelineQuery;
use App\Domain\Availability\Services\MaintenanceService;
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Vehicles\Enums\VehicleType;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehiclePriceTier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class AdminTimelineTest extends TestCase
{
    use RefreshDatabase;

    private BookingService $bookings;

    private MaintenanceService $maintenance;

    private User $admin;

    private Customer $customer;

    private Category $scooterCategory;

    private Category $carCategory;

    private Vehicle $longNameVehicle;

    private Vehicle $car;

    private Vehicle $maintenanceVehicle;

    private Vehicle $freeVehicle;

    private Vehicle $inactiveVehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00:00', 'Asia/Bangkok'));

        $this->seed();
        PricingCalendarSetup::activate();
        $this->bookings = app(BookingService::class);
        $this->maintenance = app(MaintenanceService::class);
        $this->admin = User::factory()->create();
        $this->customer = Customer::factory()->create(['name' => 'Timeline Customer']);
        $this->scooterCategory = Category::factory()->create([
            'name' => 'Automatic scooters',
            'vehicle_type' => VehicleType::Scooter,
            'sort_order' => 10,
        ]);
        $this->carCategory = Category::factory()->create([
            'name' => 'Compact cars',
            'vehicle_type' => VehicleType::Car,
            'sort_order' => 20,
        ]);

        $this->longNameVehicle = $this->vehicle(
            'Honda Click 160 Special Touring Edition With Extra Long Inventory Name',
            VehicleType::Scooter,
            $this->scooterCategory,
            10,
            visible: true,
        );
        $this->car = $this->vehicle('Toyota Yaris', VehicleType::Car, $this->carCategory, 20);
        $this->maintenanceVehicle = $this->vehicle('Yamaha NMAX', VehicleType::Scooter, $this->scooterCategory, 30);
        $this->freeVehicle = $this->vehicle('Honda Scoopy', VehicleType::Scooter, $this->scooterCategory, 40, visible: true);
        $this->inactiveVehicle = $this->vehicle(
            'Archived PCX',
            VehicleType::Scooter,
            $this->scooterCategory,
            50,
            active: false,
        );
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_timeline_requires_authentication_and_defaults_to_ninety_days_from_a_week_before_today(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-21 14:00:00', 'Asia/Bangkok'));

        $this->get(route('timeline.index'))->assertRedirect(route('login'));

        $this->actingAs($this->admin)
            ->get(route('timeline.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('timeline/Index')
                ->where('filters.starts_on', '2026-07-14')
                ->where('filters.ends_on', '2026-10-11')
                ->where('timeline.range.today', '2026-07-21')
                ->where('timeline.range.days', 90)
                ->where('timeline.dates.0.date', '2026-07-14')
                ->where('timeline.dates.7.date', '2026-07-21')
                ->where('timeline.dates.89.date', '2026-10-11')
                ->where('timeline.rows.0.id', $this->longNameVehicle->id)
                ->where('timeline.rows.0.name', $this->longNameVehicle->name)
                ->where('timeline.stats.vehicles', 4)
                ->has('options.categories', 2)
                ->has('options.vehicles', 5));
    }

    public function test_timeline_clips_booking_and_maintenance_blocks_at_period_boundaries(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-28 10:00:00', 'Asia/Bangkok'));
        $leftBooking = $this->createBooking(
            $this->longNameVehicle,
            '2026-07-29',
            '2026-08-03',
            BookingStatus::Pending,
        );
        $rightBooking = $this->createBooking(
            $this->car,
            '2026-08-30',
            '2026-09-03',
            BookingStatus::Approved,
        );
        $this->maintenance->create(
            $this->maintenanceVehicle->id,
            '2026-08-15',
            '2026-08-16',
            'Scheduled service',
            BookingActor::admin($this->admin->id),
        );
        $outside = $this->createBooking(
            $this->freeVehicle,
            '2026-09-10',
            '2026-09-11',
            BookingStatus::Pending,
        );

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [
                'starts_on' => '2026-08-01',
                'ends_on' => '2026-08-31',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.occupancies', 2)
                ->where('timeline.rows.0.occupancies.0.booking_public_id', $leftBooking->public_id)
                ->where('timeline.rows.0.occupancies.0.status', 'pending')
                ->where('timeline.rows.0.occupancies.0.start_index', 0)
                ->where('timeline.rows.0.occupancies.0.span_days', 3)
                ->where('timeline.rows.0.occupancies.0.continues_before', true)
                ->where('timeline.rows.1.occupancies.0.booking_public_id', $rightBooking->public_id)
                ->where('timeline.rows.1.occupancies.0.start_index', 29)
                ->where('timeline.rows.1.occupancies.0.span_days', 2)
                ->where('timeline.rows.1.occupancies.0.continues_after', true)
                ->where('timeline.rows.2.occupancies.0.status', 'maintenance')
                ->where('timeline.rows.2.occupancies.0.label', 'Scheduled service')
                ->where('timeline.rows.2.occupancies.0.start_index', 14)
                ->where('timeline.rows.2.occupancies.0.span_days', 2)
                ->has('timeline.rows.3.occupancies', 0));

        $this->actingAs($this->admin)
            ->get(route('bookings.index', ['scope' => 'all', 'per_page' => 50]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bookings.total', 3)
                ->where('bookings.data', function (Collection $rows) use ($leftBooking, $rightBooking, $outside): bool {
                    return $rows->pluck('public_id')->sort()->values()->all() === collect([
                        $leftBooking->public_id,
                        $rightBooking->public_id,
                        $outside->public_id,
                    ])->sort()->values()->all();
                }));
    }

    public function test_timeline_filters_vehicle_inventory_and_occupancy_on_the_server(): void
    {
        $approved = $this->createBooking(
            $this->car,
            '2026-08-10',
            '2026-08-12',
            BookingStatus::Approved,
        );
        $this->createBooking(
            $this->car,
            '2026-08-20',
            '2026-08-20',
            BookingStatus::Pending,
        );
        $this->maintenance->create(
            $this->maintenanceVehicle->id,
            '2026-08-15',
            '2026-08-16',
            'Oil change',
            BookingActor::admin($this->admin->id),
        );
        $period = ['starts_on' => '2026-08-01', 'ends_on' => '2026-08-31'];

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [
                ...$period,
                'vehicle_type' => VehicleType::Car->value,
                'category_id' => $this->carCategory->id,
                'visibility' => 'hidden',
                'status' => BookingStatus::Approved->value,
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.vehicles', 1)
                ->where('timeline.rows.0.id', $this->car->id)
                ->where('timeline.rows.0.occupancies.0.booking_public_id', $approved->public_id)
                ->has('timeline.rows.0.occupancies', 1)
                ->has('timeline.rows.0.blocked_ranges', 1)
                ->where('timeline.rows.0.blocked_ranges.0.start_index', 9));

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [...$period, 'status' => 'maintenance']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.vehicles', 1)
                ->where('timeline.rows.0.id', $this->maintenanceVehicle->id)
                ->where('timeline.rows.0.occupancies.0.status', 'maintenance'));

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [...$period, 'available_only' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.vehicles', 2)
                ->where('timeline.stats.available', 2)
                ->has('timeline.rows.0.occupancies', 0)
                ->has('timeline.rows.1.occupancies', 0));

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [...$period, 'visibility' => 'inactive']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.vehicles', 1)
                ->where('timeline.rows.0.id', $this->inactiveVehicle->id));

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [...$period, 'vehicle_id' => $this->freeVehicle->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.stats.vehicles', 1)
                ->where('timeline.rows.0.id', $this->freeVehicle->id));
    }

    public function test_timeline_validates_the_custom_period_limit(): void
    {
        $this->actingAs($this->admin)
            ->get(route('timeline.index', [
                'starts_on' => '2026-08-01',
                'ends_on' => '2027-02-02',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('timeline.range.days', 186));

        $this->actingAs($this->admin)
            ->get(route('timeline.index', [
                'starts_on' => '2026-08-01',
                'ends_on' => '2027-02-03',
            ]))
            ->assertRedirect()
            ->assertSessionHasErrors('ends_on');
    }

    public function test_booking_pages_preserve_a_valid_timeline_context_only(): void
    {
        $booking = $this->createBooking(
            $this->longNameVehicle,
            '2026-08-10',
            '2026-08-10',
            BookingStatus::Pending,
        );
        $returnTo = '/timeline?starts_on=2026-08-01&ends_on=2026-08-31&vehicle_type=scooter';

        $this->actingAs($this->admin)
            ->get(route('bookings.show', ['booking' => $booking, 'return_to' => $returnTo]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('return_to', $returnTo));

        $this->actingAs($this->admin)
            ->get(route('bookings.show', ['booking' => $booking, 'return_to' => 'https://example.com']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('return_to', null));

        $this->actingAs($this->admin)
            ->get(route('bookings.show', ['booking' => $booking, 'return_to' => 'javascript:/timeline']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('return_to', null));

        $this->actingAs($this->admin)
            ->get(route('bookings.create', [
                'vehicle_id' => $this->freeVehicle->id,
                'starts_on' => '2026-08-20',
                'ends_on' => '2026-08-20',
                'return_to' => $returnTo,
            ]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.vehicle_id', $this->freeVehicle->id)
                ->where('defaults.starts_on', '2026-08-20')
                ->where('defaults.ends_on', '2026-08-20')
                ->where('return_to', $returnTo));

        $this->actingAs($this->admin)
            ->post(route('bookings.approve', [
                'booking' => $booking,
                'return_to' => $returnTo,
            ]))
            ->assertRedirect(route('bookings.show', [
                'booking' => $booking,
                'return_to' => $returnTo,
            ]));
    }

    public function test_quick_booking_redirects_back_to_the_same_timeline_after_creation(): void
    {
        $returnTo = '/timeline?starts_on=2026-08-01&ends_on=2026-08-31&vehicle_id='.
            $this->freeVehicle->id;

        $this->actingAs($this->admin)
            ->post(route('bookings.store', [
                'return_to' => $returnTo,
                'return_to_timeline' => 1,
            ]), $this->manualBookingPayload($this->freeVehicle))
            ->assertRedirect($returnTo);

        $this->assertDatabaseHas('bookings', [
            'vehicle_id' => $this->freeVehicle->id,
            'starts_on' => '2026-08-20 00:00:00',
            'ends_on' => '2026-08-20 00:00:00',
            'status' => BookingStatus::Approved->value,
            'source' => BookingSource::AdminPhone->value,
        ]);
    }

    public function test_a_slot_that_becomes_occupied_is_rejected_when_the_prefilled_form_is_submitted(): void
    {
        $returnTo = '/timeline?starts_on=2026-08-01&ends_on=2026-08-31';
        $createUrl = route('bookings.create', [
            'vehicle_id' => $this->freeVehicle->id,
            'starts_on' => '2026-08-20',
            'ends_on' => '2026-08-20',
            'return_to' => $returnTo,
        ]);

        $this->actingAs($this->admin)
            ->get($createUrl)
            ->assertInertia(fn (Assert $page) => $page
                ->where('defaults.vehicle_id', $this->freeVehicle->id));

        $competing = $this->createBooking(
            $this->freeVehicle,
            '2026-08-20',
            '2026-08-20',
            BookingStatus::Approved,
        );
        $customerCount = Customer::query()->count();
        $this->assertDatabaseHas('vehicle_occupancies', [
            'vehicle_id' => $this->freeVehicle->id,
            'booking_id' => $competing->id,
            'starts_on' => '2026-08-20',
            'ends_on' => '2026-08-20',
            'blocks_availability' => true,
        ]);
        $this->actingAs($this->admin)
            ->getJson(route('bookings.quote', [
                'vehicle_id' => $this->freeVehicle->id,
                'starts_on' => '2026-08-20',
                'ends_on' => '2026-08-20',
            ]))
            ->assertOk()
            ->assertJsonPath('available', false);

        $this->actingAs($this->admin)
            ->from($createUrl)
            ->post(route('bookings.store', ['return_to' => $returnTo]), $this->manualBookingPayload($this->freeVehicle))
            ->assertRedirect($createUrl)
            ->assertSessionHasErrors('booking')
            ->assertSessionHasInput('starts_on', '2026-08-20');

        $this->actingAs($this->admin)
            ->from($returnTo)
            ->post(route('bookings.store', [
                'return_to' => $returnTo,
                'return_to_timeline' => 1,
            ]), $this->manualBookingPayload($this->freeVehicle))
            ->assertRedirect($returnTo)
            ->assertSessionHasErrors('booking')
            ->assertSessionHasInput('starts_on', '2026-08-20');

        $this->assertSame(1, Booking::query()->count());
        $this->assertSame($customerCount, Customer::query()->count());
    }

    public function test_exact_midnight_return_is_outside_next_day_window_but_noon_is_partial_and_maintenance_full(): void
    {
        $actor = BookingActor::admin($this->admin->id);
        foreach ([[$this->freeVehicle, '00:00'], [$this->car, '12:00']] as [$vehicle, $time]) {
            $this->bookings->create(new CreateBookingData(customerId: $this->customer->id, vehicleId: $vehicle->id,
                startsOn: '2026-08-10', endsOn: '2026-08-13', pickupTime: '12:00', returnTime: $time,
                source: BookingSource::AdminManual, initialStatus: BookingStatus::Approved), $actor);
        }
        $query = app(AdminTimelineQuery::class);
        $filters = ['starts_on' => '2026-08-13', 'ends_on' => '2026-08-13', 'vehicle_id' => $this->freeVehicle->id];
        $midnight = $query->get([...$filters, 'available_only' => true]);
        $this->assertSame([$this->freeVehicle->id], $midnight['vehicles']->modelKeys());
        $this->assertCount(0, $midnight['occupancies']);
        $this->assertCount(0, $midnight['blockingOccupancies']);
        $partial = $query->get([...$filters, 'vehicle_id' => $this->car->id]);
        $presenter = app(AdminTimelinePresenter::class);
        $projection = $presenter->present($partial['vehicles'], $partial['occupancies'], $partial['blockingOccupancies'], '2026-08-13', '2026-08-13');
        $this->assertSame([0], $projection['rows'][0]['partial_day_indices']);
        $this->assertSame([], $projection['rows'][0]['blocked_ranges']);
        $this->assertCount(1, $projection['rows'][0]['occupancies']);
        $this->maintenance->create($this->maintenanceVehicle->id, '2026-08-13', '2026-08-13', 'Whole-day service', $actor);
        $maintenance = $query->get([...$filters, 'vehicle_id' => $this->maintenanceVehicle->id]);
        $projection = $presenter->present($maintenance['vehicles'], $maintenance['occupancies'], $maintenance['blockingOccupancies'], '2026-08-13', '2026-08-13');
        $this->assertSame([], $projection['rows'][0]['partial_day_indices']);
        $this->assertSame([['start_index' => 0, 'span_days' => 1]], $projection['rows'][0]['blocked_ranges']);
        $this->assertCount(0, $query->get([...$filters, 'vehicle_id' => $this->maintenanceVehicle->id, 'available_only' => true])['vehicles']);
    }

    private function createBooking(
        Vehicle $vehicle,
        string $startsOn,
        string $endsOn,
        BookingStatus $status,
    ): Booking {
        return $this->bookings->create(
            new CreateBookingData(
                customerId: $this->customer->id,
                vehicleId: $vehicle->id,
                startsOn: $startsOn,
                endsOn: $endsOn,
                source: BookingSource::AdminManual,
                initialStatus: $status,
                rentalPolicyOverride: true,
                rentalPolicyOverrideReason: 'Synthetic timeline fixture with legacy short dates',
            ),
            BookingActor::admin($this->admin->id),
        );
    }

    private function vehicle(
        string $name,
        VehicleType $type,
        Category $category,
        int $sortOrder,
        bool $visible = false,
        bool $active = true,
    ): Vehicle {
        $vehicle = Vehicle::factory()->create([
            'name' => $name,
            'type' => $type,
            'category_id' => $category->id,
            'sort_order' => $sortOrder,
            'is_active' => $active,
            'is_visible_for_booking' => $visible,
        ]);
        $this->addPrice($vehicle);

        return $vehicle;
    }

    /** @return array<string, mixed> */
    private function manualBookingPayload(Vehicle $vehicle): array
    {
        return [
            'customer_mode' => 'new',
            'customer_id' => null,
            'customer_name' => 'Late Manual Customer',
            'phone' => '+66 80 000 0000',
            'telegram_username' => '',
            'vehicle_id' => $vehicle->id,
            'starts_on' => '2026-08-20',
            'ends_on' => '2026-08-20',
            'pickup_time' => '10:00',
            'return_time' => '11:00',
            'source' => BookingSource::AdminPhone->value,
            'initial_status' => BookingStatus::Approved->value,
            'client_comment' => '',
            'admin_note' => '',
            'deposit_note' => '',
            'rental_policy_override' => true,
            'rental_policy_override_reason' => 'Synthetic short-slot timeline scenario',
        ];
    }

    private function addPrice(Vehicle $vehicle): void
    {
        $season = PricingSeason::query()->where('key', PricingSeasonKey::Low->value)->firstOrFail();

        VehiclePriceTier::query()->create([
            'vehicle_id' => $vehicle->id,
            'pricing_season_id' => $season->id,
            'tier_key' => PricingTier::OneDay,
            'min_days' => PricingTier::OneDay->minimumDays(),
            'max_days' => PricingTier::OneDay->maximumDays(),
            'anchor_days' => PricingTier::OneDay->anchorDays(),
            'package_total' => 300,
            'daily_rate' => (string) BigDecimal::of(300)->dividedBy(1, 6, RoundingMode::HalfUp),
            'currency' => 'THB',
            'is_active' => true,
        ]);
    }
}
