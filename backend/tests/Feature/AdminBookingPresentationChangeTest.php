<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\Booking;
use App\Models\BookingPriceSnapshot;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class AdminBookingPresentationChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        PricingCalendarSetup::activate();
        $this->actingAs(User::factory()->create());
        $this->travelTo(CarbonImmutable::parse('2026-11-05 12:00', 'Asia/Bangkok'));
    }

    private function activeRental(
        ?string $returnTime = null,
        ?string $pickupTime = '12:00',
        string $startsOn = '2026-11-06',
        string $endsOn = '2026-11-10',
    ): Booking {
        $vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true])->refresh();
        foreach (PricingSeason::query()->get() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create([
                    'pricing_season_id' => $season->id,
                    'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(),
                    'max_days' => $tier->maximumDays(),
                    'anchor_days' => $tier->anchorDays(),
                    'package_total' => 300 * $tier->anchorDays(),
                    'daily_rate' => '300.000000',
                    'currency' => 'THB',
                    'is_active' => true,
                ]);
            }
        }
        $service = app(BookingService::class);
        $actor = BookingActor::admin((int) auth()->id());
        $booking = $service->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id,
            vehicleId: $vehicle->id,
            startsOn: $startsOn, endsOn: $endsOn,
            source: BookingSource::AdminManual,
            initialStatus: BookingStatus::Approved,
            pickupTime: $pickupTime, returnTime: $returnTime,
        ), $actor);
        $active = $service->activate($booking, $actor);
        $this->assertSame(BookingStatus::Active, $active->bookingStatus());
        $this->assertTrue((bool) $active->occupancy()->firstOrFail()->blocks_availability);

        return $active;
    }

    private function presentation(Booking $booking): array
    {
        // Match BookingController::show's relation contract, including actors
        // created by the real lifecycle rather than empty factory history.
        return app(AdminBookingPresenter::class)->detail($booking->fresh()->load([
            'customer.contacts', 'vehicle.photos', 'priceSnapshots.overriddenByAdmin',
            'latestPriceSnapshot', 'statusHistory.actorAdmin', 'statusHistory.actorCustomer',
            'statusHistory.actorServiceClient', 'documents', 'createdByAdmin',
        ])->loadCount('documents'));
    }

    public function test_zero_one_two_and_three_photos_are_all_exposed_without_changing_photo_records(): void
    {
        foreach ([0, 1, 2, 3] as $count) {
            $booking = Booking::factory()->create();
            $ids = [];
            for ($index = 0; $index < $count; $index++) {
                $photo = $booking->vehicle->photos()->create(['disk' => 'public', 'file_path' => 'synthetic/vehicle-'.$booking->id.'-'.$index.'.webp', 'alt_text' => 'Synthetic vehicle '.$index, 'sort_order' => $index, 'is_primary' => $index === $count - 1]);
                $ids[] = $photo->id;
            }
            $before = $booking->vehicle->photos()->get()->map->getRawOriginal()->all();
            $data = $this->presentation($booking);
            $this->assertCount($count, $data['vehicle_photos']);
            if ($count > 0) {
                $this->assertSame($ids[$count - 1], $data['vehicle_photos'][0]['id']);
                $this->assertNotEmpty($data['vehicle_photos'][0]['url']);
            } else {
                $this->assertNull($data['vehicle_photo_url']);
            }
            $this->assertSame($before, $booking->vehicle->photos()->get()->map->getRawOriginal()->all());
        }
    }

    public function test_share_card_whatsapp_uses_the_site_setting_or_the_main_number(): void
    {
        $booking = Booking::factory()->create();

        config(['website.contacts.whatsapp' => null]);
        $this->assertSame('https://wa.me/66971819946', $this->presentation($booking)['share_whatsapp_url']);

        config(['website.contacts.whatsapp' => 'https://wa.me/66993579612']);
        $this->assertSame('https://wa.me/66993579612', $this->presentation($booking)['share_whatsapp_url']);

        config(['website.contacts.whatsapp' => 'https://evil.example/66993579612']);
        $this->assertSame('https://wa.me/66971819946', $this->presentation($booking)['share_whatsapp_url']);
    }

    public function test_share_card_telegram_and_map_use_the_site_settings_or_safe_defaults(): void
    {
        $booking = Booking::factory()->create();

        config(['website.contacts.telegram' => null, 'website.contacts.maps' => null]);
        $this->assertSame('https://t.me/KohPhanganDrive', $this->presentation($booking)['share_telegram_url']);
        $this->assertSame('https://maps.google.com/?q=9.7010743,100.0317646', $this->presentation($booking)['share_maps_url']);

        config(['website.contacts.telegram' => 'https://t.me/DrivePhanganOffice', 'website.contacts.maps' => 'https://maps.app.goo.gl/AbCdEf123']);
        $this->assertSame('https://t.me/DrivePhanganOffice', $this->presentation($booking)['share_telegram_url']);
        $this->assertSame('https://maps.app.goo.gl/AbCdEf123', $this->presentation($booking)['share_maps_url']);

        config(['website.contacts.telegram' => 'https://evil.example/x', 'website.contacts.maps' => 'javascript:alert(1)']);
        $this->assertSame('https://t.me/KohPhanganDrive', $this->presentation($booking)['share_telegram_url']);
        $this->assertSame('https://maps.google.com/?q=9.7010743,100.0317646', $this->presentation($booking)['share_maps_url']);
    }

    public function test_saved_price_days_use_the_snapshot_with_manual_total_and_payments_separate(): void
    {
        $booking = Booking::factory()->create(['starts_on' => '2026-11-06', 'ends_on' => '2026-11-11', 'prepayment_amount' => 1500, 'deposit_amount' => 5000]);
        BookingPriceSnapshot::create(['booking_id' => $booking->id, 'version' => 1, 'total_days' => 5, 'tier_key' => '1d', 'calculated_total' => '1800.123456', 'rounded_total' => 1800, 'manual_total' => 1650, 'final_total' => 1650, 'currency' => 'THB', 'pricing_source' => 'manual_override', 'override_reason' => 'Synthetic negotiated total', 'breakdown' => [], 'calculated_at' => now()]);
        $presenter = app(AdminBookingPresenter::class);
        $data = $this->presentation($booking);
        $this->assertSame(5, $data['price']['total_days']);
        $this->assertSame(1650, $data['price']['final_total']);
        $this->assertEquals(330, $data['price']['final_total'] / $data['price']['total_days']);

        $operator = $presenter->reviewerDetail($booking->fresh());
        $this->assertArrayNotHasKey('price', $operator);
        $this->assertArrayNotHasKey('payments', $operator);
    }

    public function test_restore_action_requires_latest_verified_admin_completion_and_current_manage_authority(): void
    {
        $admin = auth()->user();
        $booking = app(BookingService::class)->complete($this->activeRental(), BookingActor::admin($admin->id));
        $this->assertSame(BookingStatus::Completed, $booking->bookingStatus());
        $this->assertDatabaseMissing('vehicle_occupancies', ['booking_id' => $booking->id]);
        $history = $booking->statusHistory()->reorder('id', 'desc')->firstOrFail();
        $this->assertSame(BookingStatus::Active, $history->from_status);
        $this->assertSame(BookingStatus::Completed, $history->to_status);
        $presenter = app(AdminBookingPresenter::class);
        $data = $this->presentation($booking);
        $this->assertTrue($data['actions']['restore_completion']);
        $this->assertSame($history->id, $data['completion_history_id']);
        $this->assertNotNull($data['completed_at']);
        $this->actingAs(User::factory()->create(['role' => 'booking_reviewer']));
        $this->assertFalse($this->presentation($booking)['actions']['restore_completion']);
        $this->actingAs($admin);
        $booking->statusHistory()->create(['from_status' => 'completed', 'to_status' => 'completed', 'actor_type' => 'system']);
        $this->assertFalse($this->presentation($booking)['actions']['restore_completion']);
    }

    public static function appTimezones(): array
    {
        return [
            'UTC' => ['UTC'],
            'island time' => ['Asia/Bangkok'],
            'Moscow' => ['Europe/Moscow'],
        ];
    }

    #[DataProvider('appTimezones')]
    public function test_return_warning_uses_the_island_date_and_exact_time_when_recorded(string $appTimezone): void
    {
        $previousTimezone = date_default_timezone_get();
        config(['app.timezone' => $appTimezone, 'business.timezone' => 'Asia/Bangkok']);
        date_default_timezone_set($appTimezone);
        try {
            $dateOnly = $this->activeRental(pickupTime: null, endsOn: '2026-11-12');
            $sameDay = $this->activeRental(pickupTime: null, startsOn: '2026-11-12', endsOn: '2026-11-12');
            $exact = $this->activeRental(returnTime: '22:16:30', pickupTime: null, endsOn: '2026-11-12');
            $midnight = $this->activeRental(returnTime: '00:00', endsOn: '2026-11-12');

            $this->travelTo(CarbonImmutable::parse('2026-11-11T16:59:59Z'));
            $this->assertTrue($this->presentation($dateOnly)['completion_is_early']);
            $this->assertTrue($this->presentation($sameDay)['completion_is_early']);
            $this->assertTrue($this->presentation($midnight)['completion_is_early']);

            $this->travelTo(CarbonImmutable::parse('2026-11-11T17:00:00Z'));
            $this->assertFalse($this->presentation($dateOnly)['completion_is_early']);
            $this->assertFalse($this->presentation($sameDay)['completion_is_early']);
            $this->assertFalse($this->presentation($midnight)['completion_is_early']);
            $this->assertSame(['date' => '2026-11-12', 'at' => null, 'timezone' => 'Asia/Bangkok'], $this->presentation($dateOnly)['planned_return']);
            $this->assertSame('2026-11-12T00:00:00+07:00', $this->presentation($midnight)['planned_return']['at']);

            $this->travelTo(CarbonImmutable::parse('2026-11-12T15:16:29Z'));
            $this->assertFalse($this->presentation($dateOnly)['completion_is_early']);
            $this->assertTrue($this->presentation($exact)['completion_is_early']);
            $this->assertSame('2026-11-12T22:16:30+07:00', $this->presentation($exact)['planned_return']['at']);
            $this->travelTo(CarbonImmutable::parse('2026-11-12T15:16:30Z'));
            $this->assertFalse($this->presentation($exact)['completion_is_early']);
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }
}
