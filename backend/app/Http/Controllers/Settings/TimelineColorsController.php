<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Availability\Services\TimelineColors;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TimelineColorsController extends Controller
{
    public function edit(TimelineColors $colors): Response
    {
        return Inertia::render('settings/TimelineColors', [
            ...$colors->configuration(),
            'defaults' => TimelineColors::DEFAULTS,
        ]);
    }

    public function update(Request $request, TimelineColors $colors): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        $statuses = array_keys(TimelineColors::DEFAULTS);
        $rules = [
            'colors' => ['required', 'array:'.implode(',', $statuses)],
            'revision' => ['required', 'integer', 'min:0'],
        ];
        foreach ($statuses as $status) {
            $rules['colors.'.$status] = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        $data = $request->validate($rules);
        $requestId = $request->attributes->get('request_id');
        $colors->update($admin, $data['colors'], (int) $data['revision'], is_string($requestId) ? $requestId : null);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Timeline colors saved.']);

        return to_route('timeline-colors.edit');
    }
}
