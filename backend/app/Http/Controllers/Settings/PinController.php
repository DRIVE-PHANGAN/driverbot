<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Administration\Services\AdminPinService;
use App\Http\Controllers\Controller;
use App\Models\AdminTrustedDevice;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PinController extends Controller
{
    public function store(Request $request, AdminPinService $pins): RedirectResponse
    {
        $user = $this->admin($request);
        // The two-factor middleware already closes this route for such accounts; keep the rule local too.
        abort_if($user->requires_two_factor && $user->two_factor_confirmed_at === null, 403);

        $validated = $request->validate([
            'pin' => ['required', 'string', 'regex:/^\d{8}$/', 'confirmed', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && AdminPinService::isWeak($value)) {
                    $fail(AdminPinService::message('weak'));
                }
            }],
        ], [
            'pin.regex' => AdminPinService::message('digits'),
            'pin.confirmed' => AdminPinService::message('mismatch'),
        ]);

        $pins->setPin($request, $user, $validated['pin']);
        Inertia::flash('toast', ['type' => 'success', 'message' => AdminPinService::message('saved')]);

        return back();
    }

    public function destroy(Request $request, AdminPinService $pins, AdminTrustedDevice $device): RedirectResponse
    {
        $user = $this->admin($request);
        abort_unless($device->admin_user_id === $user->id, 404);

        $pins->removeDevice($request, $user, $device);
        Inertia::flash('toast', ['type' => 'success', 'message' => AdminPinService::message('removed')]);

        return back();
    }

    public function destroyAll(Request $request, AdminPinService $pins): RedirectResponse
    {
        $pins->removeAll($request, $this->admin($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => AdminPinService::message('all_removed')]);

        return back();
    }

    private function admin(Request $request): User
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
