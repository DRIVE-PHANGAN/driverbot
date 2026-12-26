<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /** Admin panel design styles; keep in sync with resources/js/lib/adminStyles.ts. */
    private const ADMIN_STYLES = ['classic', 'midnight', 'silver', 'obsidian', 'fin-neon', 'fin-graphite', 'fin-silver'];

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        View::share('appearance', $request->cookie('appearance') ?? 'system');

        $adminStyle = $request->cookie('admin_style');
        View::share('adminStyle', in_array($adminStyle, self::ADMIN_STYLES, true) ? $adminStyle : 'classic');

        return $next($request);
    }
}
