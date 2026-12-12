<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebsiteDesignV2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'website.enabled' => true, 'website.url' => 'https://rent.example.invalid', 'website.domain' => null,
            'website.demo' => false, 'website.indexable' => false,
            'website.accepting_requests' => true, 'website.policy_mode' => 'terms-only',
            'website.terms_version' => '2026-11-19', 'website.rental_terms_release' => '2026-11-19',
            'website.policies' => [],
        ]);
        $this->seed();
    }

    public function test_new_design_is_the_default_and_classic_is_one_setting_away(): void
    {
        $designFor = function (?string $value): string {
            $previous = getenv('WEBSITE_DESIGN');
            putenv($value === null ? 'WEBSITE_DESIGN' : "WEBSITE_DESIGN=$value");
            $_ENV['WEBSITE_DESIGN'] = $_SERVER['WEBSITE_DESIGN'] = $value;
            if ($value === null) {
                unset($_ENV['WEBSITE_DESIGN'], $_SERVER['WEBSITE_DESIGN']);
            }
            try {
                return (require base_path('config/website.php'))['design'];
            } finally {
                putenv($previous === false ? 'WEBSITE_DESIGN' : "WEBSITE_DESIGN=$previous");
                $_ENV['WEBSITE_DESIGN'] = $_SERVER['WEBSITE_DESIGN'] = $previous === false ? null : $previous;
            }
        };

        $this->assertSame('v2', $designFor(null));
        $this->assertSame('v2', $designFor('v2'));
        $this->assertSame('classic', $designFor('classic'));
    }

    public function test_classic_design_still_renders_when_chosen(): void
    {
        // phpunit.xml pins WEBSITE_DESIGN=classic so the older tests keep checking the previous look.
        $this->assertSame('classic', config('website.design'));

        $this->get('/en')->assertOk()
            ->assertDontSee('data-design="v2"', false)
            ->assertDontSee('v2-hdr', false);
    }

    public function test_new_design_renders_home_terms_and_contact_in_every_language(): void
    {
        config(['website.design' => 'v2']);

        foreach (['en', 'ru', 'uk'] as $locale) {
            $this->get('/'.$locale)->assertOk()
                ->assertSee('data-design="v2"', false)
                ->assertSee('v2-hero', false)
                ->assertSee('data-v2-rides', false)
                ->assertSee(trans('website_v2.h1a', [], $locale));

            $terms = $this->get('/'.$locale.'/policies/terms')->assertOk()
                ->assertSee('v2-terms-doc', false)
                ->assertSee(trans('website_v2.terms_title_a', [], $locale));
            // The approved legal document is included unchanged: all seven sections are there.
            $this->assertSame(7, substr_count($terms->getContent(), '<details class="contact-optional-disclosure"'));

            $this->get('/'.$locale.'/policies/contact')->assertOk()
                ->assertSee('v2-contact', false)
                ->assertSee('data-builder', false)
                ->assertSee('@KohPhanganDrive');
        }
    }

    public function test_other_pages_keep_their_content_inside_the_new_frame(): void
    {
        config(['website.design' => 'v2']);

        $this->get('/en/scooters')->assertOk()
            ->assertSee('data-design="v2"', false)
            ->assertSee('catalog-hero', false);
        $this->get('/en/island-guide')->assertOk()->assertSee('v2-ftr', false);
    }

    public function test_translations_have_the_same_keys_in_every_language(): void
    {
        $english = array_keys(require lang_path('en/website_v2.php'));
        sort($english);

        foreach (['ru', 'uk'] as $locale) {
            $keys = array_keys(require lang_path($locale.'/website_v2.php'));
            sort($keys);
            $this->assertSame($english, $keys, $locale);
        }
    }
}
