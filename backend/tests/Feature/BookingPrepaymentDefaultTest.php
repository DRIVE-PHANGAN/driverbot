<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingDetailsService;
use App\Domain\Bookings\Services\BookingService;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;

class BookingPrepaymentDefaultTest extends BotApiTestCase
{
    private User $admin;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        // These legacy process/payment fixtures use an explicitly configured three-day policy.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        $this->admin = User::factory()->create();
        $this->reviewer = User::factory()->create(['role' => 'booking_reviewer']);
    }

    public function test_actual_bot_http_creation_and_retry_keep_the_new_prepayment_unknown(): void
    {
        $this->syncCustomer('118001');
        $vehicle = $this->bookableVehicle();
        $payload = $this->bookingPayload($vehicle);
        $headers = $this->apiHeaders('118001', 'prepayment018-bot-once');
        foreach ([1, 2] as $attempt) {
            $this->withHeaders($headers)->postJson('/api/v1/bot/bookings', $payload)->assertCreated()
                ->assertJsonPath('data.0.booking.payments.prepayment.amount', null)
                ->assertJsonPath('data.0.booking.payments.prepayment.received', false);
        }
        $this->assertDatabaseCount('bookings', 1);
        $booking = Booking::query()->sole();
        $this->assertSame(BookingStatus::Pending, $booking->bookingStatus());
        $this->assertGreaterThan(0, $booking->latestPriceSnapshot->final_total);
        $this->assertLessThan(1500, $booking->latestPriceSnapshot->final_total);
        $this->assertNull($booking->prepayment_amount);
        $this->assertNull($booking->prepayment_received_at);
        $this->assertSame('THB', $booking->prepayment_currency);
    }

    public function test_legacy_bot_process_null_amount_and_currency_survive_submit_and_reviewer_approval(): void
    {
        $booking = $this->process(['prepayment_amount' => null, 'prepayment_currency' => null]);
        $booking = app(BookingService::class)->submitProcess($booking, BookingActor::customer($booking->customer_id));
        $this->assertSame(BookingStatus::Pending, $booking->bookingStatus());
        $this->assertNull($booking->prepayment_amount);
        $this->assertNull($booking->prepayment_currency);
        $snapshot = $booking->latestPriceSnapshot->getRawOriginal();
        $booking = app(BookingService::class)->approve($booking, BookingActor::admin($this->reviewer->id));
        $this->assertSame(BookingStatus::Approved, $booking->bookingStatus());
        $this->assertNull($booking->prepayment_amount);
        $this->assertNull($booking->prepayment_currency);
        $this->assertFalse($booking->paymentsSummary()['prepayment']['received']);
        $this->assertSame($snapshot, $booking->latestPriceSnapshot->getRawOriginal());
    }

    public function test_explicit_existing_amount_currency_receipts_and_payment_audit_survive_submit_and_approval(): void
    {
        $booking = $this->recordPayments($this->process());
        $money = $this->money($booking);
        $audit = AuditLog::query()->where('action', 'booking.details_updated')->sole();
        $auditBefore = $audit->getRawOriginal();
        $booking = app(BookingService::class)->submitProcess($booking, BookingActor::customer($booking->customer_id));
        $this->assertSame($money, $this->money($booking));
        $booking = app(BookingService::class)->approve($booking, BookingActor::admin($this->reviewer->id));
        $this->assertSame($money, $this->money($booking));
        $this->assertSame('1500.00', $booking->prepayment_amount);
        $this->assertTrue($booking->paymentsSummary()['prepayment']['received']);
        $this->assertTrue($booking->paymentsSummary()['deposit']['received']);
        $this->assertSame($auditBefore, $audit->fresh()->getRawOriginal());
        $this->assertSame(1, AuditLog::query()->where('action', 'booking.details_updated')->count());
        $this->actingAs($this->reviewer)->patchJson('/bookings/'.$booking->public_id.'/details', [])->assertForbidden();
    }

    public function test_explicit_zero_is_not_replaced_or_treated_as_unknown_on_submit_and_approval(): void
    {
        $booking = $this->process(['prepayment_amount' => 0, 'prepayment_currency' => 'USD']);
        $booking = app(BookingService::class)->submitProcess($booking, BookingActor::customer($booking->customer_id));
        $booking = app(BookingService::class)->approve($booking, BookingActor::admin($this->admin->id));
        $this->assertSame('0.00', $booking->prepayment_amount);
        $this->assertSame('USD', $booking->prepayment_currency);
        $this->assertFalse($booking->paymentsSummary()['prepayment']['received']);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function administrativeCreations(): iterable
    {
        yield 'full admin pending' => ['full_admin', 'pending', false];
        yield 'reviewer pending' => ['booking_reviewer', 'pending', false];
        yield 'full admin approved' => ['full_admin', 'approved', false];
        yield 'reviewer approved' => ['booking_reviewer', 'approved', false];
        yield 'reviewer completed history' => ['booking_reviewer', 'completed', true];
        yield 'full admin active history' => ['full_admin', 'active', true];
    }

    #[DataProvider('administrativeCreations')]
    public function test_new_admin_and_historical_entries_have_no_automatic_prepayment(string $role, string $status, bool $historical): void
    {
        $vehicle = $this->bookableVehicle();
        $booking = $this->createAdministrative($vehicle, $role === 'full_admin' ? $this->admin : $this->reviewer, $status, $historical);
        $this->assertSame($status, $booking->getRawOriginal('status'));
        $this->assertSame($historical, $booking->historical_entry);
        $this->assertSame(850, $booking->latestPriceSnapshot->final_total);
        $this->assertNull($booking->prepayment_amount);
        $this->assertSame('THB', $booking->prepayment_currency);
        $this->assertFalse($booking->paymentsSummary()['prepayment']['received']);
        $this->assertNull($booking->prepayment_received_by_admin_id);
    }

    public function test_creating_another_request_does_not_rewrite_an_existing_paid_booking_or_history(): void
    {
        $old = $this->recordPayments($this->createAdministrative($this->bookableVehicle(), $this->admin, 'approved', false));
        $money = $this->money($old);
        $snapshots = $old->priceSnapshots()->orderBy('id')->get()->map->getRawOriginal()->all();
        $history = $old->statusHistory()->orderBy('id')->get()->map->getRawOriginal()->all();
        $new = $this->createAdministrative($this->bookableVehicle('Another synthetic vehicle'), $this->admin, 'pending', false);
        $this->assertNull($new->prepayment_amount);
        $this->assertSame($money, $this->money($old->fresh()));
        $this->assertSame($snapshots, $old->priceSnapshots()->orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($history, $old->statusHistory()->orderBy('id')->get()->map->getRawOriginal()->all());
    }

    /** @param array<string, mixed> $overrides */
    private function process(array $overrides = []): Booking
    {
        // Process is a legitimate nonblocking legacy bot draft; the model guard
        // allows its creation. Every transition below uses the real service.
        return Booking::factory()->create(array_replace([
            'customer_id' => Customer::factory()->create()->id,
            'vehicle_id' => $this->bookableVehicle()->id,
            'source' => BookingSource::Telegram, 'status' => BookingStatus::Process,
            'starts_on' => '2026-08-10', 'ends_on' => '2026-08-13',
            'pickup_time' => '12:00', 'return_time' => '12:00',
        ], $overrides));
    }

    private function createAdministrative(Vehicle $vehicle, User $admin, string $status, bool $historical): Booking
    {
        return app(BookingService::class)->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id,
            vehicleId: $vehicle->id,
            startsOn: $historical ? '2026-08-01' : '2026-08-10',
            endsOn: $historical ? '2026-08-04' : '2026-08-13',
            source: BookingSource::AdminManual,
            initialStatus: BookingStatus::from($status),
            pickupTime: '12:00', returnTime: '12:00',
            entryMode: $historical ? 'historical' : 'standard',
            historicalReason: $historical ? 'Original synthetic rental entered from records' : null,
            historicalConfirmed: $historical,
            manualTotal: 850, manualPriceReason: 'Explicit original agreed rental total',
        ), BookingActor::admin($admin->id));
    }

    private function recordPayments(Booking $booking): Booking
    {
        $booking->refresh();

        return app(BookingDetailsService::class)->update($booking, [
            'expected_details_version' => $booking->details_version,
            'contact_name' => $booking->customer->name,
            'contact_phone' => '', 'contact_telegram' => '',
            'payments' => [
                'prepayment' => ['amount' => 1500, 'currency' => 'THB', 'received' => true],
                'deposit' => ['amount' => 200, 'currency' => 'USD', 'received' => true],
            ],
        ], $this->admin)->refresh();
    }

    /** @return array<string, mixed> */
    private function money(Booking $booking): array
    {
        $values = [];
        foreach (['prepayment', 'deposit'] as $payment) {
            foreach (['amount', 'currency', 'received_at', 'received_by_admin_id'] as $suffix) {
                $key = $payment.'_'.$suffix;
                $values[$key] = $booking->getRawOriginal($key);
            }
        }
        $values['details_version'] = $booking->getRawOriginal('details_version');

        return $values;
    }
}
