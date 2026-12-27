<?php

namespace App\Domain\Website;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\User;
use App\Models\WebsiteThemePreset;
use App\Models\WebsiteThemeSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The public v2 design's colours, fonts and sizes. Every value is checked here, so the
 * saved theme can be printed into the page as CSS variables without escaping concerns.
 */
class WebsiteTheme
{
    public const CACHE_KEY = 'website.theme.v1';

    /** @var array<string, string> theme key => CSS variable */
    public const COLORS = [
        'bg' => '--tp-bg', 'band' => '--tp-band', 'card' => '--tp-card',
        'text' => '--tp-text', 'soft' => '--tp-soft', 'muted' => '--tp-muted',
        'accent' => '--tp-orange', 'accentHi' => '--tp-orange-hi', 'onAccent' => '--tp-on-accent',
    ];

    /** @var array<string, int> heading font => weight it is drawn with */
    public const DISPLAY_FONTS = [
        'Anton' => 400, 'Oswald' => 700, 'Russo One' => 400, 'Unbounded' => 800,
        'Montserrat' => 800, 'Rubik' => 800, 'Playfair Display' => 800, 'Manrope' => 800,
        // All of these also have Cyrillic letters for the Russian and Ukrainian pages.
        'Exo 2' => 800, 'Roboto Condensed' => 800, 'Rubik Mono One' => 400, 'Yanone Kaffeesatz' => 700,
        'Comfortaa' => 700, 'Play' => 700, 'Lobster' => 400, 'Pacifico' => 400,
    ];

    public const BODY_FONTS = ['Manrope', 'Inter', 'Montserrat', 'Rubik', 'Nunito Sans', 'Golos Text', 'Onest', 'Roboto',
        'Open Sans', 'PT Sans', 'Fira Sans', 'Exo 2', 'IBM Plex Sans', 'Noto Sans', 'Ubuntu', 'Comfortaa'];

    public const RADIUS = [0, 48];

    public const H1 = [32, 140];

    /** Heading effect colours (not page colours, so they get no --tp-* variable of their own). */
    public const FX_COLORS = ['fxStrokeColor', 'fxShadowColor', 'fxBevelColor', 'fxPlateColor', 'cardBorderColor', 'animTiltColor'];

    /** @var array<string, list<string>> heading effect / vehicle card choice => allowed values */
    public const FX_CHOICES = [
        'fxScope' => ['h1', 'all'],
        'fxShadow' => ['auto', 'none', 'soft', 'hard', 'long', 'glow'],
        'fxPlate' => ['none', 'solid', 'glass'],
        'cardBorder' => ['auto', 'accent', 'line', 'custom', 'none'],
        'cardTitleFx' => ['off', 'on'],
        'cardHover' => ['none', 'bright', 'shine'],
        // Page animations: scroll reveal, card tilt, living hero, phone booking bar.
        'animReveal' => ['off', 'on'],
        'animTilt' => ['off', 'on'],
        'animHero' => ['off', 'on'],
        'animMobileBar' => ['off', 'on'],
        // Availability calendar: how booked days are drawn.
        'calBusy' => ['hatch', 'solid', 'outline'],
    ];

    /** @var array<string, array{int, int}> whole-number settings => [min, max] */
    public const RANGES = [
        'radius' => self::RADIUS, 'h1' => self::H1,
        'fxStroke' => [0, 12], 'fxShadowStrength' => [0, 100], 'fxBevel' => [0, 20],
        'fxPlateOpacity' => [0, 100], 'fxSpacing' => [-10, 40],
        'cardStripOpacity' => [0, 100], 'cardStripBlur' => [0, 30], 'cardBoxOpacity' => [0, 100], 'cardChipOpacity' => [0, 100],
        'cardImageSize' => [50, 200], 'cardImageHeight' => [50, 200], 'cardTitleSize' => [50, 250], 'cardImageX' => [-40, 40], 'cardHoverStrength' => [0, 100],
        'cardBevel' => [0, 20], 'panelShadow' => [0, 150], 'h2Ratio' => [30, 100], 'footerSize' => [70, 200],
        'animRevealStrength' => [0, 100], 'animTiltStrength' => [0, 100], 'animHeroStrength' => [0, 100],
        'headerOpacity' => [0, 100], 'headerBlur' => [0, 30],
        'calDayRadius' => [0, 22], 'glassRadius' => [0, 40], 'glassBlur' => [0, 40], 'glassGlow' => [0, 100], 'numberGlow' => [0, 100],
    ];

