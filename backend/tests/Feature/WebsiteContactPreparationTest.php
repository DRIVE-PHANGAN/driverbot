<?php

namespace Tests\Feature;

use App\Domain\Website\Content\WebsiteDocumentService;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebsiteContactPreparationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Queue::fake();
        config(['website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.preview.enabled' => false, 'website.cms.enabled' => false, 'customer_auth.enabled' => false,
            'business.manager_telegram' => '@synthetic_support', 'website.verified_reviews' => null]);
    }

    public function test_json_prepares_utf8_draft_for_exact_manager_without_redirect_sending_or_database_writes(): void
    {
        $before = $this->counts();
        $response = $this->postJson('/ru/policies/contact/prepare', ['name' => 'Тестовый гость', 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-12',
            'message' => 'Есть вопрос об аренде & возврате?', 'recipient' => 'wrong_recipient', 'redirect_url' => 'https://attacker.invalid'])->assertOk()
            ->assertJsonPath('data.draft.requires_user_send', true)->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $draft = $response->json('data.draft');
        $this->assertSame('t.me', parse_url($draft['telegram_url'], PHP_URL_HOST));
        $this->assertSame('/synthetic_support', parse_url($draft['telegram_url'], PHP_URL_PATH));
        parse_str(parse_url($draft['telegram_url'], PHP_URL_QUERY), $query);
        $this->assertSame(['text' => $draft['text']], $query);
        $this->assertStringContainsString('Тестовый гость', $query['text']);
        $this->assertStringNotContainsString('wrong_recipient', $draft['telegram_url']);
        $this->assertFalse($response->headers->has('Location'));
        $this->assertSame($before, $this->counts());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_missing_manager_keeps_draft_and_entered_fields_without_a_fabricated_url(): void
    {
        config(['business.manager_telegram' => null, 'website.contacts.telegram' => 'https://t.me/legacy_wrong_contact']);
        $this->postJson('/en/policies/contact/prepare', ['name' => 'Synthetic guest', 'message' => 'Please confirm a question.'])->assertOk()
            ->assertJsonPath('data.draft.telegram_url', null)->assertJsonPath('data.draft.requires_user_send', true)
            ->assertJsonPath('data.fields.message', 'Please confirm a question.')->assertJsonMissingPath('success')->assertDontSee('legacy_wrong_contact');
    }

    public function test_published_contact_content_is_preserved_and_does_not_hide_a_prepared_draft(): void
    {
        config(['website.cms.enabled' => true]);
        $service = app(WebsiteDocumentService::class);
        $admin = User::factory()->create();
        $service->savePageDraft($admin, 'contact', ['title' => ['en' => 'Synthetic published contact'], 'blocks' => [[
            'id' => (string) Str::uuid(), 'type' => 'text_image', 'props' => ['heading' => ['en' => 'Retained contact content'], 'body' => ['en' => 'Existing operator content.'], 'image_ref' => null],
        ]]], 0);
        $service->publishPage($admin, 'contact', 1);
        $before = DB::table('website_pages')->where('key', 'contact')->first();
        $this->post('/en/policies/contact/prepare', ['name' => 'Synthetic visitor', 'message' => 'Keep this prepared text.'])->assertOk()
            ->assertSee('Retained contact content')->assertSee('Keep this prepared text.')->assertSee('https://t.me/synthetic_support?text=', false);
        $this->assertEquals($before, DB::table('website_pages')->where('key', 'contact')->first());
    }

    public function test_normal_ssr_post_preserves_escaped_text_get_canonical_and_private_language_links(): void
    {
        $message = '<script>alert("synthetic")</script>';
        $this->post('/en/policies/contact/prepare', ['name' => 'Synthetic visitor', 'message' => $message])->assertOk()
            ->assertViewIs('website.policy')->assertViewHas('contactForm', fn ($form) => $form['fields']['message'] === $message && $form['draft']['requires_user_send'])
            ->assertViewHas('seo', fn ($seo) => $seo['canonical'] === 'https://rent.example.invalid/en/policies/contact' && $seo['robots'] === 'noindex, nofollow' && $seo['hreflang'] === [])
            ->assertViewHas('languages', fn ($rows) => count($rows) === 3 && str_ends_with($rows[1]['url'], '/ru/policies/contact'))
            ->assertSee(e($message), false)->assertDontSee($message, false)->assertDontSee('data-website-analytics', false);
    }

    public function test_validation_returns_to_contact_with_private_restored_fields_and_no_analytics(): void
    {
        $this->app->instance('env', 'production');
        config(['website.indexable' => true, 'website.demo' => false, 'website.block_outbound' => false,
            'website_analytics.enabled' => true, 'website_analytics.stream_reviewed' => true, 'website_analytics.measurement_id' => 'G-TEST1234']);
        $this->get('https://rent.example.invalid/en/policies/contact')->assertOk()->assertDontSee('data-website-analytics', false);
        $this->withSession(['_token' => 'synthetic-csrf-proof'])->from('https://attacker.invalid')->post('https://rent.example.invalid/en/policies/contact/prepare',
            ['_token' => 'synthetic-csrf-proof', 'name' => 'Private synthetic visitor', 'message' => ''])
            ->assertRedirect('https://rent.example.invalid/en/policies/contact')->assertSessionHasErrors('message')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->get('https://rent.example.invalid/en/policies/contact')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertViewHas('seo', fn ($seo) => $seo['robots'] === 'noindex, nofollow' && $seo['hreflang'] === [])
            ->assertDontSee('data-website-analytics', false)->assertSee('Private synthetic visitor');
        Http::assertNothingSent();
    }

    #[DataProvider('invalidFields')]
    public function test_contact_validation_rejects_invalid_or_unbounded_fields(array $overrides, string $field): void
    {
        $this->postJson('/en/policies/contact/prepare', array_replace(['name' => 'Test visitor', 'message' => 'Question'], $overrides))->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFields(): iterable
    {
        yield 'missing name' => [['name' => ''], 'name'];
        yield 'long name' => [['name' => str_repeat('a', 121)], 'name'];
        yield 'injected name line' => [['name' => "Guest\nMessage: other"], 'name'];
        yield 'missing message' => [['message' => ''], 'message'];
        yield 'long message' => [['message' => str_repeat('я', 2001)], 'message'];
        yield 'control character' => [['message' => "question\0body"], 'message'];
        yield 'invalid date' => [['starts_on' => '2026-02-30'], 'starts_on'];
        yield 'backwards period' => [['starts_on' => '2026-12-12', 'ends_on' => '2026-12-10'], 'ends_on'];
    }

    public function test_independently_optional_dates_are_not_forced_through_booking_admission_rules(): void
    {
        foreach ([['starts_on' => '2020-01-01'], ['ends_on' => '2020-01-01'], ['starts_on' => '2026-12-10', 'ends_on' => '2026-12-10']] as $dates) {
            $this->postJson('/en/policies/contact/prepare', ['name' => 'Guest', 'message' => 'A question about these dates.', ...$dates])->assertOk();
        }
    }

    public function test_malformed_utf8_is_rejected_without_echoing_or_logging_it(): void
    {
        $this->post('/en/policies/contact/prepare', ['name' => "\xC3\x28", 'message' => 'Question'], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_real_csrf_and_rate_limits_remain_enforced(): void
    {
        app()->bind(PreventRequestForgery::class, fn () => new class(app(), app('encrypter')) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $payload = ['name' => 'Guest', 'message' => 'Question'];
        $this->postJson('/en/policies/contact/prepare', $payload)->assertStatus(419)->assertHeader('Cache-Control', 'no-store, private');
        $this->withSession(['_token' => 'synthetic-csrf-proof'])->postJson('/en/policies/contact/prepare', $payload, ['X-CSRF-TOKEN' => 'synthetic-csrf-proof'])->assertOk();
    }

    public function test_prepare_is_post_only_and_rate_limited_without_persisting_repeated_drafts(): void
    {
        $this->get('/en/policies/contact/prepare')->assertMethodNotAllowed();
        $before = $this->counts();
        for ($index = 0; $index < 8; $index++) {
            $this->postJson('/en/policies/contact/prepare', ['name' => 'Guest', 'message' => 'Question'])->assertOk();
        }
        $this->postJson('/en/policies/contact/prepare', ['name' => 'Guest', 'message' => 'Question'])->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($before, $this->counts());
    }

    private function counts(): array
    {
        return array_map(fn (string $table): int => DB::table($table)->count(), ['bookings', 'customers', 'website_booking_requests', 'notification_outbox', 'audit_logs']);
    }
}
