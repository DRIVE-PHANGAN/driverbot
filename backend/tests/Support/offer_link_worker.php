<?php

use App\Domain\Bookings\Exceptions\BookingException;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Domain\Bookings\Services\BookingService;
use App\Models\BookingOfferLink;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || DB::getDriverName() !== 'pgsql' || ! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Offer race worker requires a PostgreSQL test database.');
}
Queue::fake();
Http::preventStrayRequests();
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-01 10:00', 'Asia/Bangkok'));
Carbon::setTestNow(CarbonImmutable::now());
[$script, $token, $revision, $marker, $gate] = $argv;
$service = new class(app(BookingService::class), $marker, $gate) extends BookingOfferLinkService
{
    public function __construct(BookingService $bookings, private string $marker, private string $gate)
    {
        parent::__construct($bookings);
    }

    public function find(string $token): ?BookingOfferLink
    {
        $link = parent::find($token);
        file_put_contents($this->marker, (string) DB::selectOne('SELECT pg_backend_pid() AS pid')->pid);
        $deadline = microtime(true) + 10;
        while (! file_exists($this->gate)) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Offer race gate timed out.');
            }
            usleep(10000);
        }

        return $link;
    }
};
try {
    $service->confirm($token, 'TEST-1', null, $revision);
    echo json_encode(['result' => 'approved'], JSON_THROW_ON_ERROR);
} catch (BookingException $exception) {
    echo json_encode(['result' => $exception->errorCode], JSON_THROW_ON_ERROR);
}
