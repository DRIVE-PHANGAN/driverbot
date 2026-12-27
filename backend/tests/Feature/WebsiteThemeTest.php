<?php

namespace Tests\Feature;

use App\Domain\Website\WebsiteTheme;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WebsiteThemePreset;
use App\Models\WebsiteThemeSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class WebsiteThemeTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'app.url' => 'http://localhost',
            'website.enabled' => true, 'website.url' => 'http://localhost', 'website.domain' => null,
            'website.demo' => false, 'website.indexable' => false, 'website.design' => 'v2',
            'website.accepting_requests' => true, 'website.policy_mode' => 'terms-only',
            'website.terms_version' => '2026-11-19', 'website.rental_terms_release' => '2026-11-19',
            'website.policies' => [],
            'security.csp.enabled' => true,
        ]);
        $this->seed();
        $this->owner = User::factory()->create();
    }

    /** @return array<string, string|int> */
    private function sunset(): array
    {
        return WebsiteTheme::PRESETS['Sunset'];
    }

    public function test_owner_saves_theme_and_every_visitor_gets_it(): void
    {
        $this->actingAs($this->owner)->get(route('website-design.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('website-design/Edit')->where('revision', 0)
                ->where('theme.accent', '#FF7A1A')->has('builtInPresets', count(WebsiteTheme::PRESETS))
                ->where('previewPages.home', 'http://localhost/en?design-preview=1'));

        $this->patch(route('website-design.update'), ['theme' => $this->sunset(), 'revision' => 0])
            ->assertRedirect(route('website-design.edit'));

        $setting = WebsiteThemeSetting::query()->findOrFail(WebsiteThemeSetting::ID);
        $this->assertSame(1, $setting->revision);
        $this->assertSame('#FF5E3A', $setting->theme['accent']);
        $this->assertTrue(AuditLog::query()->where('action', 'website_theme_updated')->where('actor_admin_id', $this->owner->id)->exists());

        auth()->logout();
        $this->get('/en')->assertOk()
            ->assertSee('--tp-orange:#FF5E3A', false)
            ->assertSee("--tp-font-display:'Oswald'", false)
            ->assertSee('https://fonts.bunny.net/css?family=oswald:700|rubik:400,500,600,700,800&amp;display=block', false)
            ->assertSee('<meta name="theme-color" content="#140B0D">', false);
    }

    public function test_heading_effects_are_printed_only_when_switched_on(): void
    {
        $this->get('/en')->assertOk()
            ->assertSee('<html lang="en" data-fx-scope="h1" data-card-hover="bright" data-anim-reveal data-anim-tilt data-anim-hero data-anim-mbar>', false)
            ->assertDontSee('--tp-fx-', false);

        $effects = [...WebsiteTheme::DEFAULTS, 'fxScope' => 'all', 'fxStroke' => 2, 'fxStrokeColor' => '#112233',
            'fxBevel' => 2, 'fxBevelColor' => '#7A2E00', 'fxShadow' => 'soft', 'fxShadowColor' => '#000000', 'fxShadowStrength' => 50,
            'fxPlate' => 'glass', 'fxPlateColor' => '#0A0E18', 'fxPlateOpacity' => 60, 'fxSpacing' => 5];
        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => $effects, 'revision' => 0])->assertSessionHasNoErrors();
        auth()->logout();

        $this->get('/en')->assertOk()
            ->assertSee('<html lang="en" data-fx-scope="all" data-fx-stroke data-fx-shadow data-fx-plate="glass" data-card-hover="bright" data-fx-spacing data-anim-reveal data-anim-tilt data-anim-hero data-anim-mbar>', false)
            ->assertSee('--tp-fx-stroke:2px #112233', false)
            ->assertSee('--tp-fx-shadow:-1px -1px 0 rgba(255,255,255,0.35),0 1px 0 #7A2E00,0 2px 0 #7A2E00,0 2px 14px rgba(0,0,0,0.65)', false)
            ->assertSee('--tp-fx-plate:rgba(10,14,24,0.6)', false)
            ->assertSee('--tp-fx-spacing:0.05em', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...$effects, 'fxShadow' => 'neon', 'fxBevel' => 21], 'revision' => 1])
            ->assertSessionHasErrors(['theme.fxShadow', 'theme.fxBevel']);
    }

    public function test_bevel_shadow_heading_footer_and_new_fonts_are_adjustable(): void
    {
        $this->get('/en')->assertOk()->assertDontSee('data-panel-fx', false)
            ->assertSee('--tp-h2-ratio:0.64;--tp-footer-scale:1', false);

        $theme = [...WebsiteTheme::DEFAULTS, 'cardBevel' => 4, 'panelShadow' => 50, 'h2Ratio' => 70, 'footerSize' => 120,
            'display' => 'Exo 2', 'body' => 'PT Sans'];
        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => $theme, 'revision' => 0])->assertSessionHasNoErrors();
        auth()->logout();

        $this->get('/en')->assertOk()
            ->assertSee('data-panel-fx', false)
            ->assertSee('--tp-panel-bevel:inset 0 4px 6px rgba(255,255,255,0.09), inset 0 -4px 6px rgba(0,0,0,0.31)', false)
            ->assertSee('--tp-panel-shadow:0 25px 50px rgba(0,0,0,0.5)', false)
            ->assertSee('--tp-h2-ratio:0.7;--tp-footer-scale:1.2', false)
            ->assertSee('family=exo-2:800|pt-sans:400,500,600,700,800', false);

        // Shadow 0 removes it; out-of-range values and unknown fonts are refused.
        $this->assertStringContainsString('--tp-panel-shadow:0 0 0 transparent', WebsiteTheme::css([...WebsiteTheme::DEFAULTS, 'panelShadow' => 0]));
        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...$theme,
            'cardBevel' => 21, 'panelShadow' => 151, 'h2Ratio' => 29, 'footerSize' => 201, 'display' => 'Comic Sans',
        ], 'revision' => 1])->assertSessionHasErrors(['theme.cardBevel', 'theme.panelShadow', 'theme.h2Ratio', 'theme.footerSize', 'theme.display']);
    }

    public function test_vehicle_cards_light_up_on_hover_as_chosen(): void
    {
        $this->get('/en')->assertOk()->assertSee('data-card-hover="bright"', false)
            ->assertSee('--tp-hover-bright:1.2;--tp-hover-contrast:1.1;--tp-hover-shine:rgba(255,255,255,0.2)', false);

        $this->assertStringContainsString('data-card-hover="shine"', WebsiteTheme::htmlAttributes([...WebsiteTheme::DEFAULTS, 'cardHover' => 'shine']));
        $this->assertStringNotContainsString('data-card-hover', WebsiteTheme::htmlAttributes([...WebsiteTheme::DEFAULTS, 'cardHover' => 'none']));
        $this->assertStringContainsString('--tp-hover-bright:1.4;--tp-hover-contrast:1.2', WebsiteTheme::css([...WebsiteTheme::DEFAULTS, 'cardHoverStrength' => 100]));

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS, 'cardHover' => 'spin', 'cardHoverStrength' => 101], 'revision' => 0])
            ->assertSessionHasErrors(['theme.cardHover', 'theme.cardHoverStrength']);
    }

    public function test_page_animations_are_switched_and_tuned_from_the_panel(): void
    {
        config(['website.contacts' => ['whatsapp' => 'https://wa.me/66000000000']]);

        // On by default: reveal, tilt with an orange glow, living hero, phone booking bar.
        $this->get('/en')->assertOk()
            ->assertSee('--tp-reveal-shift:28px;--tp-tilt-deg:6deg;--tp-tilt-glow:rgba(255,138,0,0.5);--tp-tilt-glow-soft:rgba(255,138,0,0.18);--tp-hero-zoom:1.1', false)
            ->assertSee('<i class="v2-w">Trusted</i> <i class="v2-w">by</i>', false)
            ->assertSee('data-v2-mbar', false)
            ->assertSee('href="http://localhost/en#dates" data-v2-mbar-book', false)
            ->assertSee('href="https://wa.me/66000000000" rel="noopener noreferrer"><svg', false);

        $off = [...WebsiteTheme::DEFAULTS, 'animReveal' => 'off', 'animTilt' => 'off', 'animHero' => 'off', 'animMobileBar' => 'off'];
        $this->assertStringNotContainsString('data-anim-', WebsiteTheme::htmlAttributes($off));
        $this->assertStringNotContainsString('--tp-tilt-', WebsiteTheme::css($off));

        $strong = [...WebsiteTheme::DEFAULTS, 'animRevealStrength' => 100, 'animTiltStrength' => 100, 'animTiltColor' => '#00ff88', 'animHeroStrength' => 0];
        $this->assertStringContainsString('--tp-reveal-shift:48px;--tp-tilt-deg:12deg;--tp-tilt-glow:rgba(0,255,136,0.8);--tp-tilt-glow-soft:rgba(0,255,136,0.35);--tp-hero-zoom:1', WebsiteTheme::css($strong));

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS,
            'animReveal' => 'yes', 'animTiltStrength' => 101, 'animTiltColor' => 'orange', 'animHeroStrength' => -1, 'animMobileBar' => 'maybe',
        ], 'revision' => 0])->assertSessionHasErrors(['theme.animReveal', 'theme.animTiltStrength', 'theme.animTiltColor', 'theme.animHeroStrength', 'theme.animMobileBar']);
    }

    public function test_vehicle_card_look_is_adjustable_and_defaults_to_the_original(): void
    {
        $this->get('/en')->assertOk()
            ->assertSee('--tp-card-border-scooter:var(--tp-line);--tp-card-border-car:var(--tp-orange)', false)
            ->assertSee('--tp-card-strip:rgba(6,7,9,0.45);--tp-card-strip-blur:8px', false)
            ->assertSee('--tp-card-box:rgba(20,22,26,0.35);--tp-card-chip:rgba(255,255,255,0.08)', false)
            ->assertSee('--tp-card-img-scale:1;--tp-card-img-height:1;--tp-card-title-scale:1', false)
            ->assertDontSee('data-fx-cards', false);

        $cards = [...WebsiteTheme::DEFAULTS, 'cardBorder' => 'custom', 'cardBorderColor' => '#00ff88',
            'cardStripOpacity' => 70, 'cardStripBlur' => 0, 'cardBoxOpacity' => 95, 'cardChipOpacity' => 20,
            'cardImageSize' => 125, 'cardImageHeight' => 80, 'cardTitleSize' => 110, 'cardTitleFx' => 'on', 'cardImageX' => -10];
        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => $cards, 'revision' => 0])->assertSessionHasNoErrors();
        $this->assertSame('#00FF88', WebsiteThemeSetting::query()->findOrFail(WebsiteThemeSetting::ID)->theme['cardBorderColor']);
        auth()->logout();

        $this->get('/en/scooters')->assertOk()
            ->assertSee('--tp-card-border-scooter:#00FF88;--tp-card-border-car:#00FF88', false)
            ->assertSee('--tp-card-strip:rgba(6,7,9,0.7);--tp-card-strip-blur:0px', false)
            ->assertSee('--tp-card-box:rgba(20,22,26,0.95);--tp-card-chip:rgba(255,255,255,0.2)', false)
            ->assertSee('--tp-card-img-scale:1.25;--tp-card-img-height:0.8;--tp-card-title-scale:1.1;--tp-card-img-x:-10%;--tp-card-img-fill:1.2', false)
            ->assertSee('data-fx-cards', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...$cards,
            'cardBorder' => 'dotted', 'cardBorderColor' => 'red;}', 'cardStripOpacity' => 101, 'cardStripBlur' => -1, 'cardChipOpacity' => 101,
            'cardImageSize' => 201, 'cardImageHeight' => 49, 'cardTitleSize' => 'big', 'cardTitleFx' => 'yes', 'cardImageX' => 41,
        ], 'revision' => 1])->assertSessionHasErrors(['theme.cardBorder', 'theme.cardBorderColor', 'theme.cardStripOpacity', 'theme.cardStripBlur', 'theme.cardChipOpacity',
            'theme.cardImageSize', 'theme.cardImageHeight', 'theme.cardTitleSize', 'theme.cardTitleFx', 'theme.cardImageX']);

        // A theme saved before these settings existed keeps the original card look.
        $old = array_diff_key(WebsiteTheme::DEFAULTS, array_flip(['cardBorder', 'cardBorderColor', 'cardStripOpacity', 'cardStripBlur', 'cardBoxOpacity', 'cardChipOpacity',
            'cardImageSize', 'cardImageHeight', 'cardTitleSize', 'cardTitleFx']));
        $this->assertStringNotContainsString('data-fx-cards', WebsiteTheme::htmlAttributes($old));
        $this->assertSame(WebsiteTheme::cards(WebsiteTheme::DEFAULTS), WebsiteTheme::cards($old));
    }

    public function test_top_bar_opacity_and_blur_follow_the_theme(): void
    {
        // The designed default is a nearly solid bar, so page text no longer shows through it.
        $this->get('/en')->assertOk()->assertSee('--tp-hdr-alpha:85%;--tp-hdr-blur:16px', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS,
            'headerOpacity' => 40, 'headerBlur' => 4], 'revision' => 0])->assertSessionHasNoErrors();
        auth()->logout();
        $this->get('/en')->assertOk()->assertSee('--tp-hdr-alpha:40%;--tp-hdr-blur:4px', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS,
            'headerOpacity' => 101, 'headerBlur' => '10px;}'], 'revision' => 1])->assertSessionHasErrors(['theme.headerOpacity', 'theme.headerBlur']);

        // A theme saved before this setting existed gets the default bar.
        $old = array_diff_key(WebsiteTheme::DEFAULTS, array_flip(['headerOpacity', 'headerBlur']));
        $this->assertSame(WebsiteTheme::cards(WebsiteTheme::DEFAULTS), WebsiteTheme::cards($old));
    }

    public function test_calendar_and_glass_settings_follow_the_theme(): void
    {
        $this->get('/en')->assertOk()->assertSee('--tp-cal-day-radius:10px;--tp-cal-busy:repeating-linear-gradient(135deg,rgba(255,93,108,0.22) 0 3px,rgba(255,93,108,0.06) 3px 8px);--tp-glass-radius:24px;--tp-glass-blur:22px;--tp-glass-glow:0.6;--tp-number-glow:0.5', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS,
            'calDayRadius' => 0, 'calBusy' => 'solid', 'glassRadius' => 40, 'glassBlur' => 0, 'glassGlow' => 100, 'numberGlow' => 0], 'revision' => 0])->assertSessionHasNoErrors();
        auth()->logout();
        $this->get('/en')->assertOk()->assertSee('--tp-cal-day-radius:0px;--tp-cal-busy:rgba(255,93,108,0.2);--tp-glass-radius:40px;--tp-glass-blur:0px;--tp-glass-glow:1;--tp-number-glow:0', false);

        $this->actingAs($this->owner)->patch(route('website-design.update'), ['theme' => [...WebsiteTheme::DEFAULTS,
            'calBusy' => 'url(x)', 'calDayRadius' => 23], 'revision' => 1])->assertSessionHasErrors(['theme.calBusy', 'theme.calDayRadius']);

        // A theme saved before these settings existed gets the designed calendar.
        $old = array_diff_key(WebsiteTheme::DEFAULTS, array_flip(['calDayRadius', 'calBusy', 'glassRadius', 'glassBlur', 'glassGlow', 'numberGlow']));
        $this->assertSame(WebsiteTheme::calendar(WebsiteTheme::DEFAULTS), WebsiteTheme::calendar($old));
    }

    public function test_stale_revision_and_bad_values_are_rejected(): void
    {
        $this->actingAs($this->owner);
        $this->patch(route('website-design.update'), ['theme' => $this->sunset(), 'revision' => 5])->assertSessionHasErrors('revision');

        $bad = [...$this->sunset(), 'accent' => 'red;}body{display:none', 'display' => 'Comic Sans', 'radius' => 99];
        $this->patch(route('website-design.update'), ['theme' => $bad, 'revision' => 0])
            ->assertSessionHasErrors(['theme.accent', 'theme.display', 'theme.radius']);
        $this->patch(route('website-design.update'), ['theme' => [...$this->sunset(), 'extra' => 'x'], 'revision' => 0])
            ->assertSessionHasErrors('theme');

        $this->assertSame(0, WebsiteThemeSetting::query()->findOrFail(WebsiteThemeSetting::ID)->revision);
    }

    public function test_stored_junk_never_reaches_the_page(): void
    {
        WebsiteThemeSetting::query()->whereKey(WebsiteThemeSetting::ID)->update(['theme' => json_encode(['accent' => '#12345</style><script>', 'body' => 'Evil', 'h1' => 500])]);

        $this->get('/en')->assertOk()
            ->assertDontSee('</style><script>', false)
            ->assertSee('--tp-orange:#FF7A1A', false)
            ->assertSee('--tp-h1-size:140px', false);
    }

    public function test_presets_are_saved_and_deleted_by_the_owner(): void
    {
        $this->actingAs($this->owner);
        $this->post(route('website-design.presets.store'), ['name' => '  New   Year ', 'theme' => $this->sunset()])->assertRedirect();

        $preset = WebsiteThemePreset::query()->sole();
        $this->assertSame('New Year', $preset->name);
        $this->get(route('website-design.edit'))->assertInertia(fn ($page) => $page->where('presets.0.name', 'New Year')->where('presets.0.theme.display', 'Oswald'));

        $this->delete(route('website-design.presets.destroy', $preset))->assertRedirect();
        $this->assertSame(0, WebsiteThemePreset::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'website_theme_preset_deleted')->exists());
    }

    public function test_second_admin_cannot_open_or_change_the_design(): void
    {
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->actingAs($reviewer);

        $this->get(route('website-design.edit'))->assertForbidden();
        $this->patch(route('website-design.update'), ['theme' => $this->sunset(), 'revision' => 0])->assertForbidden();
        $this->post(route('website-design.presets.store'), ['name' => 'X', 'theme' => $this->sunset()])->assertForbidden();
        $this->assertSame(0, WebsiteThemeSetting::query()->findOrFail(WebsiteThemeSetting::ID)->revision);
    }

    public function test_only_preview_requests_may_be_framed_by_the_admin(): void
    {
        config(['app.url' => 'https://admin.example.test', 'website.url' => 'https://rent.example.test']);

        $normal = $this->get('/en');
        $normal->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->assertStringContainsString("frame-ancestors 'self';", (string) $normal->headers->get('Content-Security-Policy'));
        $normal->assertDontSee('data-design-preview-origin', false);

        $preview = $this->get('/en/policies/terms?design-preview=1');
        $preview->assertOk()->assertHeaderMissing('X-Frame-Options')
            ->assertSee('data-design-preview-origin="https://admin.example.test"', false);
        $this->assertStringContainsString("frame-ancestors 'self' https://admin.example.test;", (string) $preview->headers->get('Content-Security-Policy'));

        // Forms and accounts are never framed, even with the flag.
        $this->get('/en/account/login?design-preview=1')->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        // The classic design has no live preview at all.
        config(['website.design' => 'classic']);
        $this->get('/en?design-preview=1')->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_admin_page_may_frame_the_public_site(): void
    {
        config(['website.url' => 'https://rent.example.test']);

        $csp = (string) $this->actingAs($this->owner)->get(route('website-design.edit'))->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("frame-src 'self' https://rent.example.test", $csp);
    }
}
