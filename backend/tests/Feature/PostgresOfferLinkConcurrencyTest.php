<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Services\BookingOfferLinkService;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Services\VehiclePricingService;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class PostgresOfferLinkConcurrencyTest extends TestCase
{
    private Booking $booking;

    private User $admin;

    private string $token;

    private string $revision;

    private string $marker;

    private string $gate;

    private ?Process $process = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Offer lock schedules require PostgreSQL.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-08-01 10:00', 'Asia/Bangkok'));
        $this->seed();
        PricingCalendarSetup::activate();
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true]);
        $this->admin = User::factory()->create();
        $prices = $enabled = [];
        foreach (['high', 'middle', 'low'] as $season) {
            foreach (['1d', '7d', '14d', '21d', 'month'] as $tier) {
                $prices[$season][$tier] = 1500;
                $enabled[$season][$tier] = true;
            }
        }
        app(VehiclePricingService::class)->replaceMatrix($vehicle, $prices, $enabled);
        $this->booking = app(BookingService::class)->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id, vehicleId: $vehicle->id,
            startsOn: '2026-08-10', endsOn: '2026-08-15', source: BookingSource::AdminManual,
        ), BookingActor::admin($this->admin->id));
        $service = app(BookingOfferLinkService::class);
        $this->token = basename($service->issue($this->booking, $this->admin->id)['url']);
        $this->revision = $service->revision($service->find($this->token));
        $this->marker = storage_path('framework/testing/offer-'.bin2hex(random_bytes(6)));
        $this->gate = $this->marker.'.go';
    }

    protected function tearDown(): void
    {
        if ($this->process?->isRunning()) {
            $this->process->stop();
        }
        if (isset($this->marker)) {
            @unlink($this->marker);
            @unlink($this->gate);
        }
        parent::tearDown();
    }

    public function test_reissue_between_read_and_lock_prevents_revoked_confirmation(): void
    {
        $this->startWorker();
        $this->await(fn () => file_exists($this->marker));
        app(BookingOfferLinkService::class)->issue($this->booking, $this->admin->id);
        touch($this->gate);
        $this->assertSame('offer_link_invalid', $this->workerResult());
        $this->assertSame('pending', $this->booking->refresh()->status->value);
    }

    public function test_confirmation_waits_on_vehicle_before_locking_booking(): void
    {
        $this->startWorker();
        $this->await(fn () => file_exists($this->marker));
        DB::beginTransaction();
        try {
            DB::table('vehicles')->where('id', $this->booking->vehicle_id)->lockForUpdate()->first();
            $pid = (int) file_get_contents($this->marker);
            touch($this->gate);
            $this->await(function () use ($pid): bool {
                DB::select('SELECT pg_stat_clear_snapshot()');
                $activity = DB::selectOne('SELECT wait_event_type, query FROM pg_stat_activity WHERE pid = ?', [$pid]);

                return $activity !== null && $activity->wait_event_type === 'Lock' && str_contains($activity->query, '"vehicles"');
            });
            // NOWAIT succeeds only when confirmation has not acquired booking first.
            $row = DB::selectOne('SELECT id FROM bookings WHERE id = ? FOR UPDATE NOWAIT', [$this->booking->id]);
            $this->assertSame($this->booking->id, $row->id);
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame('approved', $this->workerResult());
        $this->assertSame('approved', $this->booking->refresh()->status->value);
        $this->assertSame(1, DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', 'approved')->count());
    }

    private function startWorker(): void
    {
        $connection = config('database.connections.pgsql');
        $env = ['APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'DB_CONNECTION' => 'pgsql', 'DB_URL' => '',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
            'WEBSITE_BLOCK_OUTBOUND' => 'true', 'GOOGLE_CALENDAR_ENABLED' => 'false'];
        foreach (['host', 'port', 'database', 'username', 'password', 'sslmode'] as $key) {
            $env['DB_'.strtoupper($key)] = (string) $connection[$key];
        }
        $this->process = new Process([PHP_BINARY, base_path('tests/Support/offer_link_worker.php'), $this->token, $this->revision, $this->marker, $this->gate], base_path(), $env, timeout: 20);
        $this->process->start();
    }

    private function await(callable $condition): void
    {
        $deadline = microtime(true) + 10;
        while (! $condition()) {
            if (microtime(true) > $deadline) {
                $this->fail('Offer worker did not reach the expected database state: '.$this->process?->getErrorOutput());
            }
            usleep(10000);
        }
    }

    private function workerResult(): string
    {
        $this->process->wait();
        $this->assertSame(0, $this->process->getExitCode(), $this->process->getErrorOutput());

        return json_decode($this->process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['result'];
    }
}
