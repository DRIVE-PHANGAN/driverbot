<?php

namespace App\Http\Middleware;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Website\WebsitePreviewGuard;
use App\Models\AdminDisplayPreference;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $actor = $request->routeIs('website.*') ? null : $request->user('web');

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $actor,
            ],
            'adminCapabilities' => [
                'manage' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'manage'),
                'review_bookings' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'review_bookings'),
                'override_rental_policy' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'manage'),
                'create_bookings' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'create_bookings'),
                'quote_for_admin' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'quote_for_admin'),
                'manual_price_on_create' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'manual_price_on_create'),
                'complete_rentals' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'complete_rentals'),
                'extend_bookings' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'extend_bookings'),
                'view_timeline' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'view_timeline'),
                'view_finance' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'view_finance'),
                'delete_records' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'delete_records'),
                'maintain_fleet' => app(AdminCapabilityAuthorizer::class)->allows($actor?->id, 'maintain_fleet'),
            ],
            // The signed-in administrator's own colours, colour schemes and section order.
            'displayPreferences' => $actor === null ? [] : AdminDisplayPreference::query()
                ->where('admin_user_id', $actor->id)
                ->pluck('value', 'key')
                ->all(),
            'websiteCms' => ['can_manage' => $this->canManageWebsite($request, $actor)],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    private function canManageWebsite(Request $request, mixed $actor): bool
    {
        if (! $actor instanceof User || ! WebsiteAdminAccess::allowsHost($request)
            || ! app(AdminCapabilityAuthorizer::class)->allows($actor->id, 'manage')) {
            return false;
        }
        if (config('website.preview.enabled')) {
            app(WebsitePreviewGuard::class)->verifyRuntime();
        }

        return true;
    }
}
