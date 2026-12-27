<?php

namespace Tests\Feature;

use App\Domain\Bookings\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\NotificationOutbox;
use Illuminate\Support\Facades\DB;

class BotApiBookingChangeTest extends BotApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['notifications.telegram.admin_chat_id' => '-100500', 'notifications.telegram.bot_token' => null]);
    }

    public function test_customer_previews_then_moves_their_request_to_new_dates_and_the_team_is_told(): void
    {
        $booking = $this->request('300001', '2026-09-20', '2026-09-26');
        $path = "/api/v1/bot/bookings/{$booking->public_id}/dates";

        $this->withHeaders($this->apiHeaders('300001'))->getJson("/api/v1/bot/bookings/{$booking->public_id}")
            ->assertOk()->assertJsonPath('data.changes.can_change_dates', true)->assertJsonPath('data.changes.can_change_options', true);

        $preview = $this->withHeaders($this->apiHeaders('300001', 'dates-preview'))
            ->postJson($path, ['starts_on' => '2026-09-22', 'ends_on' => '2026-09-29', 'time' => '13:00', 'preview' => true])
            ->assertOk()->json('data.quote');
        $this->assertSame(7, $preview['total_days']);
        $this->assertSame('2026-09-20', $booking->refresh()->starts_on->format('Y-m-d'));

        $this->withHeaders($this->apiHeaders('300001', 'dates-save'))
            ->postJson($path, ['starts_on' => '2026-09-22', 'ends_on' => '2026-09-29', 'time' => '13:00'])
            ->assertOk()
            ->assertJsonPath('data.starts_on', '2026-09-22')->assertJsonPath('data.ends_on', '2026-09-29')
            ->assertJsonPath('data.pickup_time', '13:00')->assertJsonPath('data.return_time', '13:00')
            ->assertJsonPath('data.price.final_total', $preview['final_total']);

        $this->assertSame(1, NotificationOutbox::query()->where('event_type', 'booking.dates_changed_by_client')->count());
        $this->assertSame(0, NotificationOutbox::query()->where('event_type', 'booking.dates_changed')->count());
    }

    public function test_dates_follow_the_cancellation_rule_and_the_minimum_rental(): void
    {
        $booking = $this->request('300002', '2026-08-20', '2026-08-26');
        $this->setStatus($booking, BookingStatus::Approved);
        $path = "/api/v1/bot/bookings/{$booking->public_id}/dates";

        // 11 days before the start: less than 17, so the manager changes it.
        $this->withHeaders($this->apiHeaders('300002'))->getJson("/api/v1/bot/bookings/{$booking->public_id}")
            ->assertJsonPath('data.changes.can_change_dates', false)->assertJsonPath('data.changes.can_change_options', true);
        $this->withHeaders($this->apiHeaders('300002', 'dates-late'))
            ->postJson($path, ['starts_on' => '2026-08-21', 'ends_on' => '2026-08-27', 'time' => '10:00'])
            ->assertStatus(409)->assertJsonPath('error.code', 'CLIENT_CHANGE_REQUIRES_MANAGER');

        $early = $this->request('300003', '2026-10-10', '2026-10-16');
        $this->withHeaders($this->apiHeaders('300003', 'dates-short'))
            ->postJson("/api/v1/bot/bookings/{$early->public_id}/dates", ['starts_on' => '2026-10-10', 'ends_on' => '2026-10-12', 'time' => '10:00'])
            ->assertStatus(422);
        $this->assertSame('2026-10-16', $early->refresh()->ends_on->format('Y-m-d'));
    }

    public function test_options_change_at_any_time_while_the_rental_is_live(): void
    {
        $booking = $this->request('300004', '2026-08-12', '2026-08-18');
        $this->setStatus($booking, BookingStatus::Active);
        $path = "/api/v1/bot/bookings/{$booking->public_id}/options";

        $this->withHeaders($this->apiHeaders('300004', 'options-1'))
            ->postJson($path, ['helmets_quantity' => 3, 'delivery_required' => true])
            ->assertStatus(422);
        $this->withHeaders($this->apiHeaders('300004', 'options-2'))
            ->postJson($path, ['helmets_quantity' => 3, 'delivery_required' => true, 'delivery_address' => 'Haad Rin resort'])
            ->assertOk()
            ->assertJsonPath('data.options.helmets_quantity', 3)
            ->assertJsonPath('data.options.delivery_address', 'Haad Rin resort');
        $this->assertSame(1, NotificationOutbox::query()->where('event_type', 'booking.options_changed_by_client')->count());

        $this->setStatus($booking, BookingStatus::Completed);
        $this->withHeaders($this->apiHeaders('300004', 'options-3'))
            ->postJson($path, ['helmets_quantity' => 0, 'delivery_required' => false])
            ->assertStatus(409)->assertJsonPath('error.code', 'BOOKING_OPTIONS_LOCKED');
    }

    private function setStatus(Booking $booking, BookingStatus $status): void
    {
        DB::table('bookings')->where('id', $booking->id)->update(['status' => $status->value]);
    }

    private function request(string $telegramId, string $startsOn, string $endsOn): Booking
    {
        $this->syncCustomer($telegramId);
        $payload = $this->bookingPayload($this->bookableVehicle('Honda Click '.$telegramId));
        $payload['items'][0] = [...$payload['items'][0], 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'pickup_time' => '10:00', 'return_time' => '10:00'];
        $this->withHeaders($this->apiHeaders($telegramId, "create-{$telegramId}"))->postJson('/api/v1/bot/bookings', $payload)->assertCreated();

        return Booking::query()->latest('id')->firstOrFail();
    }
}
