<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingSettingsImport;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PricingCalendarSetup;

class BotCustomerRentalPolicyTest extends BotApiTestCase
{
    public function test_quote_store_and_configuration_share_tomorrow_and_five_day_policy(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->syncCustomer('991001');
        $vehicle = $this->bookableVehicle();
        $this->withHeaders($this->apiHeaders())->getJson('/api/v1/bot/configuration')->assertOk()
            ->assertJsonPath('data.earliest_start_date', '2026-08-10')->assertJsonPath('data.minimum_rental_days', 5);
        foreach ([['2026-08-09', '2026-08-14', 'RENTAL_START_TOO_EARLY'], ['2026-08-10', '2026-08-14', 'MINIMUM_RENTAL_DAYS']] as [$start, $end, $code]) {
            $quote = $this->withHeaders($this->apiHeaders())->postJson('/api/v1/bot/quotes', [
                'quote_mode' => 'provisional',
                'vehicle_id' => $vehicle->id, 'starts_on' => $start, 'ends_on' => $end,
            ])->assertUnprocessable();
            $quote->assertJsonPath('error.code', $code === 'RENTAL_START_TOO_EARLY' ? 'VALIDATION_FAILED' : $code);
            $payload = $this->bookingPayload($vehicle);
            $payload['items'][0] = [...$payload['items'][0], 'starts_on' => $start, 'ends_on' => $end,
                'pickup_time' => '12:00', 'return_time' => '12:00',
                'rental_policy_override' => true, 'rental_policy_override_reason' => 'Untrusted customer flag'];
            $this->withHeaders($this->apiHeaders('991001', 'rejected-'.$start))->postJson('/api/v1/bot/bookings', $payload)
                ->assertUnprocessable()->assertJsonPath('error.code', $code);
        }
        $this->assertDatabaseCount('bookings', 0);
        $this->withHeaders($this->apiHeaders())->postJson('/api/v1/bot/quotes', [
            'quote_mode' => 'provisional',
            'vehicle_id' => $vehicle->id, 'starts_on' => '2026-08-10', 'ends_on' => '2026-08-15',
        ])->assertOk()->assertJsonPath('data.total_days', 5);
    }

    public function test_successful_bot_submission_remains_idempotent_after_its_start_becomes_today(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->syncCustomer('991002');
        $vehicle = $this->bookableVehicle();
        $payload = $this->bookingPayload($vehicle);
        $headers = $this->apiHeaders('991002', 'cutover-replay');
        $this->withHeaders($headers)->postJson('/api/v1/bot/bookings', $payload)->assertCreated();
        $booking = Booking::query()->sole();
        $total = $booking->priceSnapshots()->firstOrFail()->final_total;
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-08-10 09:00:00', 'Asia/Bangkok'));
        $this->withHeaders($headers)->postJson('/api/v1/bot/bookings', $payload)->assertCreated()
            ->assertJsonPath('meta.idempotency_replayed', true);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame(1, $booking->priceSnapshots()->count());
        $this->assertSame($total, $booking->priceSnapshots()->firstOrFail()->final_total);
    }

    public function test_final_quotes_require_actual_times_and_provisional_preview_is_explicit(): void
    {
        $vehicle = $this->bookableVehicle();
        $input = ['vehicle_id' => $vehicle->id, 'starts_on' => '2026-08-10', 'ends_on' => '2026-08-15'];
        $this->withHeaders($this->apiHeaders())->postJson('/api/v1/bot/quotes', $input)->assertUnprocessable()
            ->assertJsonValidationErrors(['pickup_time', 'return_time'], 'error.fields');
        $this->postJson('/api/v1/bot/quotes', [...$input, 'quote_mode' => 'provisional'])->assertOk()
            ->assertJsonPath('data.provisional_times', true)->assertJsonPath('data.pickup_time', '12:00');
        $this->postJson('/api/v1/bot/quotes', [...$input, 'pickup_time' => '15:00', 'return_time' => '15:00'])->assertOk()
            ->assertJsonPath('data.provisional_times', false)->assertJsonPath('data.pickup_time', '15:00');
    }

