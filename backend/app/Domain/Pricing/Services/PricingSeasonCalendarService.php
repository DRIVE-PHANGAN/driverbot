<?php

namespace App\Domain\Pricing\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Pricing\Exceptions\PricingPresetConflictException;
use App\Models\PricingPreset;
use App\Models\PricingSeason;
use App\Models\PricingSeasonMonth;
use App\Models\Vehicle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Explicit activation and mutation of the sole future-pricing month authority. */
class PricingSeasonCalendarService
{
    /** @return array<int, string> */
    public function current(): array
    {
        return app(PricingCalendarAuthority::class)->snapshot(false)['months'];
    }

    /**
     * @param  array<int, string>  $calendar
     * @return array<string, mixed>
     */
    public function preview(array $calendar, bool $includeIndividual = true): array
    {
        $this->validateCalendar($calendar);

        return DB::transaction(function () use ($calendar, $includeIndividual): array {
            [$presets, $vehicles] = $this->lockedObjects();

            return $this->plan($calendar, $includeIndividual, $presets, $vehicles);
        });
    }

    /**
     * Caller audit runs in the same transaction. Historical bookings are never loaded.
     *
     * @param  array<int, string>  $calendar
     * @return array<string, mixed>
     */
    public function apply(array $calendar, bool $includeIndividual, string $expectedState, int $adminId): array
    {
        $this->validateCalendar($calendar);

        return DB::transaction(function () use ($calendar, $includeIndividual, $expectedState, $adminId): array {
            app(AdminCapabilityAuthorizer::class)->assert($adminId);
            [$presets, $vehicles] = $this->lockedObjects();
            $plan = $this->plan($calendar, $includeIndividual, $presets, $vehicles);
            if (! hash_equals($plan['expected_state'], $expectedState)) {
                throw new PricingPresetConflictException('season_calendar_stale', 'Pricing changed. Review the season calendar again before applying.');
            }
            $seasons = PricingSeason::query()->get()->keyBy(fn ($season) => $season->seasonKey()->value);
            foreach ($calendar as $key) {
                if (! isset($seasons[$key])) {
                    throw ValidationException::withMessages(['calendar' => 'Pricing seasons are not configured.']);
                }
            }
            if ($plan['global_changed']) {
                PricingSeasonMonth::query()->upsert(array_map(fn ($key, $index) => [
                    'month' => $index + 1, 'pricing_season_id' => $seasons[$key]->id,
                ], $calendar, array_keys($calendar)), ['month'], ['pricing_season_id']);
            }
            $archive = ['presets' => $presets->map(fn ($preset) => ['id' => (int) $preset->id, 'version' => (int) $preset->version, 'calendar' => $preset->calculation_settings['prefs']['seasonCalendar'] ?? null])->all(),
                'vehicles' => $vehicles->map(fn ($vehicle) => ['id' => (int) $vehicle->id, 'version' => (int) $vehicle->pricing_version, 'calendar' => $vehicle->calculation_settings['prefs']['seasonCalendar'] ?? null])->all()];
            foreach ($presets as $preset) {
                if (! in_array($preset->id, $plan['preset_ids'], true)) {
                    continue;
                }
                $preset->forceFill(['version' => (int) $preset->version + 1, 'updated_by_admin_id' => $adminId])->save();
            }
            foreach ($vehicles as $vehicle) {
                if (! in_array($vehicle->id, $plan['vehicle_ids'], true)) {
                    continue;
                }
                $attributes = ['pricing_version' => (int) $vehicle->pricing_version + 1];
                $vehicle->forceFill($attributes)->save();
            }
            $authority = app(PricingCalendarAuthority::class);
            $state = $authority->snapshot(false, true);
            $authority->activate($state, $adminId, $archive);
            $plan['calendar_state'] = $authority->publicState($authority->snapshot());

            return $plan;
        });
    }

    /** @return array{Collection<int, PricingPreset>, Collection<int, Vehicle>} */
    private function lockedObjects(): array
    {
        // Match preset writers: presets before vehicles; global month rows last.
        $presets = PricingPreset::query()->orderBy('id')->lockForUpdate()->get();
        $vehicles = Vehicle::query()->orderBy('id')->lockForUpdate()->get();
        PricingSeasonMonth::query()->orderBy('month')->lockForUpdate()->get();

        return [$presets, $vehicles];
    }

