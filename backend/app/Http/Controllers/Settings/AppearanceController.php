<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Availability\Services\TimelineColors;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Design & colors": the personal look of the admin panel (light / dark,
 * design style, fonts) and, for administrators who may manage settings, the
 * shared timeline status palettes of every style.
 */
class AppearanceController extends Controller
{
    public function edit(Request $request, TimelineColors $colors): Response
    {
        $canManage = app(AdminCapabilityAuthorizer::class)->allows($request->user()?->id, 'manage');

        return Inertia::render('settings/Appearance', [
            // Saved palettes of every style for the live timeline preview,
            // which everyone sees (the timeline shows them to everyone too).
            'timeline_palettes' => [
                'classic' => [...TimelineColors::DEFAULTS, ...$colors->overrides()],
                ...$colors->themeColors(),
            ],
            ...($canManage ? [
                'timeline_colors' => [
                    ...$colors->configuration(),
                    'defaults' => TimelineColors::DEFAULTS,
                    'themes' => $colors->themeColors(),
                    'theme_defaults' => TimelineColors::THEME_DEFAULTS,
                ],
            ] : []),
        ]);
    }
}