    public function test_long_adv_rental_matches_preset_preview_admin_website_and_bot_quotes(): void
    {
        config(['website.enabled' => true, 'website.domain' => null]);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/customer-pricing-presets-20261029.json')), true, 512, JSON_THROW_ON_ERROR);
        $data = app(PricingSettingsImport::class)->preview($fixture)['presets']['ADV 160 - 2024'];
        $admin = User::factory()->create();
        $presets = app(PricingPresetService::class);
        $preset = $presets->create(PricingCalendarSetup::payload($data), $admin->id);
        $vehicle = Vehicle::factory()->create(['category_id' => null, 'is_active' => true, 'is_visible_for_booking' => true]);
        $presets->attach($vehicle, $preset, 1, null, 1, 'en');

        $dates = ['starts_on' => '2026-12-15', 'ends_on' => '2027-01-29'];
        $query = '?'.http_build_query($dates);
        $presetQuote = route('pricing-presets.calculate', $preset);
        $this->actingAs($admin)->getJson($presetQuote.$query)->assertOk()
            ->assertJsonPath('data.algorithm', 'calculator-v3')
            ->assertJsonPath('data.total', 11600)
            ->assertJsonPath('data.blocks.1.monthly_proration_days', 31);
        $this->getJson($presetQuote.'?days=45&season=high')->assertOk()
            ->assertJsonPath('data.total', 11600)
            ->assertJsonPath('data.monthly_proration_days', 31)
            ->assertJsonPath('matrix.high.13', 4700)
            ->assertJsonPath('matrix.high.29', 8000);
        $adminQuote = $this->getJson(route('vehicles.pricing.quote', $vehicle).$query)->assertOk()
            ->assertJsonPath('data.final_total', 11600)
            ->assertJsonPath('data.breakdown.1.tier', 'month')
            ->assertJsonPath('data.breakdown.1.package_total', 8000)
            ->assertJsonPath('data.breakdown.1.anchor_days', 31)
            ->assertJsonPath('data.breakdown.1.subtotal', '3600.000000');
        $this->getJson(route('website.quote', ['locale' => 'ru', 'vehicle' => $vehicle->id]).$query)->assertOk()
            ->assertJsonPath('data.quote.final_total', 11600)
            ->assertJsonPath('data.quote.average_daily', 257.78)
            ->assertJsonPath('data.quote.calculation', $adminQuote->json('data.calculation'));
        $this->withHeaders($this->apiHeaders())->postJson('/api/v1/bot/quotes', [
            'vehicle_id' => $vehicle->id, ...$dates, 'quote_mode' => 'provisional',
        ])->assertOk()
            ->assertJsonPath('data.final_total', 11600)
            ->assertJsonPath('data.average_daily_rate', 258)
            ->assertJsonPath('data.calculation', $adminQuote->json('data.calculation'));
    }

    public function test_provisional_list_retains_partial_return_day_and_final_quote_uses_actual_hours(): void
    {
        $vehicle = $this->bookableVehicle();
        $admin = User::factory()->create();
        $rental = app(BookingService::class)->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id, vehicleId: $vehicle->id,
            startsOn: '2026-08-10', endsOn: '2026-08-13', pickupTime: '12:00', returnTime: '14:00',
            source: BookingSource::AdminManual,
            initialStatus: BookingStatus::Approved,
        ), BookingActor::admin($admin->id));
        $this->withHeaders($this->apiHeaders())->getJson('/api/v1/bot/vehicles/available?quote_mode=provisional&start_date=2026-08-13&end_date=2026-08-18')
            ->assertOk()->assertJsonPath('meta.provisional_times', true)->assertJsonPath('data.0.id', $vehicle->id);
        $calendar = $this->getJson('/api/v1/bot/vehicles/'.$vehicle->id.'/availability?quote_mode=provisional&start_date=2026-08-13&end_date=2026-08-18')
            ->assertOk()->assertJsonPath('data.provisional_times', true)->assertJsonPath('data.day_availability.0.state', 'partial')
            ->assertJsonPath('data.unavailable_dates', []);
        $this->assertStringNotContainsString($rental->public_id, $calendar->getContent());
        $input = ['vehicle_id' => $vehicle->id, 'starts_on' => '2026-08-13', 'ends_on' => '2026-08-18'];
        $this->postJson('/api/v1/bot/quotes', [...$input, 'quote_mode' => 'provisional'])->assertOk()->assertJsonPath('data.available', false);
        $this->postJson('/api/v1/bot/quotes', [...$input, 'pickup_time' => '14:00', 'return_time' => '14:00'])->assertOk()->assertJsonPath('data.available', true);
        $this->postJson('/api/v1/bot/quotes', [...$input, 'pickup_time' => '13:59', 'return_time' => '14:00'])->assertOk()->assertJsonPath('data.available', false);
    }

    public function test_final_store_never_accepts_missing_times_even_with_a_provisional_flag(): void
    {
        $this->syncCustomer('991003');
        $vehicle = $this->bookableVehicle();
        $payload = $this->bookingPayload($vehicle);
        unset($payload['items'][0]['pickup_time'], $payload['items'][0]['return_time']);
        $payload['quote_mode'] = 'provisional';
        $this->withHeaders($this->apiHeaders('991003', 'missing-final-times'))->postJson('/api/v1/bot/bookings', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['items.0.pickup_time', 'items.0.return_time'], 'error.fields');
        $this->assertDatabaseCount('bookings', 0);
    }
}
