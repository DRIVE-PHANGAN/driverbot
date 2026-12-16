<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Website\Media\WebsiteDesignRaster;
use App\Domain\Website\WebsiteImages;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;

/** "Website images" in the admin "Website design" panel. */
class WebsiteImagesController extends Controller
{
    public function store(Request $request, string $slot, WebsiteImages $images): RedirectResponse
    {
        $data = $request->validate([
            // Only a first, cheap check: the bytes are checked again when the picture is decoded.
            'image' => ['required', 'file', 'max:'.intdiv(WebsiteDesignRaster::MAX_BYTES, 1024)],
            'focus_x' => ['sometimes', 'integer', 'between:0,100'],
            'focus_y' => ['sometimes', 'integer', 'between:0,100'],
        ]);
        $file = $request->file('image');
        abort_unless($file instanceof UploadedFile, 422);
        $images->replace($this->admin($request), $slot, $file, (int) ($data['focus_x'] ?? 50), (int) ($data['focus_y'] ?? 50), $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Picture replaced. Visitors see it now.']);

        return to_route('website-design.edit', [], 303);
    }

    public function destroy(Request $request, string $slot, WebsiteImages $images): RedirectResponse
    {
        $images->reset($this->admin($request), $slot, $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'The original picture is back.']);

        return to_route('website-design.edit', [], 303);
    }

    public function footer(Request $request, WebsiteImages $images): RedirectResponse
    {
        $rules = ['footer' => ['required', 'array:'.implode(',', array_keys(WebsiteImages::FOOTER_DEFAULTS))]];
        foreach (array_keys(WebsiteImages::FOOTER_DEFAULTS) as $page) {
            $rules["footer.$page"] = ['required', 'string', 'in:'.implode(',', array_keys(WebsiteImages::FOOTER_CHOICES))];
        }
        $data = $request->validate($rules);
        $images->updateFooter($this->admin($request), $data['footer'], $this->requestId($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Footer pictures saved.']);

        return to_route('website-design.edit', [], 303);
    }

    public function show(string $slot, string $variant, string $sha256, WebsiteImages $images): Response
    {
        $bytes = $images->adminBytes($slot, $variant, $sha256);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/webp', 'Cache-Control' => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff']);
    }

    private function admin(Request $request): User
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        return $admin;
    }

    private function requestId(Request $request): ?string
    {
        $id = $request->attributes->get('request_id');

        return is_string($id) ? $id : null;
    }
}