    public const DEFAULTS = [
        'bg' => '#0A0E18', 'band' => '#0D1220', 'card' => '#121828',
        'text' => '#F4F1EA', 'soft' => '#D9DCE6', 'muted' => '#A9B0C2',
        'accent' => '#FF7A1A', 'accentHi' => '#FF9440', 'onAccent' => '#1A0C00',
        'display' => 'Anton', 'body' => 'Manrope', 'radius' => 20, 'h1' => 76,
        'fxScope' => 'h1', 'fxStroke' => 0, 'fxStrokeColor' => '#0A0E18',
        'fxShadow' => 'auto', 'fxShadowColor' => '#000000', 'fxShadowStrength' => 60,
        'fxBevel' => 0, 'fxBevelColor' => '#7A2E00',
        'fxPlate' => 'none', 'fxPlateColor' => '#0A0E18', 'fxPlateOpacity' => 60,
        'fxSpacing' => 0,
        'cardBorder' => 'auto', 'cardBorderColor' => '#FF7A1A',
        'cardStripOpacity' => 45, 'cardStripBlur' => 8, 'cardBoxOpacity' => 35, 'cardChipOpacity' => 8,
        'cardTitleFx' => 'off', 'cardImageSize' => 100, 'cardImageHeight' => 100, 'cardTitleSize' => 100, 'cardImageX' => 0, 'cardHover' => 'bright', 'cardHoverStrength' => 50,
        'cardBevel' => 0, 'panelShadow' => 35, 'h2Ratio' => 64, 'footerSize' => 100,
        'animReveal' => 'on', 'animRevealStrength' => 50, 'animTilt' => 'on', 'animTiltStrength' => 50, 'animTiltColor' => '#FF8A00',
        'animHero' => 'on', 'animHeroStrength' => 50, 'animMobileBar' => 'on',
        'headerOpacity' => 85, 'headerBlur' => 16,
        'calDayRadius' => 10, 'calBusy' => 'hatch', 'glassRadius' => 24, 'glassBlur' => 22, 'glassGlow' => 60, 'numberGlow' => 50,
    ];

    /** Built-in starting points shown in the admin panel. */
    public const PRESETS = [
        'Drive Phangan' => self::DEFAULTS,
        'Sunset' => [...self::DEFAULTS, 'bg' => '#140B0D', 'band' => '#1C1013', 'card' => '#25151B', 'text' => '#FFF3EA', 'soft' => '#F1DBD1', 'muted' => '#C7A69B', 'accent' => '#FF5E3A', 'accentHi' => '#FF8060', 'onAccent' => '#1F0500', 'display' => 'Oswald', 'body' => 'Rubik', 'radius' => 16, 'h1' => 76],
        'Ocean' => [...self::DEFAULTS, 'bg' => '#06121A', 'band' => '#0A1A24', 'card' => '#0F2330', 'text' => '#EAF6FA', 'soft' => '#CFE6EE', 'muted' => '#8FB0BE', 'accent' => '#22CDBF', 'accentHi' => '#5EE0D5', 'onAccent' => '#00201D', 'display' => 'Unbounded', 'body' => 'Inter', 'radius' => 24, 'h1' => 64],
        'Jungle' => [...self::DEFAULTS, 'bg' => '#0A120C', 'band' => '#0F1A12', 'card' => '#142319', 'text' => '#F0F5EC', 'soft' => '#D6E3D0', 'muted' => '#9DB297', 'accent' => '#F2B33D', 'accentHi' => '#F7C766', 'onAccent' => '#1E1400', 'display' => 'Russo One', 'body' => 'Golos Text', 'radius' => 14, 'h1' => 68],
        'Light' => [...self::DEFAULTS, 'bg' => '#F7F4EE', 'band' => '#EEE8DE', 'card' => '#FFFFFF', 'text' => '#15171D', 'soft' => '#30343E', 'muted' => '#666B78', 'accent' => '#EE6A0E', 'accentHi' => '#FF8A33', 'onAccent' => '#FFFFFF', 'display' => 'Anton', 'body' => 'Manrope', 'radius' => 20, 'h1' => 72],
        'Minimal' => [...self::DEFAULTS, 'bg' => '#0E0F11', 'band' => '#141518', 'card' => '#1A1C20', 'text' => '#F2F2F2', 'soft' => '#D4D4D6', 'muted' => '#9A9BA0', 'accent' => '#FF7A1A', 'accentHi' => '#FF9440', 'onAccent' => '#1A0C00', 'display' => 'Montserrat', 'body' => 'Inter', 'radius' => 10, 'h1' => 60],
    ];

