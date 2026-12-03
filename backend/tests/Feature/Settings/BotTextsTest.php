<?php

namespace Tests\Feature\Settings;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\BotApiTestCase;

class BotTextsTest extends BotApiTestCase
{
    public function test_only_verified_active_full_administrators_can_open_or_change_the_editor(): void
    {
        $this->get('/settings/bot-texts')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create(['role' => 'booking_reviewer']))
            ->getJson('/settings/bot-texts')->assertForbidden();
        $this->patchJson('/settings/bot-texts/draft', ['expected_revision' => 0, 'messages' => []])->assertForbidden();
        $this->postJson('/settings/bot-texts/publish', ['expected_revision' => 0])->assertForbidden();

        $inactive = User::factory()->create(['is_active' => false]);
        $this->actingAs($inactive)->getJson('/settings/bot-texts')->assertRedirect(route('login'));
        $this->actingAs($inactive)->patchJson('/settings/bot-texts/draft', ['expected_revision' => 0, 'messages' => []])
            ->assertRedirect(route('login'));
        $this->actingAs($inactive)->postJson('/settings/bot-texts/publish', ['expected_revision' => 0])
            ->assertRedirect(route('login'));

        $this->actingAs(User::factory()->unverified()->create())
            ->getJson('/settings/bot-texts')->assertForbidden();
        $this->withoutVite()->actingAs(User::factory()->create())
            ->get('/settings/bot-texts')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('bot-content/Edit')
            ->where('revision', 0)
            ->has('defaults.en.welcome_new')
            ->has('defaults.ru.conditions_info')
            ->has('defaults.ua.support_info'));
        $this->getJson('/api/v1/bot/configuration')->assertUnauthorized();
    }

    public function test_drafts_are_private_revision_checked_and_audited_until_published(): void
    {
        $admin = User::factory()->create();
        $peer = User::factory()->create();
        $draft = ['en' => ['welcome_new' => 'Hello {name}!'], 'ua' => ['support_info' => 'Допомога']];
        $this->actingAs($admin)->saveDraft(0, $draft);
        $this->configuration()->assertJsonMissingPath('data.bot_texts.en');
        $this->actingAs($peer)
            ->patchJson('/settings/bot-texts/draft', ['expected_revision' => 0, 'messages' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson('/settings/bot-texts/publish', ['expected_revision' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->publish(1);
        $this->configuration()->assertJsonPath('data.bot_texts', $draft)
            ->assertJsonMissingPath('data.bot_texts.ru')
            ->assertJsonMissingPath('data.revision')
            ->assertJsonMissingPath('data.draft');

        $save = AuditLog::query()->where('action', 'bot_texts.draft_saved')->sole();
        $publish = AuditLog::query()->where('action', 'bot_texts.published')->sole();
        $this->assertSame($admin->id, $save->actor_admin_id);
        $this->assertSame($peer->id, $publish->actor_admin_id);
        $this->assertSame($draft, $publish->new_values['messages']);
        $this->assertSame(2, $publish->new_values['revision']);
    }

    public function test_drafts_reject_unknown_keys_invalid_variables_and_oversized_rendered_messages(): void
    {
        $this->actingAs(User::factory()->create())->patchJson('/settings/bot-texts/draft', [
            'expected_revision' => 0,
            'messages' => [
                'uk' => ['welcome_new' => 'Wrong locale key'],
                'en' => ['booking_policy' => 'Wrong message key'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['messages', 'messages.en']);

        $this->patchJson('/settings/bot-texts/draft', [
            'expected_revision' => 0,
            'messages' => [
                'ru' => ['support_info' => '{name}', 'welcome_new' => 'Здравствуйте, {full_name}!'],
                'en' => ['conditions_info' => str_repeat('😀', 2049)],
                'ua' => ['welcome_back' => str_repeat('{name}', 18)],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'messages.ru.support_info', 'messages.ru.welcome_new', 'messages.en.conditions_info', 'messages.ua.welcome_back',
        ]);
        $this->assertDatabaseHas('bot_text_settings', ['id' => 1, 'revision' => 0]);
    }

    public function test_terms_version_tracks_published_conditions_and_existing_booking_keeps_its_version(): void
    {
        $this->actingAs(User::factory()->create());
        $customer = $this->syncCustomer();
        $base = (string) config('business.terms_version');
        $greeting = ['ru' => ['welcome_new' => 'Добро пожаловать, {name}!']];
        $terms = array_replace_recursive($greeting, ['en' => ['conditions_info' => 'Test-only rental conditions.']]);

        $this->acceptTerms($base, 'accept-original')->assertOk()->assertJsonPath('data.terms.current', true);
        $this->saveDraft(0, $greeting);
        $this->publish(1);
        $this->configuration()->assertJsonPath('data.terms_version', $base);

        $this->saveDraft(2, $terms);
        $this->configuration()->assertJsonPath('data.terms_version', $base)
            ->assertJsonMissingPath('data.bot_texts.en.conditions_info');
        $this->publish(3);
        $current = $this->configuration()->assertJsonPath('data.bot_texts.en.conditions_info', $terms['en']['conditions_info'])
            ->json('data.terms_version');
        $this->assertNotSame($base, $current);
        $this->assertSame(64, strlen($current));
        $this->assertSame($base, $customer->fresh()->terms_version);
        $this->getJson('/api/v1/bot/customers/me', $this->apiHeaders('100001'))
            ->assertJsonPath('data.terms.current', false);
        $this->acceptTerms($base, 'accept-stale')->assertConflict()->assertJsonPath('error.code', 'TERMS_VERSION_OUTDATED');

        $vehicle = $this->bookableVehicle();
        $payload = $this->bookingPayload($vehicle);
        $this->postJson('/api/v1/bot/bookings', $payload, $this->apiHeaders('100001', 'book-stale'))
            ->assertConflict()->assertJsonPath('error.details.current_terms_version', $current);
        $this->acceptTerms($current, 'accept-updated')->assertOk()->assertJsonPath('data.terms.current', true);
        $payload['terms_version'] = $current;
        $this->postJson('/api/v1/bot/bookings', $payload, $this->apiHeaders('100001', 'book-updated'))->assertCreated();
        $booking = Booking::query()->sole();
        $this->assertSame($current, $booking->terms_version);

        $this->saveDraft(4, array_replace_recursive($greeting, ['en' => ['conditions_info' => null]]));
        $this->publish(5);
        $this->configuration()->assertJsonPath('data.terms_version', $base)
            ->assertJsonPath('data.bot_texts', $greeting);
        $this->assertSame($current, $booking->fresh()->terms_version);
        $this->getJson('/api/v1/bot/customers/me', $this->apiHeaders('100001'))
            ->assertJsonPath('data.terms.current', false);
        $this->acceptTerms($base, 'accept-original-after-reset')
            ->assertOk()->assertJsonPath('data.terms.current', true);
        $this->assertSame($base, $customer->fresh()->terms_version);
    }

    /** @param array<string, array<string, string|null>> $messages */
    private function saveDraft(int $revision, array $messages): void
    {
        $this->patch('/settings/bot-texts/draft', ['expected_revision' => $revision, 'messages' => $messages])
            ->assertStatus(303);
    }

    private function publish(int $revision): void
    {
        $this->post('/settings/bot-texts/publish', ['expected_revision' => $revision])->assertStatus(303);
    }

    private function configuration(): TestResponse
    {
        return $this->getJson('/api/v1/bot/configuration', $this->apiHeaders())->assertOk();
    }

    private function acceptTerms(string $version, string $key): TestResponse
    {
        return $this->postJson('/api/v1/bot/customers/me/terms', [
            'terms_version' => $version,
            'accepted' => true,
        ], $this->apiHeaders('100001', $key));
    }
}
