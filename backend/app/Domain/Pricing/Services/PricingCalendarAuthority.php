<?php

namespace App\Domain\Pricing\Services;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Shared\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\PricingSeason;
use App\Models\PricingSeasonMonth;
use Illuminate\Support\Facades\DB;

/**
 * Call after the preset/vehicle lock, never acquire either from here.
 *
 * @phpstan-type CalendarState array{months: array<int, string>, active: bool, revision: string, rows: array<int, array<string, mixed>>, seasons: array<int, array<string, mixed>>}
 * @phpstan-type PublicCalendarState array{months: array<int, string>, active: bool, revision: string}
 */
class PricingCalendarAuthority
{
    public const ACTION = 'pricing_calendar.global_activated';

    public const GENERATION = 'global-calendar-v1';

    /** @return CalendarState */
    public function snapshot(bool $requireActive = true, bool $exclusive = false): array
    {
        try {
            return DB::transactionLevel() === 0
                ? DB::transaction(fn () => $this->lockedSnapshot($requireActive, $exclusive))
                : $this->lockedSnapshot($requireActive, $exclusive);
        } catch (PricingCalendarException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->invalid();
        }
    }

    /** @return CalendarState */
    private function lockedSnapshot(bool $requireActive, bool $exclusive): array
    {
        $monthsQuery = PricingSeasonMonth::query()->orderBy('month');
        $seasonsQuery = PricingSeason::query()->orderBy('id');
        $exclusive ? $monthsQuery->lockForUpdate() : $monthsQuery->sharedLock();
        $months = $monthsQuery->get();
        $exclusive ? $seasonsQuery->lockForUpdate() : $seasonsQuery->sharedLock();
        $seasons = $seasonsQuery->get();
        $keys = $seasons->map(fn ($season) => $season->getRawOriginal('key'))->all();
        if (count($keys) !== 3 || array_diff(PricingCalculator::SEASONS, $keys) !== [] || $months->pluck('month')->map(fn ($m) => (int) $m)->all() !== range(1, 12)) {
            $this->invalid();
        }
        $byId = $seasons->keyBy('id');
        $rows = [];
        foreach ($months as $month) {
            $season = $byId->get($month->pricing_season_id);
            if ($season === null || ! $season->is_active) {
                $this->invalid();
            }
            $rows[] = ['id' => (int) $month->id, 'month' => (int) $month->month, 'season_id' => (int) $season->id, 'key' => $season->getRawOriginal('key')];
        }
        $seasonRows = $seasons->map(fn ($season) => ['id' => (int) $season->id, 'key' => $season->getRawOriginal('key'), 'active' => (bool) $season->is_active])->all();
        $markers = AuditLog::query()->where('action', self::ACTION)->orderBy('id')->sharedLock()->get();
        if ($markers->count() > 1) {
            $this->invalid();
        }
        $active = $markers->count() === 1;
        if ($active) {
            $marker = $markers->first();
            $values = $marker->new_values;
            if ($marker->subject_type !== PricingSeasonMonth::class || $marker->subject_id !== 'global'
                || $marker->getRawOriginal('actor_type') !== ActorType::Admin->value || ! is_array($marker->old_values)
                || ! is_array($values) || ($values['generation'] ?? null) !== self::GENERATION
                || ! is_array($marker->old_values['presets'] ?? null) || ! is_array($marker->old_values['vehicles'] ?? null)
                || ! is_array($values['adopted_snapshot']['rows'] ?? null) || ! is_array($values['adopted_snapshot']['seasons'] ?? null)
                || array_column($values['adopted_snapshot']['rows'], 'month') !== range(1, 12)
                || count($values['adopted_snapshot']['seasons']) !== 3
                || ($values['adopted_calendar'] ?? null) !== array_column($values['adopted_snapshot']['rows'], 'key')
                || count($values['adopted_calendar']) !== 12 || array_diff($values['adopted_calendar'], PricingCalculator::SEASONS) !== []
                || ! is_string($values['adopted_revision'] ?? null)
                || ! hash_equals($this->revision($values['adopted_snapshot']['rows'], $values['adopted_snapshot']['seasons'], true), $values['adopted_revision'])) {
                $this->invalid();
            }
        }
        $state = ['months' => array_column($rows, 'key'), 'active' => $active, 'revision' => $this->revision($rows, $seasonRows, $active), 'rows' => $rows, 'seasons' => $seasonRows];
        if ($requireActive && ! $active) {
            throw new PricingCalendarException('pricing_calendar_activation_required', 'Review and activate the global season calendar before requesting new prices.', $this->publicState($state));
        }

        return $state;
    }

    /**
     * @param  CalendarState  $state
     * @return PublicCalendarState
     */
    public function publicState(array $state): array
    {
        return array_intersect_key($state, array_flip(['months', 'revision', 'active']));
    }

    /** @param CalendarState $state */
    public function assertRevision(array $state, ?string $expected): void
    {
        if ($expected !== null && ! hash_equals($state['revision'], $expected)) {
            throw new PricingCalendarException('pricing_calendar_conflict', 'The global season calendar changed. Review the current calendar before saving.', ['current_calendar_revision' => $state['revision'], 'current_calendar' => $this->publicState($state)]);
        }
    }

    /**
     * @param  array<string, mixed>|null  $stored
     * @param  CalendarState  $state
     * @return array<string, mixed>|null
     */
    public function effectiveSettings(?array $stored, array $state): ?array
    {
        if ($stored === null) {
            return null;
        }
        $stored['prefs']['seasonCalendar'] = $state['months'];

        return $stored;
    }

    /**
     * Writer already holds all canonical month/season rows exclusively.
     *
     * @param  CalendarState  $state
     * @param  array{presets: array<int, array<string, mixed>>, vehicles: array<int, array<string, mixed>>}  $archive
     */
    public function activate(array $state, int $adminId, array $archive): void
    {
        app(AdminCapabilityAuthorizer::class)->assert($adminId);
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Activation requires the reviewed writer transaction.');
        }
        $locked = $this->snapshot(false, true);
        $this->assertRevision($locked, $state['revision']);
        if ($state['active']) {
            return;
        }
        AuditLog::query()->create([
            'actor_type' => ActorType::Admin, 'actor_admin_id' => $adminId,
            'subject_type' => PricingSeasonMonth::class, 'subject_id' => 'global', 'action' => self::ACTION,
            'old_values' => $archive, 'new_values' => ['generation' => self::GENERATION, 'adopted_calendar' => $state['months'],
                'adopted_revision' => $this->revision($state['rows'], $state['seasons'], true),
                'adopted_snapshot' => ['rows' => $state['rows'], 'seasons' => $state['seasons']]],
            'created_at' => now(),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $rows  Canonical rows or a retained audit snapshot being verified.
     * @param  array<array-key, mixed>  $seasons  Canonical seasons or a retained audit snapshot being verified.
     */
    private function revision(array $rows, array $seasons, bool $active): string
    {
        return hash('sha256', json_encode(['generation' => self::GENERATION, 'active' => $active, 'rows' => $rows, 'seasons' => $seasons], JSON_THROW_ON_ERROR));
    }

    private function invalid(): never
    {
        throw new PricingCalendarException('pricing_calendar_configuration_invalid', 'The global season calendar configuration requires administrator review.');
    }
}
