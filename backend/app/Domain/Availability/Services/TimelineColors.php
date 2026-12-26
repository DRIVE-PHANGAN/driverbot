<?php

namespace App\Domain\Availability\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\TimelineColorSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Status colours of the admin timeline, shared by every administrator.
 *
 * The classic admin style keeps its own palette (DEFAULTS plus overrides).
 * Each dark design style (see resources/js/lib/adminStyles.ts) has a separate
 * palette (THEME_DEFAULTS plus overrides), so the timeline can match the look
 * an administrator chose. All palettes live in the one settings row: classic
 * overrides at the top level of `colors`, design style overrides under
 * `colors.themes.<style>`.
 */
class TimelineColors
{
    public const DEFAULTS = [
        'pending' => '#FEF3C7',
        'approved' => '#D1FAE5',
        'active' => '#2563EB',
        'completed' => '#F1F5F9',
        'maintenance' => '#FFE4E6',
    ];

    /** Starting palettes of the dark admin design styles. */
    public const THEME_DEFAULTS = [
        'midnight' => [
            'pending' => '#D4A017',
            'approved' => '#0F9F8F',
            'active' => '#2563EB',
            'completed' => '#3B4470',
            'maintenance' => '#C0263D',
        ],
        'silver' => [
            'pending' => '#C9A227',
            'approved' => '#4E9E80',
            'active' => '#7F9CFF',
            'completed' => '#4A5261',
            'maintenance' => '#B84A60',
        ],
        'obsidian' => [
            'pending' => '#F5A65B',
            'approved' => '#2FA37A',
            'active' => '#EDEDED',
            'completed' => '#2A2A2A',
            'maintenance' => '#D9465A',
        ],
        'fin-neon' => [
            'pending' => '#8B5CF6',
            'approved' => '#22C3FF',
            'active' => '#3D5CFF',
            'completed' => '#5A6390',
            'maintenance' => '#FF5470',
        ],
        'fin-graphite' => [
            'pending' => '#F0A04B',
            'approved' => '#6FD39A',
            'active' => '#F2F2F2',
            'completed' => '#2F2F33',
            'maintenance' => '#EF6B5B',
        ],
        'fin-silver' => [
            'pending' => '#B8C4DC',
            'approved' => '#7FE0B0',
            'active' => '#5B8CFF',
            'completed' => '#4B5570',
            'maintenance' => '#FF8B8B',
        ],
    ];

    public function __construct(
        private readonly AdminAuditService $audit,
        private readonly AdminCapabilityAuthorizer $authorizer,
    ) {}

    /**
     * Classic palette colours that differ from the defaults.
     *
     * @return array<string, string>
     */
    public function overrides(): array
    {
        return $this->classicOverrides($this->stored());
    }

    /**
     * Full palette of every design style.
     *
     * @return array<string, array<string, string>>
     */
    public function themeColors(): array
    {
        $themes = $this->themeOverrides($this->stored());
        $result = [];

        foreach (self::THEME_DEFAULTS as $theme => $defaults) {
            $result[$theme] = array_replace($defaults, $themes[$theme] ?? []);
        }

        return $result;
    }

    /** @return array{colors: array<string, string>, revision: int} */
    public function configuration(): array
    {
        $setting = TimelineColorSetting::query()->findOrFail(TimelineColorSetting::ID);

        return [
            'colors' => array_replace(self::DEFAULTS, $this->classicOverrides(is_array($setting->colors) ? $setting->colors : [])),
            'revision' => $setting->revision,
        ];
    }

    /**
     * Save one palette: the classic one when $theme is null, otherwise the
     * palette of that design style. The other palettes are kept.
     *
     * @param  array<string, string>  $colors
     */
    public function update(User $admin, array $colors, int $revision, ?string $requestId, ?string $theme = null): void
    {
        DB::transaction(function () use ($admin, $colors, $revision, $requestId, $theme): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            abort_unless($theme === null || array_key_exists($theme, self::THEME_DEFAULTS), 422);
            $setting = TimelineColorSetting::query()->lockForUpdate()->findOrFail(TimelineColorSetting::ID);

            if ($setting->revision !== $revision) {
                throw ValidationException::withMessages([
                    'revision' => 'Timeline colors changed. Load the current colors before saving.',
                ]);
            }

            $stored = is_array($setting->colors) ? $setting->colors : [];
            $classic = $this->classicOverrides($stored);
            $themes = $this->themeOverrides($stored);
            $defaults = $theme === null ? self::DEFAULTS : self::THEME_DEFAULTS[$theme];
            $current = $theme === null ? $classic : ($themes[$theme] ?? []);

            $colors = array_replace($defaults, array_map('strtoupper', $colors));
            $previous = array_replace($defaults, $current);

            if ($colors === $previous) {
                return;
            }

            if ($theme === null) {
                $classic = array_diff_assoc($colors, $defaults);
            } else {
                $themes[$theme] = array_diff_assoc($colors, $defaults);
                $themes = array_filter($themes);
            }

            $setting->colors = $themes === [] ? $classic : [...$classic, 'themes' => $themes];
            $setting->revision = $revision + 1;
            $setting->save();

            $themeContext = $theme === null ? [] : ['theme' => $theme];
            $this->audit->record(
                $admin,
                $setting,
                'timeline_colors_updated',
                [...$themeContext, 'colors' => $previous, 'revision' => $revision],
                [...$themeContext, 'colors' => $colors, 'revision' => $setting->revision],
                $requestId,
            );
        }, 3);
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        $colors = TimelineColorSetting::query()->findOrFail(TimelineColorSetting::ID)->colors;

        return is_array($colors) ? $colors : [];
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, string>
     */
    private function classicOverrides(array $stored): array
    {
        return array_filter(
            array_intersect_key($stored, self::DEFAULTS),
            fn (mixed $color): bool => is_string($color),
        );
    }

    /**
     * @param  array<string, mixed>  $stored
     * @return array<string, array<string, string>>
     */
    private function themeOverrides(array $stored): array
    {
        $themes = is_array($stored['themes'] ?? null) ? $stored['themes'] : [];
        $result = [];

        foreach (array_keys(self::THEME_DEFAULTS) as $theme) {
            if (is_array($themes[$theme] ?? null)) {
                $result[$theme] = array_filter(
                    array_intersect_key($themes[$theme], self::DEFAULTS),
                    fn (mixed $color): bool => is_string($color),
                );
            }
        }

        return array_filter($result);
    }
}
