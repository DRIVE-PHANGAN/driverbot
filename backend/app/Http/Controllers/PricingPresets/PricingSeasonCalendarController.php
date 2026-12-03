<?php

namespace App\Http\Controllers\PricingPresets;

use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Pricing\Exceptions\PricingPresetConflictException;
use App\Domain\Pricing\Presenters\PricingPresetPresenter;
use App\Domain\Pricing\Services\PricingCalculator;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Domain\Shared\Services\AdminAuditService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Models\PricingPreset;
use App\Models\PricingSeason;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PricingSeasonCalendarController extends Controller
{
    use HandlesAdminContext;

    public function show(PricingSeasonCalendarService $calendar): JsonResponse
    {
        try {
            $authority = app(PricingCalendarAuthority::class);
            $state = $authority->snapshot(false);

            return response()->json(['data' => $state['months'], 'calendar' => $authority->publicState($state)]);
        } catch (PricingCalendarException $exception) {
            return $this->calendarError($exception);
        }
    }

    public function preview(Request $request, PricingSeasonCalendarService $calendar): JsonResponse
    {
        $data = $this->input($request);
        try {
            return response()->json(['data' => $calendar->preview($data['calendar'], true)]);
        } catch (PricingCalendarException $exception) {
            return $this->calendarError($exception);
        }
    }

    public function update(Request $request, PricingSeasonCalendarService $calendar, PricingPresetPresenter $presenter, AdminAuditService $audit): JsonResponse
    {
        $data = $this->input($request, true);
        try {
            $result = DB::transaction(function () use ($request, $data, $calendar, $audit): array {
                $result = $calendar->apply($data['calendar'], true, $data['expected_state'], (int) $this->admin($request)->id);
                if ($result['activation_required'] || $result['global_changed'] || $result['updated_presets'] || $result['updated_vehicles']) {
                    $audit->record($this->admin($request), PricingSeason::query()->orderBy('id')->firstOrFail(), 'pricing_season_calendar.updated', ['calendar' => $result['previous']], $result, $this->requestId($request), $request->ip(), $this->userAgent($request));
                }

                return $result;
            });
        } catch (PricingPresetConflictException|PricingCalendarException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage()]], 409);
        }
        $presets = PricingPreset::query()->with(['prices.season', 'vehicles:id,pricing_preset_id'])->orderBy('sort_order')->orderBy('name')->get()->map(fn ($preset) => $presenter->present($preset))->values()->all();

        return response()->json(['data' => $result, 'presets' => $presets, 'calendar' => $result['calendar_state']]);
    }

    private function calendarError(PricingCalendarException $exception): JsonResponse
    {
        return response()->json(['message' => $exception->getMessage(), 'error' => ['code' => $exception->errorCode, 'message' => $exception->getMessage()], ...$exception->context], 409);
    }

    /** @return array<string, mixed> */
    private function input(Request $request, bool $apply = false): array
    {
        return $request->validate([
            'calendar' => ['required', 'array', 'list', 'size:12'],
            'calendar.*' => ['required', 'string', Rule::in(PricingCalculator::SEASONS)],
            'include_individual' => ['sometimes', 'accepted'],
            ...($apply ? ['confirmed' => ['required', 'accepted'], 'expected_state' => ['required', 'string', 'size:64']] : []),
        ]);
    }
}
