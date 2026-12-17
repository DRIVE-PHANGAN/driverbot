<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Administration\Services\AdminPinService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class PinLoginController extends Controller
{
    public function store(Request $request, AdminPinService $pins): RedirectResponse
    {
        $validated = $request->validate(['pin' => ['required', 'string', 'regex:/^\d{8}$/']]);

        $result = $pins->attempt($request, $validated['pin']);

        if ($result['status'] !== 'ok') {
            throw ValidationException::withMessages(['pin' => match ($result['status']) {
                'wrong' => AdminPinService::message('wrong', ['count' => $result['remaining']]),
                'locked' => AdminPinService::message('locked'),
                default => AdminPinService::message('unavailable'),
            }])->redirectTo(route('login'));
        }

        Auth::guard('web')->login($result['user']);
        $request->session()->regenerate();
        $request->session()->put(AdminPinService::SESSION_METHOD, 'pin');

        return redirect()->intended(config('fortify.home'));
    }
}
