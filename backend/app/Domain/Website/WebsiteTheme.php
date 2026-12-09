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
    ];

    public const BODY_FONTS = ['Manrope', 'Inter', 'Montserrat', 'Rubik', 'Nunito Sans', 'Golos Text', 'Onest', 'Roboto'];

    public const RADIUS = [0, 36];

    public const H1 = [44, 104];

    public const DEFAULTS = [
        'bg' => '#0A0E18', 'band' => '#0D1220', 'card' => '#121828',
        'text' => '#F4F1EA', 'soft' => '#D9DCE6', 'muted' => '#A9B0C2',
        'accent' => '#FF7A1A', 'accentHi' => '#FF9440', 'onAccent' => '#1A0C00',
        'display' => 'Anton', 'body' => 'Manrope', 'radius' => 20, 'h1' => 76,
    ];

    /** Built-in starting points shown in the admin panel. */
    public const PRESETS = [
        'Drive Phangan' => self::DEFAULTS,
        'Sunset' => ['bg' => '#140B0D', 'band' => '#1C1013', 'card' => '#25151B', 'text' => '#FFF3EA', 'soft' => '#F1DBD1', 'muted' => '#C7A69B', 'accent' => '#FF5E3A', 'accentHi' => '#FF8060', 'onAccent' => '#1F0500', 'display' => 'Oswald', 'body' => 'Rubik', 'radius' => 16, 'h1' => 76],
        'Ocean' => ['bg' => '#06121A', 'band' => '#0A1A24', 'card' => '#0F2330', 'text' => '#EAF6FA', 'soft' => '#CFE6EE', 'muted' => '#8FB0BE', 'accent' => '#22CDBF', 'accentHi' => '#5EE0D5', 'onAccent' => '#00201D', 'display' => 'Unbounded', 'body' => 'Inter', 'radius' => 24, 'h1' => 64],
        'Jungle' => ['bg' => '#0A120C', 'band' => '#0F1A12', 'card' => '#142319', 'text' => '#F0F5EC', 'soft' => '#D6E3D0', 'muted' => '#9DB297', 'accent' => '#F2B33D', 'accentHi' => '#F7C766', 'onAccent' => '#1E1400', 'display' => 'Russo One', 'body' => 'Golos Text', 'radius' => 14, 'h1' => 68],
        'Light' => ['bg' => '#F7F4EE', 'band' => '#EEE8DE', 'card' => '#FFFFFF', 'text' => '#15171D', 'soft' => '#30343E', 'muted' => '#666B78', 'accent' => '#EE6A0E', 'accentHi' => '#FF8A33', 'onAccent' => '#FFFFFF', 'display' => 'Anton', 'body' => 'Manrope', 'radius' => 20, 'h1' => 72],
        'Minimal' => ['bg' => '#0E0F11', 'band' => '#141518', 'card' => '#1A1C20', 'text' => '#F2F2F2', 'soft' => '#D4D4D6', 'muted' => '#9A9BA0', 'accent' => '#FF7A1A', 'accentHi' => '#FF9440', 'onAccent' => '#1A0C00', 'display' => 'Montserrat', 'body' => 'Inter', 'radius' => 10, 'h1' => 60],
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
        foreach (array_keys(self::COLORS) as $key) {
            $rules["$prefix.$key"] = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        $rules["$prefix.display"] = ['required', 'string', 'in:'.implode(',', array_keys(self::DISPLAY_FONTS))];
        $rules["$prefix.body"] = ['required', 'string', 'in:'.implode(',', self::BODY_FONTS)];
        $rules["$prefix.radius"] = ['required', 'integer', 'between:'.self::RADIUS[0].','.self::RADIUS[1]];
        $rules["$prefix.h1"] = ['required', 'integer', 'between:'.self::H1[0].','.self::H1[1]];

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
        foreach (array_keys(self::COLORS) as $key) {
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
        foreach (['radius' => self::RADIUS, 'h1' => self::H1] as $key => [$min, $max]) {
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
        $mobile = (int) round((int) $theme['h1'] * 0.7);

        return ':root,.v2-tp{'.implode(';', $vars).'}@media (max-width:760px){:root,.v2-tp{--tp-h1-size:'.$mobile.'px}}';
    }

    /**
     * Bunny Fonts stylesheet for fonts the page does not already load, or null.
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

        return $families === [] ? null : 'https://fonts.bunny.net/css?family='.implode('|', array_unique($families)).'&display=swap';
    }

    private static function slug(string $font): string
    {
        return strtolower(str_replace(' ', '-', $font));
    }
}
