<?php

namespace Tests\Feature;

use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\AuditLog;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use C06DirectPhpProcess as Process;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

/** Requires the reviewed C06 fresh-cluster harness; retains every fixture. */
class PostgresPricingGlobalCalendarConcurrencyTest extends TestCase
{
    private User $admin;

    private array $observed = [];

    protected function setUp(): void
    {
        if (getenv('DB_CONNECTION') === 'sqlite') {
            $this->markTestSkipped('Actual PostgreSQL lock evidence requires the reviewed C06 PostgreSQL harness.');
        }
        if (! class_exists('C06PgGuard', false) || ! class_exists('C06DirectPhpProcess', false)) {
            throw new RuntimeException('Reviewed fresh-cluster guard and direct PHP adapter required before application bootstrap.');
        }
        \C06PgGuard::assertDatabase();
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || DB::transactionLevel() !== 0) {
            throw new RuntimeException('Committed isolated PostgreSQL fixtures required.');
        }
        $this->seed();
        $this->admin = User::factory()->create();
        $this->observed = [];
    }

    public function test_concurrent_explicit_activation_has_one_marker_and_one_stale_writer(): void
    {
        $this->assertSame(0, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count(), 'Activation race needs a fresh cluster without an activation marker.');
        $service = app(PricingSeasonCalendarService::class);
        $calendar = $service->current();
        $plan = $service->preview($calendar);
        $gate = random_int(100000, 2000000000);
        $pdo = $this->gate($gate);
        $first = $second = null;
        try {
            $first = $this->worker('activation_writer', ['gate_key' => $gate, 'calendar' => $calendar, 'expected_state' => $plan['expected_state'], 'admin_id' => $this->admin->id]);
            $firstWait = $this->waitForLock($first['application_name'], 'Lock', 'advisory', $first['process']);
            $second = $this->worker('activation_writer', ['gate_key' => $gate, 'calendar' => $calendar, 'expected_state' => $plan['expected_state'], 'admin_id' => $this->admin->id]);
            $secondWait = $this->waitForLock($second['application_name'], 'Lock', '', $second['process']);
            $this->assertContains((int) $firstWait['pid'], $this->blockers($secondWait), 'Second activation must really wait on the first activation writer.');
            $this->release($pdo, $gate);
            $a = $this->workerResult($first['process'], $first['pid']);
            $b = $this->workerResult($second['process'], $second['pid']);
            $this->assertSame('applied', $a['outcome']);
            $this->assertSame('conflict', $b['outcome']);
            $this->assertSame('season_calendar_stale', $b['code']);
            $this->assertSame(1, AuditLog::where('action', PricingCalendarAuthority::ACTION)->count());
            $this->assertTrue(app(PricingCalendarAuthority::class)->snapshot()['active']);
            $this->evidence('activation', ['first' => $a, 'second' => $b, 'marker' => AuditLog::where('action', PricingCalendarAuthority::ACTION)->sole()->toArray()]);
        } finally {
            $this->release($pdo, $gate);
            foreach ([$first, $second] as $worker) {
                if ($worker !== null && $worker['process']->isRunning()) {
                    $worker['process']->stop();
                }
            }
        }
    }

    public function test_calendar_writer_waits_for_a_vehicle_quote_and_results_are_coherent(): void
    {
        // The lock race intentionally quotes a three-day override in both processes.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate($this->admin);
        $calendarService = app(PricingSeasonCalendarService::class);
        $allHigh = array_fill(0, 12, 'high');
        $calendarService->apply($allHigh, true, $calendarService->preview($allHigh)['expected_state'], $this->admin->id);
        $settings = PricingCalculator::defaults();
        $settings['prefs']['seasonCalendar'] = array_fill(0, 12, 'low');
        $settings['dayOverrides'] = ['high:3' => 1000, 'low:3' => 2400];
        $preset = app(PricingPresetService::class)->create(['name' => 'C06 calendar race '.bin2hex(random_bytes(6)),
            'prices' => array_fill_keys(PricingCalculator::SEASONS, ['1d' => 400, '7d' => 2400, '14d' => 4400, '21d' => 6300, 'month' => 7500]), 'calculation_settings' => $settings], $this->admin->id);
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true])->fresh();
        app(PricingPresetService::class)->attach($vehicle, $preset, $preset->version, null, $vehicle->pricing_version, 'en');
        $vehicle->refresh();
        $oldVersion = $vehicle->pricing_version;
        $oldState = app(PricingCalendarAuthority::class)->snapshot();
        $next = $allHigh;
        $next[0] = 'low';
        $plan = $calendarService->preview($next);
        $gate = random_int(100000, 2000000000);
        $pdo = $this->gate($gate);
        $reader = $writer = null;
        try {
            $reader = $this->worker('quote_reader', ['gate_key' => $gate, 'vehicle_id' => $vehicle->id, 'starts_on' => '2027-01-01', 'ends_on' => '2027-01-04']);
            $readerWait = $this->waitForLock($reader['application_name'], 'Lock', 'advisory', $reader['process']);
            $writer = $this->worker('calendar_writer', ['gate_key' => $gate, 'calendar' => $next, 'expected_state' => $plan['expected_state'], 'admin_id' => $this->admin->id]);
            $writerWait = $this->waitForLock($writer['application_name'], 'Lock', '', $writer['process']);
            $this->assertContains((int) $readerWait['pid'], $this->blockers($writerWait), 'Calendar writer must really be blocked by the quote reader.');
            $this->release($pdo, $gate);
            $read = $this->workerResult($reader['process'], $reader['pid']);
            $write = $this->workerResult($writer['process'], $writer['pid']);
            $this->assertSame('quoted', $read['outcome']);
            $this->assertSame('applied', $write['outcome']);
            $this->assertSame($allHigh, $read['observed_calendar']);
            $this->assertSame(1000, $read['quote']['final_total']);
            $this->assertSame('high', $read['quote']['calculation']['season']);
            $this->assertSame($oldState['revision'], $read['quote']['calendar_revision']);
            $after = app(PricingService::class)->quote($vehicle, RentalPeriod::fromStrings('2027-01-01', '2027-01-04'))->toArray();
            $this->assertSame(2400, $after['final_total']);
            $this->assertSame('low', $after['calculation']['season']);
            $this->assertNotSame($oldState['revision'], $after['calendar_revision']);
            $this->assertSame($oldVersion + 1, $vehicle->fresh()->pricing_version);
            $this->assertSame($settings, $vehicle->fresh()->calculation_settings, 'Calendar mutation must retain historical raw settings.');
            $this->evidence('quote', ['reader' => $read, 'writer' => $write, 'after' => $after, 'old_vehicle_version' => $oldVersion, 'after_vehicle_version' => $vehicle->fresh()->pricing_version]);
        } finally {
            $this->release($pdo, $gate);
            foreach ([$reader, $writer] as $worker) {
                if ($worker !== null && $worker['process']->isRunning()) {
                    $worker['process']->stop();
                }
            }
        }
    }

    private function worker(string $operation, array $input): array
    {
        $name = 'c06-'.str_replace('_', '-', $operation).'-'.bin2hex(random_bytes(6));
        $process = new Process([PHP_BINARY, \C06PgGuard::SOURCE.'/tests/Support/pricing_global_calendar_worker.php'], \C06PgGuard::SOURCE, [], json_encode(['operation' => $operation, 'application_name' => $name, ...$input], JSON_THROW_ON_ERROR), 20.0);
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
        $file = \C06PgGuard::run().'/global-calendar-'.$case.'.json';
        $this->assertFileDoesNotExist($file, 'Prior race evidence must be retained.');
        file_put_contents($file, json_encode(['observed_lock_rows' => $this->observed, ...$values], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX);
    }
}
