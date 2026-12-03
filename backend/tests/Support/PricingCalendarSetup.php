<?php

namespace Tests\Support;

use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Models\User;

/** Explicit synthetic fixture setup using the same authorized production service. */
final class PricingCalendarSetup
{
    /** Explicit request fixture metadata, preserving deliberately stale input. */
    public static function payload(array $data): array
    {
        return $data + ['calendar_revision' => app(PricingCalendarAuthority::class)->snapshot()['revision']];
    }

    public static function activate(?User $admin = null): array
    {
        $admin ??= User::factory()->create(['role' => 'full_admin', 'is_active' => true]);
        $service = app(PricingSeasonCalendarService::class);
        $calendar = $service->current();
        $preview = $service->preview($calendar);

        return $service->apply($calendar, true, $preview['expected_state'], (int) $admin->id);
    }
}
