<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\NotificationOutbox;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleOccupancy;
use C06DirectPhpProcess as Process;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

/** One reviewed isolated cluster; all fixtures and lock receipts remain retained. */
class PostgresBookingIntervalConcurrencyTest extends TestCase
{
    private User $admin;

    private array $observed = [];

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') === 'sqlite') {
            $this->markTestSkipped('Real PostgreSQL interval evidence requires the reviewed C06 cluster.');
        }
        if (! class_exists('C06PgGuard', false) || ! class_exists('C06DirectPhpProcess', false)) {
            throw new RuntimeException('Reviewed C06 guard/direct process adapter required before bootstrap.');
        }
        \C06PgGuard::assertDatabase();
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Committed isolated PostgreSQL fixtures required.');
        }
        $this->seed();
        // The lock-order schedules deliberately include three-day competitors.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        $this->admin = User::factory()->create();
        PricingCalendarSetup::activate($this->admin);
        $this->observed = [];
    }

    public function test_backfill_uses_actual_prior_schema_rows_and_non_utc_session(): void
    {
        // Retained second schema on the SAME verified synthetic cluster: run the
        // actual earlier migrations, insert legacy rows, then apply the real new migration.
        $schema = 'c06_backfill_'.bin2hex(random_bytes(6));
        $default = DB::getDefaultConnection();
        DB::statement('CREATE SCHEMA '.$schema);
        $config = config('database.connections.pgsql');
        $config['search_path'] = $schema.',public';
        config(['database.connections.c06_backfill' => $config]);
        $connection = DB::connection('c06_backfill');
        $connection->statement('CREATE TABLE '.$schema.'.migrations (id serial PRIMARY KEY, migration varchar(255) NOT NULL, batch integer NOT NULL)');
        $all = glob(database_path('migrations/*.php'));
        $current = database_path('migrations/2026_11_06_000001_booking_intervals_history_and_extensions.php');
        $prior = array_values(array_filter($all, fn (string $file): bool => basename($file) < basename($current)));
        try {
            DB::setDefaultConnection('c06_backfill');
            Schema::clearResolvedInstance('db.schema');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'c06_backfill', '--path' => $prior, '--realpath' => true, '--force' => true]));
            DB::statement("SET TIME ZONE 'Pacific/Honolulu'");
            $known = Booking::factory()->create(['starts_on' => '2028-01-10', 'ends_on' => '2028-01-13', 'pickup_time' => '15:00', 'return_time' => '14:00']);
            $unknown = Booking::factory()->create(['starts_on' => '2028-01-10', 'ends_on' => '2028-01-13', 'pickup_time' => '15:00', 'return_time' => null]);
            foreach ([$known, $unknown] as $booking) {
                DB::table('vehicle_occupancies')->insert(['vehicle_id' => $booking->vehicle_id, 'booking_id' => $booking->id, 'type' => 'booking',
                    'starts_on' => '2028-01-10', 'ends_on' => '2028-01-13', 'blocks_availability' => true]);
            }
            $maintenanceVehicle = Vehicle::factory()->create();
            DB::table('vehicle_occupancies')->insert(['vehicle_id' => $maintenanceVehicle->id, 'type' => 'maintenance',
                'starts_on' => '2028-01-10', 'ends_on' => '2028-01-10', 'blocks_availability' => true, 'label' => 'Synthetic maintenance']);
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'c06_backfill', '--path' => [$current], '--realpath' => true, '--force' => true]));
            $rows = DB::select("SELECT booking_id, interval_precision, to_char(starts_at AT TIME ZONE 'UTC','YYYY-MM-DD HH24:MI:SS') AS start_utc, to_char(ends_at AT TIME ZONE 'UTC','YYYY-MM-DD HH24:MI:SS') AS end_utc FROM vehicle_occupancies ORDER BY id");
            $this->assertSame('exact', $rows[0]->interval_precision);
            $this->assertSame('2028-01-10 08:00:00', $rows[0]->start_utc);
            $this->assertSame('2028-01-13 07:00:00', $rows[0]->end_utc);
            $this->assertSame('conservative', $rows[1]->interval_precision);
            $this->assertSame('2028-01-09 17:00:00', $rows[1]->start_utc);
            $this->assertSame('2028-01-13 17:00:00', $rows[1]->end_utc);
            $this->assertSame('maintenance', $rows[2]->interval_precision);
            $this->assertSame('2028-01-10 17:00:00', $rows[2]->end_utc);
            file_put_contents(\C06PgGuard::run().'/booking-backfill.json', json_encode(['retained_schema' => $schema, 'session_timezone' => 'Pacific/Honolulu', 'rows' => $rows], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } finally {
            DB::setDefaultConnection($default);
            Schema::clearResolvedInstance('db.schema');
        }
    }

    public function test_database_boundary_trigger_and_direct_booking_time_change_remain_canonical(): void
    {
        DB::statement("SET TIME ZONE 'Pacific/Honolulu'");
        try {
            $vehicle = Vehicle::factory()->create();
            $first = Booking::factory()->create(['vehicle_id' => $vehicle->id, 'starts_on' => '2028-02-01', 'ends_on' => '2028-02-05', 'pickup_time' => '12:00', 'return_time' => '12:00']);
            $second = Booking::factory()->create(['vehicle_id' => $vehicle->id, 'starts_on' => '2028-02-05', 'ends_on' => '2028-02-08', 'pickup_time' => '12:00', 'return_time' => '12:00']);
            foreach ([$first, $second] as $booking) {
                DB::table('vehicle_occupancies')->insert(['vehicle_id' => $vehicle->id, 'booking_id' => $booking->id, 'type' => 'booking',
                    'starts_on' => $booking->starts_on->toDateString(), 'ends_on' => $booking->ends_on->toDateString(), 'blocks_availability' => true,
                    'starts_at' => '2040-01-01 00:00:00+00', 'ends_at' => '2040-01-02 00:00:00+00', 'interval_precision' => 'conservative']);
            }
            $this->assertSame(2, VehicleOccupancy::where('vehicle_id', $vehicle->id)->count());
            $this->assertSame('2028-02-05T05:00:00+00:00', VehicleOccupancy::where('booking_id', $first->id)->sole()->ends_at->utc()->toIso8601String());
            try {
                DB::transaction(fn () => DB::table('bookings')->where('id', $first->id)->update(['return_time' => '12:01']));
                $this->fail('Direct SQL one-minute overlap was accepted.');
            } catch (QueryException $exception) {
                $this->assertSame('23P01', $exception->errorInfo[0]);
            }
            $this->assertSame('12:00', substr($first->fresh()->return_time, 0, 5));
            $this->assertSame('2028-02-05T05:00:00+00:00', VehicleOccupancy::where('booking_id', $first->id)->sole()->ends_at->utc()->toIso8601String());
            $unknown = Booking::factory()->create(['vehicle_id' => $vehicle->id, 'starts_on' => '2028-02-08', 'ends_on' => '2028-02-10', 'pickup_time' => null, 'return_time' => '12:00']);
            try {
                DB::transaction(fn () => DB::table('vehicle_occupancies')->insert(['vehicle_id' => $vehicle->id, 'booking_id' => $unknown->id, 'type' => 'booking',
                    'starts_on' => '2028-02-08', 'ends_on' => '2028-02-10', 'blocks_availability' => true]));
                $this->fail('Unknown hours narrowed the inclusive-date fallback.');
            } catch (QueryException $exception) {
                $this->assertSame('23P01', $exception->errorInfo[0]);
            }
        } finally {
            DB::statement("SET TIME ZONE 'UTC'");
        }
    }

    public function test_competing_extensions_have_one_winner_and_same_key_replay_adds_nothing(): void
    {
        $booking = $this->rental();
        $input = $this->extensionInput($booking);
        $secondInput = [...$input, 'idempotency_key' => (string) Str::uuid()];
        $this->race('extensions', $booking, $input, $secondInput, 'extension_writer');
        $audit = AuditLog::count();
        $outbox = NotificationOutbox::count();
        $replay = app(BookingExtensionService::class)->extend($booking, $this->admin, [...$input, 'idempotency_key' => strtoupper($input['idempotency_key'])]);
        $this->assertTrue($replay['replayed']);
        $this->assertSame(1, $booking->extensions()->count());
        $this->assertSame(3, $booking->priceSnapshots()->count());
        $this->assertSame($audit, AuditLog::count());
        $this->assertSame($outbox, NotificationOutbox::count());
    }

    public function test_generic_override_and_extension_obey_same_vehicle_then_booking_lock_order(): void
    {
        $booking = $this->rental();
        $input = $this->extensionInput($booking);
        $this->race('override-extension', $booking, ['manual_total' => 1700, 'reason' => 'Separate full-admin repricing'], $input, 'price_override_writer');
        $this->assertSame(0, $booking->extensions()->count());
        $this->assertSame(1700, $booking->fresh()->latestPriceSnapshot->final_total);
    }

    public function test_approval_and_competitor_closure_serialize_before_an_overlapping_extension(): void
    {
        $booking = $this->rental();
        $pending = app(BookingService::class)->create(new CreateBookingData(customerId: Customer::factory()->create()->id,
            vehicleId: $booking->vehicle_id, startsOn: '2028-03-07', endsOn: '2028-03-10', pickupTime: '12:00', returnTime: '12:00',
            source: BookingSource::AdminManual, initialStatus: BookingStatus::Pending), BookingActor::admin($this->admin->id));
        $competitor = app(BookingService::class)->create(new CreateBookingData(customerId: Customer::factory()->create()->id,
            vehicleId: $booking->vehicle_id, startsOn: '2028-03-07', endsOn: '2028-03-10', pickupTime: '13:00', returnTime: '13:00',
            source: BookingSource::AdminManual, initialStatus: BookingStatus::Pending), BookingActor::admin($this->admin->id));
        $gate = random_int(100000, 2000000000);
        $pdo = $this->gate($gate);
        $first = $second = null;
        try {
            $first = $this->worker('approve_writer', ['gate_key' => $gate, 'pause_before_ledger' => true,
                'booking_id' => $pending->id, 'admin_id' => $this->admin->id, 'input' => []]);
            $firstWait = $this->waitForLock($first['application_name'], 'Lock', 'advisory', $first['process']);
            $second = $this->worker('extension_writer', ['gate_key' => $gate, 'pause_before_ledger' => false,
                'booking_id' => $booking->id, 'admin_id' => $this->admin->id, 'input' => $this->extensionInput($booking)]);
            $secondWait = $this->waitForLock($second['application_name'], 'Lock', '', $second['process']);
            $this->assertContains((int) $firstWait['pid'], $this->blockers($secondWait));
            $this->release($pdo, $gate);
            $a = $this->workerResult($first['process'], $first['pid']);
            $b = $this->workerResult($second['process'], $second['pid']);
            $this->assertSame('applied', $a['outcome']);
            $this->assertSame('vehicle_unavailable', $b['code']);
            $this->assertSame(409, $b['status']);
            $this->assertSame(BookingStatus::Approved, $pending->fresh()->bookingStatus());
            $this->assertSame(BookingStatus::CancelledUnavailable, $competitor->fresh()->bookingStatus());
            $this->assertSame(0, $booking->extensions()->count());
            $this->assertSame('2028-03-06', $booking->fresh()->ends_on->toDateString());
            $this->evidence('approval-extension', ['first' => $a, 'second' => $b]);
        } finally {
            $this->release($pdo, $gate);
            foreach ([$first, $second] as $worker) {
                if ($worker !== null && $worker['process']->isRunning()) {
                    $worker['process']->stop();
                }
            }
        }
    }

    public function test_restore_and_overlapping_approval_serialize_in_both_orders_without_partial_financial_changes(): void
    {
        foreach ([true, false] as $restoreFirst) {
            $service = app(BookingService::class);
            $booking = $service->activate($this->rental(), BookingActor::admin($this->admin->id));
            $booking->forceFill(['prepayment_amount' => 500, 'prepayment_currency' => 'THB', 'prepayment_received_at' => now(),
                'deposit_amount' => 100, 'deposit_currency' => 'USD', 'deposit_received_at' => now()])->save();
            $completed = $service->complete($booking, BookingActor::admin($this->admin->id));
            $token = $completed->statusHistory()->reorder('id', 'desc')->firstOrFail()->id;
            $pending = $service->create(new CreateBookingData(customerId: Customer::factory()->create()->id,
                vehicleId: $completed->vehicle_id, startsOn: '2028-03-02', endsOn: '2028-03-05', pickupTime: '12:00', returnTime: '12:00',
                source: BookingSource::AdminManual, initialStatus: BookingStatus::Pending), BookingActor::admin($this->admin->id));
            $before = $completed->getRawOriginal();
            $prices = $completed->priceSnapshots()->get()->toArray();
            $historyCount = $completed->statusHistory()->count();
            $restore = ['operation' => 'restore_writer', 'booking_id' => $completed->id,
                'input' => ['reason' => 'Mistaken completion race fixture', 'completion_history_id' => $token]];
            $approve = ['operation' => 'approve_writer', 'booking_id' => $pending->id, 'input' => []];
            [$firstInput, $secondInput] = $restoreFirst ? [$restore, $approve] : [$approve, $restore];
            $gate = random_int(100000, 2000000000);
            $pdo = $this->gate($gate);
            $first = $second = null;
            try {
                $first = $this->worker($firstInput['operation'], ['gate_key' => $gate, 'pause_before_ledger' => true,
                    'booking_id' => $firstInput['booking_id'], 'admin_id' => $this->admin->id, 'input' => $firstInput['input']]);
                $firstWait = $this->waitForLock($first['application_name'], 'Lock', 'advisory', $first['process']);
                $second = $this->worker($secondInput['operation'], ['gate_key' => $gate, 'pause_before_ledger' => false,
                    'booking_id' => $secondInput['booking_id'], 'admin_id' => $this->admin->id, 'input' => $secondInput['input']]);
                $secondWait = $this->waitForLock($second['application_name'], 'Lock', '', $second['process']);
                $this->assertContains((int) $firstWait['pid'], $this->blockers($secondWait), 'Competing real services must wait on the same vehicle lock.');
                $this->release($pdo, $gate);
                $a = $this->workerResult($first['process'], $first['pid']);
                $b = $this->workerResult($second['process'], $second['pid']);
                $this->assertSame('applied', $a['outcome']);
                $this->assertSame('conflict', $b['outcome']);
                $this->assertSame($restoreFirst ? 'invalid_booking_transition' : 'vehicle_unavailable', $b['code']);
                $this->assertSame($restoreFirst ? BookingStatus::Active : BookingStatus::Completed, $completed->refresh()->bookingStatus());
                $this->assertSame($restoreFirst ? BookingStatus::CancelledUnavailable : BookingStatus::Approved, $pending->fresh()->bookingStatus());
                $this->assertSame($historyCount + ($restoreFirst ? 1 : 0), $completed->statusHistory()->count());
                $this->assertSame(1, VehicleOccupancy::where('vehicle_id', $completed->vehicle_id)->where('blocks_availability', true)->count());
                foreach (['starts_on', 'ends_on', 'pickup_time', 'return_time', 'prepayment_amount', 'prepayment_currency',
                    'prepayment_received_at', 'deposit_amount', 'deposit_currency', 'deposit_received_at'] as $field) {
                    $this->assertSame($before[$field], $completed->getRawOriginal($field), $field);
                }
                $this->assertSame($prices, $completed->priceSnapshots()->get()->toArray());
                if ($restoreFirst) {
                    $factCount = $completed->statusHistory()->count();
                    $service->restoreCompletion($completed, BookingActor::admin($this->admin->id), 'Retry after race', $token);
                    $this->assertSame($factCount, $completed->statusHistory()->count());
                    $this->assertSame(1, $completed->occupancy()->count());
                } else {
                    $this->assertSame($before['completed_at'], $completed->getRawOriginal('completed_at'));
                    $this->assertFalse($completed->occupancy()->exists());
                }
                $this->evidence($restoreFirst ? 'restore-before-approval' : 'approval-before-restore', ['first' => $a, 'second' => $b]);
            } finally {
                $this->release($pdo, $gate);
                foreach ([$first, $second] as $worker) {
                    if ($worker !== null && $worker['process']->isRunning()) {
                        $worker['process']->stop();
                    }
                }
            }
        }
    }

    private function race(string $case, Booking $booking, array $firstInput, array $secondInput, string $firstOperation): void
    {
        $gate = random_int(100000, 2000000000);
        $pdo = $this->gate($gate);
        $first = $second = null;
        try {
            $first = $this->worker($firstOperation, ['gate_key' => $gate, 'pause_before_ledger' => true, 'booking_id' => $booking->id, 'admin_id' => $this->admin->id, 'input' => $firstInput]);
            $firstWait = $this->waitForLock($first['application_name'], 'Lock', 'advisory', $first['process']);
            $second = $this->worker('extension_writer', ['gate_key' => $gate, 'pause_before_ledger' => false, 'booking_id' => $booking->id, 'admin_id' => $this->admin->id, 'input' => $secondInput]);
            $secondWait = $this->waitForLock($second['application_name'], 'Lock', '', $second['process']);
            $this->assertContains((int) $firstWait['pid'], $this->blockers($secondWait), 'Second actual mutation must wait on the first real writer.');
            $this->release($pdo, $gate);
            $a = $this->workerResult($first['process'], $first['pid']);
            $b = $this->workerResult($second['process'], $second['pid']);
            $this->assertSame('applied', $a['outcome']);
            $this->assertSame('conflict', $b['outcome']);
            $this->assertSame('booking_extension_stale', $b['code']);
            $this->assertSame(409, $b['status']);
            $this->evidence($case, ['first' => $a, 'second' => $b]);
        } finally {
            $this->release($pdo, $gate);
            foreach ([$first, $second] as $worker) {
                if ($worker !== null && $worker['process']->isRunning()) {
                    $worker['process']->stop();
                }
            }
        }
    }

    private function rental(): Booking
    {
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier, 'min_days' => $tier->minimumDays(),
                    'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(), 'package_total' => 300 * $tier->anchorDays(),
                    'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }

        return app(BookingService::class)->create(new CreateBookingData(customerId: Customer::factory()->create()->id,
            vehicleId: $vehicle->id, startsOn: '2028-03-01', endsOn: '2028-03-06', pickupTime: '12:00', returnTime: '12:00',
            source: BookingSource::AdminManual, initialStatus: BookingStatus::Approved, manualTotal: 1500, manualPriceReason: 'Original agreement'), BookingActor::admin($this->admin->id));
    }

    private function extensionInput(Booking $booking): array
    {
        $context = app(BookingExtensionService::class)->context($booking);

        return ['idempotency_key' => (string) Str::uuid(), 'expected_state' => $context['expected_state'],
            'expected_price_snapshot_id' => $context['base_snapshot']['id'], 'expected_price_snapshot_version' => $context['base_snapshot']['version'],
            'ends_on' => '2028-03-08', 'return_time' => '12:00', 'surcharge' => 500, 'reason' => 'Agreed extra rental'];
    }

    private function worker(string $operation, array $input): array
    {
        $name = 'c06-'.str_replace('_', '-', $operation).'-'.bin2hex(random_bytes(6));
        $process = new Process([PHP_BINARY, \C06PgGuard::SOURCE.'/tests/Support/booking_interval_worker.php'], \C06PgGuard::SOURCE, [], json_encode(['operation' => $operation, 'application_name' => $name, ...$input], JSON_THROW_ON_ERROR), 20.0);
        $process->start();

        return ['process' => $process, 'application_name' => $name, 'pid' => $process->getPid()];
    }

    private function gate(int $key): PDO
    {
        \C06PgGuard::assertDatabase();
        $pdo = new PDO('pgsql:host=127.0.0.1;port='.getenv('C06_PG_PORT').';dbname='.getenv('C06_PG_DATABASE').';sslmode=disable;connect_timeout=3', (string) getenv('C06_PG_ROLE'), (string) getenv('C06_PG_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare('SELECT pg_advisory_lock(?)')->execute([$key]);

        return $pdo;
    }

    private function release(PDO $pdo, int $key): void
    {
        $pdo->prepare('SELECT pg_advisory_unlock(?)')->execute([$key]);
    }

    private function waitForLock(string $name, string $type, string $event, Process $process): array
    {
        $deadline = microtime(true) + 8;
        do {
            $rows = DB::select('SELECT pid, application_name, datname, state, wait_event_type, wait_event, pg_blocking_pids(pid)::text AS blocking_pids FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = ?', [$name, $type]);
            if (count($rows) === 1 && ($event === '' || $rows[0]->wait_event === $event)) {
                $row = (array) $rows[0];
                $this->observed[] = $row;
                $this->assertSame((string) getenv('C06_PG_DATABASE'), $row['datname']);

                return $row;
            }
            if (! $process->isRunning()) {
                $this->fail('Worker exited before its actual lock wait: '.$process->getErrorOutput().' '.$process->getOutput());
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        $this->fail('Expected concrete PostgreSQL lock wait was not observed for '.$name);
    }

    private function blockers(array $row): array
    {
        return array_map('intval', array_filter(explode(',', trim($row['blocking_pids'], '{}'))));
    }

    private function workerResult(Process $process, int $expectedPid): array
    {
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $this->assertSame('', $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($expectedPid, $result['pid']);

        return $result;
    }

    private function evidence(string $case, array $values): void
    {
        $file = \C06PgGuard::run().'/booking-interval-'.$case.'.json';
        $this->assertFileDoesNotExist($file, 'Prior race evidence must be retained.');
        file_put_contents($file, json_encode(['observed_lock_rows' => $this->observed, ...$values], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX);
    }
}
