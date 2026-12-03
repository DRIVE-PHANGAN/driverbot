<?php

namespace App\Domain\CustomerAuth\Services;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Models\CustomerAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerNativeSession
{
    public function current(Request $request): CustomerAccount
    {
        app(CustomerAuthContext::class)->assertWebsite($request);
        $account = Auth::guard('customer_web')->user();
        if (! $account instanceof CustomerAccount) {
            throw new CustomerAuthException('customer_sign_in_required', 401);
        }
        $fresh = app(CustomerIdentityService::class)->active($account->id);
        if ($fresh->session_version !== (int) $request->session()->get('customer_session_version', -1)) {
            throw new CustomerAuthException('customer_sign_in_required', 401);
        }

        return $fresh;
    }

    public function login(Request $request, CustomerAccount $account): void
    {
        $fresh = app(CustomerIdentityService::class)->active($account->id);
        if ($fresh->session_version !== $account->session_version) {
            throw new CustomerAuthException('customer_sign_in_required', 401);
        }
        $request->session()->regenerate(true);
        Auth::guard('customer_web')->login($fresh);
        $request->session()->put('customer_session_version', $account->session_version);
    }
}
