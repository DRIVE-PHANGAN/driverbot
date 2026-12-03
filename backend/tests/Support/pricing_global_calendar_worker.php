<?php

declare(strict_types=1);
use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Pricing\Exceptions\PricingPresetConflictException;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Domain\Pricing\Services\PricingService;
use App\Domain\Pricing\ValueObjects\RentalPeriod;
use App\Models\AuditLog;
use App\Models\Vehicle;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Only the checked-in disposable-service boundary may bootstrap this worker.
$bootstrap = __DIR__.'/ci-postgres/bootstrap.php';
if (PHP_SAPI !== 'cli' || getenv('C06_PG_WORKER_BOOTSTRAP') !== $bootstrap
    || getenv('C06_PG_ROLE_KIND') !== 'worker' || function_exists('proc_open')) {
    throw new RuntimeException('An isolated bounded CI PostgreSQL worker is required.');
}
require $bootstrap;
$app = require __DIR__.'/ci-postgres/test-app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.default') !== 'pgsql') {
    throw new RuntimeException('Worker environment mismatch.');
}

$raw = stream_get_contents(STDIN, 65537);
if (strlen($raw) > 65536) {
    throw new RuntimeException('Bounded worker input required.');
}
$input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
$operation = $input['operation'] ?? null;
if (! in_array($operation, ['quote_reader', 'calendar_writer', 'activation_writer'], true)
    || ! preg_match('/^c06-(quote-reader|calendar-writer|activation-writer)-[a-f0-9]{12}$/D', $input['application_name'] ?? '')
    || ! is_int($input['gate_key'] ?? null) || $input['gate_key'] < 1) {
    throw new RuntimeException('Unknown bounded calendar worker operation.');
}
DB::select("SELECT set_config('application_name', ?, false)", [$input['application_name']]);
DB::select("SELECT set_config('lock_timeout', '15000ms', false)");
DB::select("SELECT set_config('statement_timeout', '20000ms', false)");

try {
    if ($operation === 'quote_reader') {
        $calculator = new class($input['gate_key']) extends PricingCalculator
        {
            public array $observedCalendar = [];

            public function __construct(private readonly int $gate) {}

            public function quote(array $prices, array $settings, ?RentalPeriod $period = null, int $days = 1, string $season = 'high'): array
            {
                $this->observedCalendar = $settings['prefs']['seasonCalendar'];
                // PricingService already holds vehicle and canonical month/
                // season shared locks when invoking the real calculator.
                DB::select('SELECT pg_advisory_lock(?)', [$this->gate]);
                DB::select('SELECT pg_advisory_unlock(?)', [$this->gate]);

                return parent::quote($prices, $settings, $period, $days, $season);
            }
        };
        $app->instance(PricingCalculator::class, $calculator);
        $vehicle = Vehicle::query()->findOrFail((int) ($input['vehicle_id'] ?? 0));
        $period = RentalPeriod::fromStrings((string) ($input['starts_on'] ?? ''), (string) ($input['ends_on'] ?? ''));
        $quote = $app->make(PricingService::class)->quote($vehicle, $period);
        $result = ['outcome' => 'quoted', 'quote' => $quote->toArray(), 'observed_calendar' => $calculator->observedCalendar];
    } else {
        if ($operation === 'activation_writer') {
            $gate = $input['gate_key'];
            AuditLog::creating(static function (AuditLog $row) use ($gate): void {
                if ($row->action === PricingCalendarAuthority::ACTION) {
                    // The real activation writer owns all canonical exclusive
                    // locks before its immutable marker can be created.
                    DB::select('SELECT pg_advisory_lock(?)', [$gate]);
                    DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
                }
            });
        }
        $result = ['outcome' => 'applied', 'data' => $app->make(PricingSeasonCalendarService::class)
            ->apply($input['calendar'] ?? [], true, (string) ($input['expected_state'] ?? ''), (int) ($input['admin_id'] ?? 0))];
    }
} catch (PricingPresetConflictException|PricingCalendarException $exception) {
    $result = ['outcome' => 'conflict', 'code' => $exception->errorCode, 'message' => $exception->getMessage()];
}
$output = json_encode(['pid' => getmypid(), 'application_name' => $input['application_name'], ...$result], JSON_THROW_ON_ERROR);
if (strlen($output) > 131072) {
    throw new RuntimeException('Worker output bound exceeded.');
}
echo $output;
