<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Availability\Services\TimelineColors;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class TimelineColorsController extends Controller
{
    /** The timeline palettes are edited on the "Design & colors" page now. */
    public function edit(): RedirectResponse
    {
        return redirect()->to(route('appearance.edit').'#timeline-colors');
    }

    public function update(Request $request, TimelineColors $colors): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        $statuses = array_keys(TimelineColors::DEFAULTS);
        $rules = [
            'colors' => ['required', 'array:'.implode(',', $statuses)],
            'revision' => ['required', 'integer', 'min:0'],
            'theme' => ['nullable', 'string', Rule::in(array_keys(TimelineColors::THEME_DEFAULTS))],
        ];
        foreach ($statuses as $status) {
            $rules['colors.'.$status] = ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'];
        }
        $data = $request->validate($rules);
        $requestId = $request->attributes->get('request_id');
        $colors->update(
            $admin,
            $data['colors'],
            (int) $data['revision'],
            is_string($requestId) ? $requestId : null,
            $data['theme'] ?? null,
        );
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Timeline colors saved.']);

        return to_route('appearance.edit');
    }
}
