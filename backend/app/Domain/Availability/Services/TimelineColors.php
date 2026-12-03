<?php

namespace App\Domain\Availability\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Shared\Services\AdminAuditService;
use App\Models\TimelineColorSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TimelineColors
{
    public const DEFAULTS = [
        'pending' => '#FEF3C7',
        'approved' => '#D1FAE5',
        'active' => '#2563EB',
        'completed' => '#F1F5F9',
        'maintenance' => '#FFE4E6',
    ];

    public function __construct(
        private readonly AdminAuditService $audit,
        private readonly AdminCapabilityAuthorizer $authorizer,
    ) {}

    /** @return array<string, string> */
    public function overrides(): array
    {
        return TimelineColorSetting::query()->findOrFail(TimelineColorSetting::ID)->colors;
    }

    /** @return array{colors: array<string, string>, revision: int} */
    public function configuration(): array
    {
        $setting = TimelineColorSetting::query()->findOrFail(TimelineColorSetting::ID);

        return [
            'colors' => array_replace(self::DEFAULTS, $setting->colors),
            'revision' => $setting->revision,
        ];
    }

    /** @param array<string, string> $colors */
    public function update(User $admin, array $colors, int $revision, ?string $requestId): void
    {
        DB::transaction(function () use ($admin, $colors, $revision, $requestId): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            $setting = TimelineColorSetting::query()->lockForUpdate()->findOrFail(TimelineColorSetting::ID);

            if ($setting->revision !== $revision) {
                throw ValidationException::withMessages([
                    'revision' => 'Timeline colors changed. Load the current colors before saving.',
                ]);
            }

            $colors = array_replace(self::DEFAULTS, array_map('strtoupper', $colors));
            $previous = array_replace(self::DEFAULTS, $setting->colors);

            if ($colors === $previous) {
                return;
            }

            $setting->colors = array_diff_assoc($colors, self::DEFAULTS);
            $setting->revision = $revision + 1;
            $setting->save();

            $this->audit->record(
                $admin,
                $setting,
                'timeline_colors_updated',
                ['colors' => $previous, 'revision' => $revision],
                ['colors' => $colors, 'revision' => $setting->revision],
                $requestId,
            );
        }, 3);
    }
}
