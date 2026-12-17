<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * The private finance area asks for the password (or a passkey) again, even right after login,
 * and stays open for a short time only. Other admin pages keep the longer standard timeout.
 */
class RequireFinancePassword
{
    /** Fifteen minutes. */
    public const TIMEOUT_SECONDS = 900;

    public function handle(Request $request, Closure $next): Response
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if ($confirmedAt > 0 && Date::now()->unix() - $confirmedAt <= self::TIMEOUT_SECONDS) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Password confirmation required.'], 423);
        }

        // A form sent after the time ran out must not be replayed as a GET request after
        // confirmation, so it returns to the finance start page instead.
        $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : route('finance.index'));

        return redirect()->route('password.confirm');
    }
}
