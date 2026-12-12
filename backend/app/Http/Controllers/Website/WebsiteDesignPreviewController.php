<?php

namespace App\Http\Controllers\Website;

use App\Domain\Website\WebsiteDesignPreview;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WebsiteDesignPreviewController extends Controller
{
    /** Opens the new design for this browser only; the link comes from the admin panel. */
    public function start(Request $request, string $locale): RedirectResponse
    {
        abort_unless(WebsiteDesignPreview::available(), 404);
        abort_unless($request->hasValidRelativeSignature(), 403);
        $target = WebsiteDesignPreview::safePath($request->query('to'), $locale);
        if ($request->query('frame') === '1') {
            $target .= '?design-preview=1';
        }

        return $this->private(redirect($target)->withCookie(WebsiteDesignPreview::cookie()));
    }

    public function exit(string $locale): RedirectResponse
    {
        return $this->private(redirect('/'.$locale)->withCookie(WebsiteDesignPreview::forget()));
    }

    private function private(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