    /**
     * @param  array<int, string>  $calendar
     * @param  Collection<int, PricingPreset>  $presets
     * @param  Collection<int, Vehicle>  $vehicles
     * @return array<string, mixed>
     */
    private function plan(array $calendar, bool $includeIndividual, Collection $presets, Collection $vehicles): array
    {
        $authority = app(PricingCalendarAuthority::class);
        $canonical = $authority->snapshot(false, true);
        $activeKeys = array_column(array_filter($canonical['seasons'], fn ($row) => $row['active']), 'key');
        if (array_diff($calendar, $activeKeys) !== []) {
            throw ValidationException::withMessages(['calendar' => 'Choose only active configured seasons.']);
        }
        $previous = $canonical['months'];
        $globalChanged = $previous !== array_values($calendar);
        $presetIds = [];
        $vehicleIds = [];
        $skippedPresets = 0;
        $skippedVehicles = 0;
        $legacyVehicles = 0;
        foreach ($presets as $preset) {
            $own = $preset->calculation_settings['prefs']['seasonCalendar'] ?? null;
            if ($globalChanged || (! $canonical['active'] && is_array($preset->calculation_settings) && $own !== $calendar)) {
                $presetIds[] = $preset->id;
            }
            if (is_array($preset->calculation_settings) && $own !== $previous) {
                $skippedPresets++;
            }
        }
        foreach ($vehicles as $vehicle) {
            $own = $vehicle->calculation_settings['prefs']['seasonCalendar'] ?? null;
            if ($globalChanged || (! $canonical['active'] && is_array($vehicle->calculation_settings) && $own !== $calendar)) {
                $vehicleIds[] = $vehicle->id;
            }
            if (! is_array($vehicle->calculation_settings) && $globalChanged) {
                $legacyVehicles++;
            }
            if (is_array($vehicle->calculation_settings) && $own !== $previous) {
                $skippedVehicles++;
            }
        }
        $state = [
            'global' => $previous,
            'target' => array_values($calendar), 'authority_revision' => $canonical['revision'],
            'presets' => $presets->map(fn ($preset) => [$preset->id, $preset->version, $preset->calculation_settings])->all(),
            'vehicles' => $vehicles->map(fn ($vehicle) => [$vehicle->id, $vehicle->pricing_version, $vehicle->calculation_settings])->all(),
        ];

        return [
            'previous' => $previous, 'calendar' => array_values($calendar), 'include_individual' => true,
            'activation_required' => ! $canonical['active'], 'calendar_state' => $authority->publicState($canonical),
            'expected_state' => hash('sha256', json_encode($state, JSON_THROW_ON_ERROR)), 'global_changed' => $globalChanged,
            'updated_presets' => count($presetIds), 'updated_vehicles' => count($vehicleIds),
            'skipped_presets' => 0, 'skipped_vehicles' => 0, 'legacy_vehicles' => $legacyVehicles,
            'divergent_presets' => $skippedPresets, 'divergent_vehicles' => $skippedVehicles,
            'divergent_calendars' => [
                'presets' => $presets->filter(fn ($preset) => is_array($preset->calculation_settings) && ($preset->calculation_settings['prefs']['seasonCalendar'] ?? null) !== $previous)->map(fn ($preset) => ['id' => (int) $preset->id, 'name' => $preset->name, 'stored_calendar' => $preset->calculation_settings['prefs']['seasonCalendar'] ?? null])->values()->all(),
                'vehicles' => $vehicles->filter(fn ($vehicle) => is_array($vehicle->calculation_settings) && ($vehicle->calculation_settings['prefs']['seasonCalendar'] ?? null) !== $previous)->map(fn ($vehicle) => ['id' => (int) $vehicle->id, 'name' => $vehicle->name, 'stored_calendar' => $vehicle->calculation_settings['prefs']['seasonCalendar'] ?? null])->values()->all(),
            ],
            'preset_ids' => $presetIds, 'vehicle_ids' => $vehicleIds,
        ];
    }

    /** @param array<int, string> $calendar */
    private function validateCalendar(array $calendar): void
    {
        if (! array_is_list($calendar) || count($calendar) !== 12 || array_diff($calendar, PricingCalculator::SEASONS) !== []) {
            throw ValidationException::withMessages(['calendar' => 'Choose a season for all twelve months.']);
        }
    }
}
