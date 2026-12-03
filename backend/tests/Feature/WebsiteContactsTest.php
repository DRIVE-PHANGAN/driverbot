<?php

namespace Tests\Feature;

use App\Domain\Bookings\Presenters\AdminBookingPresenter;
use App\Domain\Bookings\Presenters\BookingContactPresenter;
use App\Domain\Bookings\Services\BookingDetailsService;
use App\Domain\Customers\Services\PhoneNumberService;
use App\Domain\Integrations\Bot\Services\TelegramCustomerService;
use App\Domain\Notifications\Services\AdminTelegramRecipientResolver;
use App\Domain\Notifications\Services\TelegramNotificationRenderer;
use App\Domain\Pricing\Enums\PricingTier;
use App\Domain\Website\GuestBookingService;
use App\Models\AdminTelegramBinding;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\NotificationOutbox;
use App\Models\PricingSeason;
use App\Models\RentalPolicy;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class WebsiteContactsTest extends TestCase
{
    use RefreshDatabase;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 09:00:00', 'Asia/Bangkok'));
        config(['app.key' => 'base64:'.base64_encode(str_repeat('c', 32)), 'website.enabled' => true, 'website.domain' => null, 'website.url' => 'https://rent.example.invalid',
            'website.accepting_requests' => true, 'website.terms_version' => 'CONTACT-TEST',
            'website.policies.terms.en' => 'Test terms', 'website.policies.privacy.en' => 'Test privacy',
            'notifications.telegram.admin_chat_id' => null, 'notifications.telegram.bot_token' => null]);
        $this->seed();
        // Contact snapshots use the existing three-day fixture, independently of default admission.
        RentalPolicy::query()->updateOrCreate(['id' => 1], ['minimum_days' => 3]);
        PricingCalendarSetup::activate();
        $this->vehicle = Vehicle::factory()->create(['is_active' => true, 'is_visible_for_booking' => true, 'category_id' => null]);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $this->vehicle->priceTiers()->create(['pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(), 'anchor_days' => $tier->anchorDays(),
                    'package_total' => 1000 * $tier->anchorDays(), 'daily_rate' => '1000.000000', 'currency' => 'THB', 'is_active' => true]);
            }
        }
    }

    public function test_metadata_parser_preserves_national_zero_and_international_numbers(): void
    {
        $phones = app(PhoneNumberService::class);
        $this->assertSame('+442079460018', $phones->normalize('020 7946 0018', 'GB'));
        $this->assertSame('+390669820001', $phones->normalize('06 6982 0001', 'IT'));
        $this->assertSame('+442079460018', $phones->normalize('+44 20 7946 0018', 'TH'));
        $this->assertSame('+12025550123', $phones->normalizeInternational('12025550123'));
        $this->assertNull($phones->normalizeInternational('02079460018'));
        $this->assertNull($phones->normalize('123', 'TH'));
        $this->assertNull($phones->normalize('+12025550123 ext 2', 'US'));
        $this->assertNull($phones->normalize('+12025550123', 'ZZ'));
        foreach (['en', 'ru', 'uk'] as $locale) {
            $countries = $phones->countries($locale);
            $this->assertGreaterThan(200, count($countries));
            $this->assertSame('+66', collect($countries)->firstWhere('iso2', 'TH')['dial_code']);
            $this->assertNotSame('TH', collect($countries)->firstWhere('iso2', 'TH')['label']);
            $this->assertSame('+1', collect($countries)->firstWhere('iso2', 'US')['dial_code']);
            $this->assertSame('+1', collect($countries)->firstWhere('iso2', 'CA')['dial_code']);
        }
    }

    public function test_phone_country_optional_contacts_and_preference_are_validated_before_writes(): void
    {
        $path = '/en/book/'.$this->vehicle->id;
        foreach ([['phone' => '', 'contact_channel' => 'email', 'contact_value' => 'old@example.invalid'],
            ['phone_country' => 'ZZ'], ['phone' => 'not a number'], ['email' => 'not-email'], ['telegram_username' => '@x'],
            ['whatsapp' => '123'], ['preferred_contact_channel' => 'whatsapp'], ['phone_country' => ['US']], ['phone' => ['123']]] as $invalid) {
            $this->postJson($path, [...$this->payload(), ...$invalid])->assertUnprocessable();
            $this->travel(2)->minutes();
        }
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('customers', 0);
        Http::assertNothingSent();
    }

    public function test_all_contacts_are_a_booking_snapshot_not_verified_or_merged_by_number(): void
    {
        $existing = Customer::factory()->create(['name' => 'Existing unrelated profile']);
        $existing->contacts()->create(['type' => 'phone', 'value' => '+12025550123', 'normalized_value' => '+12025550123', 'verified_at' => now()]);
        $data = [...$this->payload(), 'email' => 'qa@example.invalid', 'telegram_username' => '@synthetic_qa', 'whatsapp' => '+442079460018', 'preferred_contact_channel' => 'whatsapp'];
        $this->post('/en/book/'.$this->vehicle->id, $data)->assertStatus(303);
        $booking = Booking::query()->firstOrFail();
        $this->assertNotSame($existing->id, $booking->customer_id);
        $this->assertCount(4, $booking->contact_snapshot['contacts']);
        $this->assertArrayNotHasKey('contact_snapshot', $booking->toArray());
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/quote?starts_on=2026-11-05&ends_on=2026-11-08')->assertOk()->assertDontSee('qa@example.invalid')->assertDontSee('contact_snapshot');
        $this->getJson('/en/vehicles/'.$this->vehicle->id.'/availability?from=2026-11-01&to=2026-11-20')->assertOk()->assertDontSee('qa@example.invalid')->assertDontSee('contact_snapshot');
        $this->get('/en/scooters')->assertOk()->assertDontSee('qa@example.invalid')->assertDontSee('contact_snapshot');
        foreach ($booking->contact_snapshot['contacts'] as $contact) {
            $this->assertFalse($contact['verified']);
        }
        $this->assertSame('whatsapp', $booking->contact_snapshot['preferred_contact_channel']);
        $this->assertSame(0, $booking->customer->contacts()->whereNotNull('verified_at')->count());
        $booking->customer->forceFill(['name' => 'Changed profile name'])->save();
        $booking->customer->contacts()->where('type', 'phone')->update(['value' => '+12025550199']);
        $booking->unsetRelation('customer');
        $presenter = app(AdminBookingPresenter::class);
        $detail = $presenter->detail($booking->load(['customer.contacts', 'vehicle', 'latestPriceSnapshot', 'priceSnapshots.overriddenByAdmin', 'statusHistory.actorAdmin', 'statusHistory.actorCustomer', 'documents', 'createdByAdmin']));
        $review = $presenter->reviewerDetail($booking);
        $this->assertSame('Synthetic renter', $detail['customer']['name']);
        $this->assertSame('+12025550123', $detail['customer']['phone']);
        $this->assertSame($detail['customer']['contacts'], $review['customer']['contacts']);
        $this->assertSame('whatsapp', $detail['customer']['preferred_contact_channel']);
        $this->assertSame('booking_snapshot', $detail['customer']['contacts'][0]['source']);
        Http::assertNothingSent();
    }

    public function test_authenticated_profile_is_not_overwritten_and_callback_runs_only_for_new_booking(): void
    {
        $customer = Customer::factory()->create(['name' => 'Verified profile']);
        $contact = $customer->contacts()->create(['type' => 'phone', 'value' => '+12025550199', 'normalized_value' => '+12025550199', 'verified_at' => now()]);
        $calls = 0;
        $callback = function (Booking $booking) use (&$calls): void {
            $calls++;
            $this->assertNotNull($booking->contact_snapshot);
        };
        $service = app(GuestBookingService::class);
        $data = $this->payload();
        $first = $service->create($this->vehicle->id, 'en', hash('sha256', 'synthetic-auth-owner'), $data, $customer, $callback);
        $this->travel(4)->days();
        $repeat = $service->create($this->vehicle->id, 'en', hash('sha256', 'synthetic-auth-owner'), $data, $customer, $callback);
        $this->assertSame($first->id, $repeat->id);
        $this->assertSame(1, $calls);
        $this->assertSame($customer->id, $first->customer_id);
        $this->assertSame('Verified profile', $customer->fresh()->name);
        $this->assertSame('+12025550199', $contact->fresh()->value);
        $this->assertNotNull($contact->fresh()->verified_at);
        $this->assertDatabaseCount('customer_contacts', 1);
        $this->assertFalse($first->contact_snapshot['contacts'][0]['verified']);
    }

    public function test_booking_corrections_override_only_changed_contact_and_explicit_empty_suppresses_fallback(): void
    {
        $booking = Booking::factory()->create();
        $phone = $booking->customer->contacts()->create(['type' => 'phone', 'value' => '+12025550123', 'normalized_value' => '+12025550123', 'verified_at' => now()]);
        $booking->customer->contacts()->create(['type' => 'email', 'value' => 'profile@example.invalid', 'normalized_value' => 'profile@example.invalid', 'verified_at' => now()]);
        $admin = User::factory()->create();
        $data = ['expected_details_version' => 1, 'contact_name' => $booking->customer->name, 'contact_phone' => '+12025550123', 'contact_telegram' => '',
            'payments' => ['prepayment' => ['amount' => null, 'currency' => 'THB', 'received' => false], 'deposit' => ['amount' => null, 'currency' => 'USD', 'received' => false]]];
        $service = app(BookingDetailsService::class);
        $booking = $service->update($booking, $data, $admin);
        $this->assertNull($booking->contact_phone);
        $this->assertTrue(collect(app(BookingContactPresenter::class)->contacts($booking))->firstWhere('type', 'phone')['verified']);
        $data['expected_details_version'] = $booking->details_version;
        $data['contact_phone'] = '+12025550199';
        $booking = $service->update($booking, $data, $admin);
        $contacts = collect(app(BookingContactPresenter::class)->contacts($booking));
        $this->assertFalse($contacts->firstWhere('type', 'phone')['verified']);
        $this->assertTrue($contacts->firstWhere('type', 'email')['verified']);
        $this->assertNotNull($phone->fresh()->verified_at);
        $booking->forceFill(['contact_phone' => ''])->save();
        $this->assertNotContains('phone', array_column(app(BookingContactPresenter::class)->contacts($booking), 'type'));
    }

    public function test_bot_changes_clear_only_changed_contact_verification(): void
    {
        $customer = Customer::factory()->create();
        $contact = $customer->contacts()->create(['type' => 'phone', 'value' => '+12025550123', 'normalized_value' => '+12025550123', 'is_primary' => true, 'verified_at' => now()]);
        app(TelegramCustomerService::class)->update($customer, ['phone' => '+12025550123']);
        $this->assertNotNull($contact->fresh()->verified_at);
        app(TelegramCustomerService::class)->update($customer, ['phone' => '+12025550199']);
        $this->assertNull($contact->fresh()->verified_at);
    }

    public function test_admin_notification_uses_snapshot_contacts_escaped_and_customer_message_does_not_leak_them(): void
    {
        $booking = $this->createGuest();
        $booking->forceFill(['contact_snapshot' => ['version' => 1, 'name' => 'Snapshot <name>', 'preferred_contact_channel' => 'email', 'contacts' => [
            ['type' => 'phone', 'value' => '+12025550123', 'verified' => false], ['type' => 'email', 'value' => 'private<&>@example.invalid', 'verified' => false],
            ['type' => 'telegram_username', 'value' => '@private_qa', 'verified' => false], ['type' => 'whatsapp', 'value' => '+442079460018', 'verified' => false],
        ]]])->save();
        $admin = User::factory()->create(['role' => 'booking_reviewer']);
        $binding = AdminTelegramBinding::query()->create(['admin_user_id' => $admin->id, 'telegram_user_id' => '199999', 'telegram_chat_id' => '199999', 'connected_at' => now(), 'generation' => 1, 'locale' => 'en']);
        $recipient = app(AdminTelegramRecipientResolver::class)->recipients()->first();
        $this->assertSame($binding->recipientKey(), $recipient->outboxRecipient);
        $notification = NotificationOutbox::query()->create(['deduplication_key' => (string) Str::uuid(), 'event_type' => 'booking.pending', 'channel' => 'internal', 'recipient' => $binding->recipientKey(), 'payload' => ['booking_public_id' => $booking->public_id], 'status' => 'pending', 'available_at' => now()]);
        $renderer = app(TelegramNotificationRenderer::class);
        $adminText = $renderer->render($notification)->text;
        foreach (['+12025550123', 'private&lt;&amp;&gt;@example.invalid', '@private_qa', '+442079460018', 'Preferred channel: Email', 'Not verified', 'Request source: Website'] as $text) {
            $this->assertStringContainsString($text, $adminText);
        }
        $this->assertStringNotContainsString('private<&>', $adminText);
        $this->assertLessThanOrEqual(4096, mb_strlen(strip_tags(html_entity_decode($adminText))));
        $notification->forceFill(['channel' => 'telegram', 'recipient' => '188888'])->save();
        $customerText = $renderer->render($notification)->text;
        $this->assertStringNotContainsString('private', $customerText);
        $this->assertStringNotContainsString('Preferred channel', $customerText);
        $admin->forceFill(['is_active' => false])->save();
        $this->assertCount(0, app(AdminTelegramRecipientResolver::class)->recipients());
        Http::assertNothingSent();
    }

    public function test_success_recommendation_only_contains_configured_real_channel_links(): void
    {
        $booking = $this->createGuest();
        $path = route('website.status', ['locale' => 'en', 'reference' => $booking->public_id], false);
        config(['business.manager_telegram' => null, 'website.contacts.telegram' => null, 'website.contacts.whatsapp' => null]);
        $this->get($path)->assertOk()->assertSee('Messaging links are not available here yet.')->assertDontSee('href="#"', false);
        config(['business.manager_telegram' => '@synthetic_company', 'website.contacts.telegram' => 'https://t.me/legacy_different_contact', 'website.contacts.whatsapp' => 'https://wa.me/12025550123']);
        $this->get($path)->assertOk()->assertSee('https://t.me/synthetic_company', false)->assertSee('https://wa.me/12025550123', false)->assertSee('Sending a message does not confirm the rental.');
        $this->get($path)->assertOk()->assertDontSee('legacy_different_contact');
    }

    public function test_exact_owned_created_legacy_replay_survives_phone_contract_upgrade_without_creating_or_changing_contacts(): void
    {
        $customer = Customer::factory()->create(['name' => 'Legacy renter']);
        $customer->contacts()->create(['type' => 'email', 'value' => 'legacy@example.invalid', 'normalized_value' => 'legacy@example.invalid', 'verified_at' => null]);
        $booking = Booking::factory()->create(['customer_id' => $customer->id, 'vehicle_id' => $this->vehicle->id]);
        $owner = 'synthetic-old-website-owner';
        $legacy = ['idempotency_key' => (string) Str::uuid(), 'name' => 'Legacy renter', 'contact_channel' => 'email', 'contact_value' => 'legacy@example.invalid',
            'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02', 'terms_accepted' => '1', 'terms_version' => 'OLDER-TERMS', 'company' => ''];
        // Build the original b152 fingerprint independently of the new service helper.
        $originalPayload = collect($legacy)->except(['company', 'idempotency_key'])->sortKeys()->all();
        DB::table('website_booking_requests')->insert(['owner_hash' => hash('sha256', $owner), 'idempotency_key' => $legacy['idempotency_key'],
            'payload_hash' => hash('sha256', json_encode(['vehicle' => $this->vehicle->id, 'payload' => $originalPayload], JSON_THROW_ON_ERROR)),
            'contact_channel' => 'email', 'booking_id' => $booking->id, 'created_at' => now(), 'updated_at' => now()]);
        $before = $booking->fresh()->getAttributes();
        $this->withSession(['website_owner' => $owner])->post('/en/book/'.$this->vehicle->id, $legacy)
            ->assertStatus(303)->assertRedirect(route('website.status', ['locale' => 'en', 'reference' => $booking->public_id]));
        $this->assertSame($before, $booking->fresh()->getAttributes());
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('customer_contacts', 1);
        $this->assertDatabaseCount('website_booking_requests', 1);
        $this->withSession(['website_owner' => 'different-owner'])->postJson('/en/book/'.$this->vehicle->id, $legacy)->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->withSession(['website_owner' => $owner])->postJson('/en/book/'.$this->vehicle->id, [...$legacy, 'contact_value' => 'changed@example.invalid'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->withSession(['website_owner' => $owner])->postJson('/en/book/'.$this->vehicle->id, [...$legacy, 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertDatabaseCount('bookings', 1);
        Http::assertNothingSent();
    }

    private function createGuest(): Booking
    {
        $this->post('/en/book/'.$this->vehicle->id, $this->payload())->assertStatus(303);

        return Booking::query()->firstOrFail();
    }

    /** @return array<string, string> */
    private function payload(): array
    {
        return ['idempotency_key' => (string) Str::uuid(), 'name' => 'Synthetic renter', 'phone' => '+12025550123', 'phone_country' => 'US',
            'preferred_contact_channel' => 'phone', 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-08', 'terms_accepted' => '1', 'terms_version' => 'CONTACT-TEST', 'company' => ''];
    }
}