    public const PRESET_LIMIT = 50;

    public function __construct(
        private readonly AdminAuditService $audit,
        private readonly AdminCapabilityAuthorizer $authorizer,
    ) {}

    /**
     * Validation rules for a full theme sent by the admin panel.
     *
     * @return array<string, list<string>>
     */
    public static function rules(string $prefix = 'theme'): array
    {
        $rules = [$prefix => ['required', 'array:'.implode(',', array_keys(self::DEFAULTS))]];
        foreach ([...array_keys(self::COLORS), ...self::FX_COLORS] as $key) {
            $rules["$prefix.$key"] = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        $rules["$prefix.display"] = ['required', 'string', 'in:'.implode(',', array_keys(self::DISPLAY_FONTS))];
        $rules["$prefix.body"] = ['required', 'string', 'in:'.implode(',', self::BODY_FONTS)];
        foreach (self::FX_CHOICES as $key => $choices) {
            $rules["$prefix.$key"] = ['required', 'string', 'in:'.implode(',', $choices)];
        }
        foreach (self::RANGES as $key => [$min, $max]) {
            $rules["$prefix.$key"] = ['required', 'integer', "between:$min,$max"];
        }

        return $rules;
    }

    /**
     * Keep only known, well-formed values; anything else falls back to the default.
     *
     * @param  array<mixed>  $theme
     * @return array<string, string|int>
     */
    public static function normalize(array $theme): array
    {
        $clean = self::DEFAULTS;
        foreach ([...array_keys(self::COLORS), ...self::FX_COLORS] as $key) {
            if (is_string($theme[$key] ?? null) && preg_match('/\A#[0-9a-fA-F]{6}\z/', $theme[$key]) === 1) {
                $clean[$key] = strtoupper($theme[$key]);
            }
        }
        if (is_string($theme['display'] ?? null) && array_key_exists($theme['display'], self::DISPLAY_FONTS)) {
            $clean['display'] = $theme['display'];
        }
        if (is_string($theme['body'] ?? null) && in_array($theme['body'], self::BODY_FONTS, true)) {
            $clean['body'] = $theme['body'];
        }
        foreach (self::FX_CHOICES as $key => $choices) {
            if (is_string($theme[$key] ?? null) && in_array($theme[$key], $choices, true)) {
                $clean[$key] = $theme[$key];
            }
        }
        foreach (self::RANGES as $key => [$min, $max]) {
            if (is_int($theme[$key] ?? null)) {
                $clean[$key] = max($min, min($max, $theme[$key]));
            }
        }

        return $clean;
    }

    /** @return array<string, string|int> */
    public function current(): array
    {
        try {
            return Cache::rememberForever(self::CACHE_KEY, function (): array {
                $setting = WebsiteThemeSetting::query()->find(WebsiteThemeSetting::ID);

                return self::normalize($setting === null ? [] : $setting->theme);
            });
        } catch (QueryException) {
            // Before the migration has run the site keeps its built-in look.
            return self::DEFAULTS;
        }
    }

    /** @return array{theme: array<string, string|int>, revision: int, presets: array<int, array{id: int, name: string, theme: array<string, string|int>}>} */
    public function configuration(): array
    {
        $setting = WebsiteThemeSetting::query()->findOrFail(WebsiteThemeSetting::ID);

        return [
            'theme' => self::normalize($setting->theme),
            'revision' => $setting->revision,
            'presets' => WebsiteThemePreset::query()->orderBy('id')->get()
                ->map(fn (WebsiteThemePreset $preset): array => ['id' => (int) $preset->id, 'name' => $preset->name, 'theme' => self::normalize($preset->theme)])
                ->values()->all(),
        ];
    }

    /** @param array<string, mixed> $theme */
    public function update(User $admin, array $theme, int $revision, ?string $requestId): void
    {
        DB::transaction(function () use ($admin, $theme, $revision, $requestId): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            $setting = WebsiteThemeSetting::query()->lockForUpdate()->findOrFail(WebsiteThemeSetting::ID);
            if ($setting->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'The website design was changed elsewhere. Reload the page before saving.']);
            }
            $previous = self::normalize($setting->theme);
            $next = self::normalize($theme);
            if ($next === $previous) {
                return;
            }
            $setting->theme = $next;
            $setting->revision = $revision + 1;
            $setting->save();
            $this->audit->record($admin, $setting, 'website_theme_updated',
                ['theme' => $previous, 'revision' => $revision], ['theme' => $next, 'revision' => $setting->revision], $requestId);
        }, 3);
        Cache::forget(self::CACHE_KEY);
    }

    /** @param array<string, mixed> $theme */
    public function storePreset(User $admin, string $name, array $theme, ?string $requestId): void
    {
        DB::transaction(function () use ($admin, $name, $theme, $requestId): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            if (WebsiteThemePreset::query()->lockForUpdate()->count() >= self::PRESET_LIMIT) {
                throw ValidationException::withMessages(['name' => 'There are already '.self::PRESET_LIMIT.' presets. Delete one first.']);
            }
            $preset = WebsiteThemePreset::query()->create(['name' => $name, 'theme' => self::normalize($theme), 'created_by_admin_id' => $admin->id]);
            $this->audit->record($admin, $preset, 'website_theme_preset_created', null, ['name' => $name, 'theme' => $preset->theme], $requestId);
        }, 3);
    }

    public function deletePreset(User $admin, WebsiteThemePreset $preset, ?string $requestId): void
    {
        DB::transaction(function () use ($admin, $preset, $requestId): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            $this->audit->record($admin, $preset, 'website_theme_preset_deleted', ['name' => $preset->name, 'theme' => $preset->theme], null, $requestId);
            $preset->delete();
        }, 3);
    }

    /**
     * CSS variables for the theme. Values come only from normalize(), so they are safe to print.
     *
     * @param  array<string, string|int>  $theme
     */
    public static function css(array $theme): string
    {
        $theme = self::normalize($theme);
        $vars = [];
        foreach (self::COLORS as $key => $variable) {
            $vars[] = "$variable:{$theme[$key]}";
        }
        $display = (string) $theme['display'];
        $body = (string) $theme['body'];
        $vars[] = "--tp-font-display:'$display'";
        $vars[] = '--tp-display-weight:'.self::DISPLAY_FONTS[$display];
        $vars[] = "--tp-font-body:'$body'";
        $vars[] = "--tp-display:'$display','Noto Sans Thai',Impact,sans-serif";
        $vars[] = "--tp-sans:'$body','Noto Sans Thai',system-ui,sans-serif";
        $vars[] = '--tp-radius:'.$theme['radius'].'px';
        $vars[] = '--tp-h1-size:'.$theme['h1'].'px';
        $vars[] = '--tp-h2-ratio:'.((int) $theme['h2Ratio'] / 100);
        $vars[] = '--tp-footer-scale:'.((int) $theme['footerSize'] / 100);
        foreach ([...self::effects($theme)['variables'], ...self::cards($theme), ...self::calendar($theme)] as $name => $value) {
            $vars[] = "$name:$value";
        }
        $mobile = (int) round((int) $theme['h1'] * 0.7);

        return ':root,.v2-tp{'.implode(';', $vars).'}@media (max-width:760px){:root,.v2-tp{--tp-h1-size:'.$mobile.'px}}';
    }

    /**
     * Heading effects: <html> attributes that switch each effect on (website-v2.css) and the
     * CSS variables that hold its look. resources/js/lib/websiteTheme.ts mirrors this.
     *
     * @param  array<string, string|int>  $theme
     * @return array{attributes: array<string, string>, variables: array<string, string>}
     */
    public static function effects(array $theme): array
    {
        $theme = self::normalize($theme);
        $attributes = ['data-fx-scope' => (string) $theme['fxScope']];
        // Card titles (cars and scooters) take the same stroke, shadow, bevel and spacing when asked.
        if ($theme['cardTitleFx'] === 'on') {
            $attributes['data-fx-cards'] = '';
        }
        $variables = [];

        $stroke = (int) $theme['fxStroke'];
        if ($stroke > 0) {
            $attributes['data-fx-stroke'] = '';
            $variables['--tp-fx-stroke'] = $stroke.'px '.$theme['fxStrokeColor'];
        }

        $shadows = [];
        $bevel = (int) $theme['fxBevel'];
        if ($bevel > 0) {
            $shadows[] = '-1px -1px 0 rgba(255,255,255,0.35)';
            for ($i = 1; $i <= $bevel; $i++) {
                $shadows[] = "0 {$i}px 0 ".$theme['fxBevelColor'];
            }
        }
        $color = (string) $theme['fxShadowColor'];
        $strength = (int) $theme['fxShadowStrength'];
        switch ($theme['fxShadow']) {
            case 'auto':
                if ($bevel > 0) {
                    $shadows[] = '0 2px 12px rgba(0,0,0,0.6)';
                }
                break;
            case 'soft':
                $shadows[] = '0 2px '.(4 + (int) round($strength * 0.2)).'px '.self::rgba($color, 35 + (int) round($strength * 0.6));
                break;
            case 'hard':
                $offset = 1 + (int) round($strength / 20);
                $shadows[] = "{$offset}px {$offset}px 0 $color";
                break;
            case 'long':
                for ($i = 1, $steps = 2 + (int) round($strength / 10); $i <= $steps; $i++) {
                    $shadows[] = "{$i}px {$i}px 0 $color";
                }
                break;
            case 'glow':
                $shadows[] = '0 0 '.(6 + (int) round($strength * 0.3)).'px '.$color;
                $shadows[] = '0 0 '.(2 + (int) round($strength * 0.1)).'px '.$color;
                break;
        }
        if ($shadows !== [] || $theme['fxShadow'] === 'none') {
            $attributes['data-fx-shadow'] = '';
            $variables['--tp-fx-shadow'] = $shadows === [] ? 'none' : implode(',', $shadows);
        }

        if ($theme['fxPlate'] !== 'none') {
            $attributes['data-fx-plate'] = (string) $theme['fxPlate'];
            $variables['--tp-fx-plate'] = self::rgba((string) $theme['fxPlateColor'], (int) $theme['fxPlateOpacity']);
        }

        // Vehicle card hover: brighter, more contrasted picture, and for "shine" a light sweep.
        if ($theme['cardHover'] !== 'none') {
            $hover = (int) $theme['cardHoverStrength'];
            $attributes['data-card-hover'] = (string) $theme['cardHover'];
            $variables['--tp-hover-bright'] = (string) ((100 + (int) round($hover * 0.4)) / 100);
            $variables['--tp-hover-contrast'] = (string) ((100 + (int) round($hover * 0.2)) / 100);
            $variables['--tp-hover-shine'] = self::rgba('#FFFFFF', (int) round($hover * 0.4));
        }

        // Bevel and shadow of vehicle cards and page panels. The defaults (no bevel, shadow 35)
        // keep the designed look, so nothing is printed for them.
        $bevel = (int) $theme['cardBevel'];
        $panelShadow = (int) $theme['panelShadow'];
        if ($bevel > 0 || $panelShadow !== 35) {
            $attributes['data-panel-fx'] = '';
            $blur = (int) round($bevel * 1.5);
            $variables['--tp-panel-bevel'] = $bevel === 0 ? 'inset 0 0 0 transparent'
                : "inset 0 {$bevel}px {$blur}px ".self::rgba('#FFFFFF', 4 + (int) round($bevel * 1.2)).", inset 0 -{$bevel}px {$blur}px ".self::rgba('#000000', 15 + $bevel * 4);
            $variables['--tp-panel-shadow'] = $panelShadow === 0 ? '0 0 0 transparent'
                : '0 '.(int) round($panelShadow / 2)."px {$panelShadow}px ".self::rgba('#000000', min(90, $panelShadow));
        }

        $spacing = (int) $theme['fxSpacing'];
        if ($spacing !== 0) {
            $attributes['data-fx-spacing'] = '';
            $variables['--tp-fx-spacing'] = ($spacing / 100).'em';
        }

        // Page animations (website-v2.css, resources/js/website/v2.ts). Visitors who ask for
        // reduced motion get none of the movement, whatever is chosen here.
        if ($theme['animReveal'] === 'on') {
            $attributes['data-anim-reveal'] = '';
            $variables['--tp-reveal-shift'] = (8 + (int) round((int) $theme['animRevealStrength'] * 0.4)).'px';
        }
        if ($theme['animTilt'] === 'on') {
            $tilt = (int) $theme['animTiltStrength'];
            $attributes['data-anim-tilt'] = '';
            $variables['--tp-tilt-deg'] = (round($tilt * 1.2) / 10).'deg';
            $variables['--tp-tilt-glow'] = self::rgba((string) $theme['animTiltColor'], 20 + (int) round($tilt * 0.6));
            $variables['--tp-tilt-glow-soft'] = self::rgba((string) $theme['animTiltColor'], (int) round($tilt * 0.35));
        }
        if ($theme['animHero'] === 'on') {
            $attributes['data-anim-hero'] = '';
            $variables['--tp-hero-zoom'] = (string) ((100 + (int) round((int) $theme['animHeroStrength'] * 0.2)) / 100);
        }
        if ($theme['animMobileBar'] === 'on') {
            $attributes['data-anim-mbar'] = '';
        }

        return ['attributes' => $attributes, 'variables' => $variables];
    }

    /**
     * Vehicle card look, read by website.css and website-v2.css. The defaults give exactly the
     * original hard-coded look. resources/js/lib/websiteTheme.ts mirrors this.
     *
     * @param  array<string, string|int>  $theme
     * @return array<string, string>
     */
    public static function cards(array $theme): array
    {
        $theme = self::normalize($theme);
        [$scooter, $car] = match ($theme['cardBorder']) {
            'accent' => ['var(--tp-orange)', 'var(--tp-orange)'],
            'line' => ['var(--tp-line)', 'var(--tp-line)'],
            'custom' => [(string) $theme['cardBorderColor'], (string) $theme['cardBorderColor']],
            'none' => ['transparent', 'transparent'],
            default => ['var(--tp-line)', 'var(--tp-orange)'],
        };

        return [
            '--tp-card-border-scooter' => $scooter,
            '--tp-card-border-car' => $car,
            '--tp-card-strip' => self::rgba('#060709', (int) $theme['cardStripOpacity']),
            '--tp-card-strip-blur' => $theme['cardStripBlur'].'px',
            '--tp-card-box' => self::rgba('#14161A', (int) $theme['cardBoxOpacity']),
            '--tp-card-chip' => self::rgba('#FFFFFF', (int) $theme['cardChipOpacity']),
            '--tp-card-img-scale' => (string) ((int) $theme['cardImageSize'] / 100),
            '--tp-card-img-height' => (string) ((int) $theme['cardImageHeight'] / 100),
            '--tp-card-title-scale' => (string) ((int) $theme['cardTitleSize'] / 100),
            '--tp-card-img-x' => (int) $theme['cardImageX'].'%',
            '--tp-card-img-fill' => (string) ((100 + 2 * abs((int) $theme['cardImageX'])) / 100),
            // Sticky top bar: how much of the page colour covers it, and the blur behind it.
            '--tp-hdr-alpha' => (int) $theme['headerOpacity'].'%',
            '--tp-hdr-blur' => (int) $theme['headerBlur'].'px',
        ];
    }

    /** @var array<string, string> booked-day fill for each calBusy choice (fixed strings, safe to print) */
    public const CAL_BUSY_FILLS = [
        'hatch' => 'repeating-linear-gradient(135deg,rgba(255,93,108,0.22) 0 3px,rgba(255,93,108,0.06) 3px 8px)',
        'solid' => 'rgba(255,93,108,0.2)',
        'outline' => 'transparent',
    ];

    /**
     * Availability calendar and the glass booking block (resources/css/calendar-glass.css).
     * resources/js/lib/websiteTheme.ts mirrors this.
     *
     * @param  array<string, string|int>  $theme
     * @return array<string, string>
     */
    public static function calendar(array $theme): array
    {
        $theme = self::normalize($theme);

        return [
            '--tp-cal-day-radius' => (int) $theme['calDayRadius'].'px',
            '--tp-cal-busy' => self::CAL_BUSY_FILLS[(string) $theme['calBusy']],
            '--tp-glass-radius' => (int) $theme['glassRadius'].'px',
            '--tp-glass-blur' => (int) $theme['glassBlur'].'px',
            '--tp-glass-glow' => (string) ((int) $theme['glassGlow'] / 100),
            '--tp-number-glow' => (string) ((int) $theme['numberGlow'] / 100),
        ];
    }

    /**
     * <html> attributes for the heading effects, ready to print (values are fixed words).
     *
     * @param  array<string, string|int>  $theme
     */
    public static function htmlAttributes(array $theme): string
    {
        $html = '';
        foreach (self::effects($theme)['attributes'] as $name => $value) {
            $html .= ' '.$name.($value === '' ? '' : '="'.e($value).'"');
        }

        return $html;
    }

    private static function rgba(string $hex, int $percent): string
    {
        [$red, $green, $blue] = array_map('hexdec', str_split(substr($hex, 1), 2));

        return "rgba($red,$green,$blue,".($percent / 100).')';
    }

    /**
     * Bunny Fonts stylesheet for fonts the page does not already load, or null. display=block: the
     * text waits a moment for the chosen font instead of showing a fallback that then changes.
     *
     * @param  array<string, string|int>  $theme
     */
    public static function fontsUrl(array $theme): ?string
    {
        $theme = self::normalize($theme);
        $display = (string) $theme['display'];
        $body = (string) $theme['body'];
        $families = [];
        if ($display !== 'Anton') {
            $families[] = self::slug($display).':'.(self::DISPLAY_FONTS[$display] ?? 400);
        }
        if ($body !== 'Manrope') {
            $families[] = self::slug($body).':400,500,600,700,800';
        }

        return $families === [] ? null : 'https://fonts.bunny.net/css?family='.implode('|', array_unique($families)).'&display=block';
    }

    private static function slug(string $font): string
    {
        return strtolower(str_replace(' ', '-', $font));
    }
}
