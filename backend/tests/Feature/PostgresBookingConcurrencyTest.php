<?php

namespace Tests\Feature;

use App\Domain\Pricing\Enums\PricingSeasonKey;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Customer;
use App\Models\NotificationOutbox;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use App\Models\VehiclePriceTier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PostgresBookingConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL concurrency test requires the pgsql driver.');
        }
    }

    public function test_parallel_pending_requests_are_allowed_but_parallel_approval_has_one_winner(): void
    {
        $this->seed();
        // This concurrency schedule deliberately uses three-day customer rentals.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
        $category = Category::factory()->create();
        $vehicle = Vehicle::factory()->create([
            'category_id' => $category->id,
            'is_active' => true,
            'is_visible_for_booking' => true,
        ]);
        $customers = Customer::factory()->count(2)->create();
        $this->addPrice($vehicle);

        try {
            $barrier = (string) (microtime(true) + 1.0);
            $first = $this->worker((int) $customers[0]->id, $vehicle->id, $barrier);
            $second = $this->worker((int) $customers[1]->id, $vehicle->id, $barrier);
            $first->start();
            $second->start();
            $first->wait();
            $second->wait();

            $results = [
                json_decode(trim($first->getOutput()), true, flags: JSON_THROW_ON_ERROR),
                json_decode(trim($second->getOutput()), true, flags: JSON_THROW_ON_ERROR),
            ];
            usort($results, fn (array $left, array $right): int => $left['status'] <=> $right['status']);

            $this->assertSame(201, $results[0]['status'], $first->getErrorOutput().$second->getErrorOutput());
            $this->assertSame(201, $results[1]['status'], $first->getErrorOutput().$second->getErrorOutput());
            $bookings = Booking::query()->where('vehicle_id', $vehicle->id)->orderBy('id')->get();
            $this->assertCount(2, $bookings);
            $admin = User::factory()->create();
            try {
                $barrier = (string) (microtime(true) + 1.0);
                $approvals = [$this->worker($bookings[0]->id, $admin->id, $barrier, 'approve'), $this->worker($bookings[1]->id, $admin->id, $barrier, 'approve')];
                foreach ($approvals as $process) {
                    $process->start();
                }
                foreach ($approvals as $process) {
                    $process->wait();
                }
                $statuses = array_map(fn (Process $process): int => json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR)['status'], $approvals);
                sort($statuses);
                $this->assertSame([200, 409], $statuses);
                $this->assertSame(1, Booking::where('vehicle_id', $vehicle->id)->where('status', 'approved')->count());
                $this->assertSame(1, Booking::where('vehicle_id', $vehicle->id)->where('status', 'cancelled_unavailable')->count());
                $this->assertSame(1, VehicleOccupancy::where('vehicle_id', $vehicle->id)->where('blocks_availability', true)->count());
            } finally {
                // Booking history has nullable admin foreign keys.
                $admin->delete();
            }
        } finally {
            $this->cleanup($vehicle, $category, $customers->pluck('id')->all());
        }
    }

    private function worker(int $customerId, int $vehicleId, string $barrier, string $action = 'create'): Process
    {
        $connection = config('database.connections.pgsql');
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'pgsql',
            'DB_URL' => '',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'DB_SEARCH_PATH' => (string) $connection['search_path'],
            'DB_SSLMODE' => (string) $connection['sslmode'],
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ];

        return new Process([
            PHP_BINARY,
            base_path('tests/Support/create_booking_worker.php'),
            (string) $customerId,
            (string) $vehicleId,
            '2026-08-10',
            '2026-08-13',
            $barrier,
            $action,
        ], base_path(), $environment, timeout: 20);
    }

    private function addPrice(Vehicle $vehicle): void
    {
        $season = PricingSeason::query()->where('key', PricingSeasonKey::Low->value)->firstOrFail();
        $tier = PricingTier::OneDay;
        $packageTotal = 300;

        VehiclePriceTier::query()->create([
            'vehicle_id' => $vehicle->id,
            'pricing_season_id' => $season->id,
            'tier_key' => $tier,
            'min_days' => $tier->minimumDays(),
            'max_days' => $tier->maximumDays(),
            'anchor_days' => $tier->anchorDays(),
            'package_total' => $packageTotal,
            'daily_rate' => (string) BigDecimal::of($packageTotal)->dividedBy($tier->anchorDays(), 6, RoundingMode::HalfUp),
            'currency' => 'THB',
            'is_active' => true,
        ]);
    }

    /** @param list<int> $customerIds */
    private function cleanup(Vehicle $vehicle, Category $category, array $customerIds): void
    {
        $bookings = Booking::query()->where('vehicle_id', $vehicle->id)->get();

        foreach ($bookings as $booking) {
            NotificationOutbox::query()->where('deduplication_key', 'like', "booking:{$booking->public_id}:%")->delete();
            AuditLog::query()->where('subject_type', Booking::class)->where('subject_id', $booking->public_id)->delete();
        }

        // Calendar mappings deliberately restrict deletion of real bookings.
        // Remove only this test's committed child rows before its fixture bookings.
        $bookingIds = $bookings->modelKeys();
        DB::table('google_calendar_reconciliations')->whereIn('booking_id', $bookingIds)->delete();
        DB::table('google_calendar_outbox')->whereIn('booking_id', $bookingIds)->delete();
        DB::table('google_calendar_events')->whereIn('booking_id', $bookingIds)->delete();

        Booking::query()->where('vehicle_id', $vehicle->id)->delete();
        VehiclePriceTier::query()->where('vehicle_id', $vehicle->id)->delete();
        $vehicle->delete();
        Customer::query()->whereKey($customerIds)->delete();
        $category->delete();
    }
}
