<?php

declare(strict_types=1);
use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingExtensionService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Exceptions\PricingException;
use App\Domain\Pricing\Services\BookingPriceSnapshotService;
use App\Models\Booking;
use App\Models\BookingExtension;
use App\Models\BookingPriceSnapshot;
use App\Models\BookingStatusHistory;
use App\Models\User;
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
if (! in_array($input['operation'] ?? null, ['extension_writer', 'price_override_writer', 'approve_writer', 'restore_writer'], true)
    || ! preg_match('/^c06-(extension-writer|price-override-writer|approve-writer|restore-writer)-[a-f0-9]{12}$/D', $input['application_name'] ?? '')
    || ! is_int($input['gate_key'] ?? null) || $input['gate_key'] < 1
    || ! is_bool($input['pause_before_ledger'] ?? null)
    || ! is_int($input['booking_id'] ?? null) || $input['booking_id'] < 1
    || ! is_int($input['admin_id'] ?? null) || $input['admin_id'] < 1 || ! is_array($input['input'] ?? null)) {
    throw new RuntimeException('Unknown bounded booking worker operation.');
}
DB::select("SELECT set_config('application_name', ?, false)", [$input['application_name']]);
DB::select("SELECT set_config('lock_timeout', '15000ms', false)");
DB::select("SELECT set_config('statement_timeout', '20000ms', false)");
if ($input['pause_before_ledger']) {
    $gate = $input['gate_key'];
    $model = match ($input['operation']) {
        'extension_writer' => BookingExtension::class,
        'approve_writer', 'restore_writer' => BookingStatusHistory::class,
        default => BookingPriceSnapshot::class,
    };
    $model::creating(static function () use ($gate): void {
        // The real service already holds its vehicle and booking locks before
        // appending the uncommitted ledger entry.
        DB::select('SELECT pg_advisory_lock(?)', [$gate]);
        DB::select('SELECT pg_advisory_unlock(?)', [$gate]);
    });
}
try {
    if ($input['operation'] === 'restore_writer') {
        $restored = $app->make(BookingService::class)->restoreCompletion(
            Booking::findOrFail($input['booking_id']), BookingActor::admin($input['admin_id']),
            (string) $input['input']['reason'], (int) $input['input']['completion_history_id']);
        $output = ['outcome' => 'applied', 'status' => $restored->bookingStatus()->value];
    } elseif ($input['operation'] === 'approve_writer') {
        $approved = $app->make(BookingService::class)->approve(
            Booking::findOrFail($input['booking_id']), BookingActor::admin($input['admin_id']));
        $output = ['outcome' => 'applied', 'status' => $approved->bookingStatus()->value];
    } elseif ($input['operation'] === 'price_override_writer') {
        $snapshot = $app->make(BookingPriceSnapshotService::class)->override(
            Booking::findOrFail($input['booking_id']), (int) $input['input']['manual_total'],
            $input['input']['reason'], User::findOrFail($input['admin_id']));
        $output = ['outcome' => 'applied', 'snapshot_id' => $snapshot->id, 'final_total' => $snapshot->final_total];
    } else {
        $result = $app->make(BookingExtensionService::class)->extend(
            Booking::findOrFail($input['booking_id']), User::findOrFail($input['admin_id']), $input['input']);
        $output = ['outcome' => 'applied', 'replayed' => $result['replayed'], 'extension_id' => $result['extension']->id,
            'snapshot_id' => $result['extension']->result_price_snapshot_id, 'final_total' => $result['booking']->latestPriceSnapshot->final_total];
    }
} catch (BookingException|PricingException $exception) {
    $output = ['outcome' => 'conflict', 'code' => $exception->errorCode, 'status' => $exception->httpStatus];
}
echo json_encode(['pid' => getmypid(), 'application_name' => $input['application_name'], ...$output], JSON_THROW_ON_ERROR);
