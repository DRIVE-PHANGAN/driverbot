<?php

namespace App\Http\Middleware;

use App\Domain\CustomerAuth\Exceptions\CustomerAuthException;
use App\Models\CustomerAccount;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('customer_auth.enabled') && $request->routeIs('website.*')) {
            $legacyOwner = $request->attributes->get('legacy_website_owner');
            if (is_string($legacyOwner) && ! $request->session()->has('website_owner')) {
                $request->session()->regenerate(true);
                $request->session()->put('website_owner', $legacyOwner);
            }
            $account = Auth::guard('customer_web')->user();
            if ($account instanceof CustomerAccount && (! $account->is_active
                || (int) $request->session()->get('customer_session_version', -1) !== (int) $account->session_version)) {
                Auth::guard('customer_web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
                    throw new CustomerAuthException('customer_sign_in_required', 401);
                }
            }
        }

        return $next($request);
    }
}
