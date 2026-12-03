<?php

namespace App\Http\Controllers\PricingPresets;

use App\Domain\Pricing\Exceptions\PricingCalendarException;
use App\Domain\Pricing\Exceptions\PricingPresetConflictException;
use App\Domain\Pricing\Presenters\PricingPresetPresenter;
use App\Domain\Pricing\Services\PricingCalendarAuthority;
use App\Domain\Pricing\Services\PricingPresetService;
use App\Domain\Pricing\Services\PricingSeasonCalendarService;
use App\Domain\Shared\Services\AdminAuditService;
use App\Http\Controllers\Concerns\HandlesAdminContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\PricingPresets\CopyPricingPresetRequest;
use App\Http\Requests\PricingPresets\StorePricingPresetRequest;
use App\Http\Requests\PricingPresets\UpdatePricingPresetRequest;
use App\Models\PricingPreset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PricingPresetController extends Controller
{
    use HandlesAdminContext;

    public function index(Request $request, PricingPresetPresenter $presenter, PricingSeasonCalendarService $calendar): Response|JsonResponse
    {
        try {
            [$presets, $state] = DB::transaction(function () use ($presenter): array {
                $models = PricingPreset::query()->orderBy('id')->sharedLock()->get();
                $authority = app(PricingCalendarAuthority::class);
                $state = $authority->snapshot(false);

                return [$models->sortBy(fn ($preset) => sprintf('%010d:%s', $preset->sort_order, $preset->name))->map(fn ($preset) => $presenter->present($preset))->values()->all(), $authority->publicState($state)];
            });
        } catch (PricingCalendarException $exception) {
            if ($request->expectsJson()) {
                return $this->conflict($exception);
            }

            return Inertia::render('pricing-presets/Index', ['presets' => [], 'seasonCalendar' => [],
                'calendarState' => ['months' => [], 'revision' => null, 'active' => false, 'error' => $exception->errorCode, 'message' => $exception->getMessage()]]);
        }

        if ($request->expectsJson()) {
            return response()->json(['data' => $presets, 'calendar' => $state]);
        }

        return Inertia::render('pricing-presets/Index', ['presets' => $presets, 'seasonCalendar' => $state['months'], 'calendarState' => $state]);
    }

    public function store(
        StorePricingPresetRequest $request,
        PricingPresetService $service,
        PricingPresetPresenter $presenter,
        AdminAuditService $audit,
    ): JsonResponse {
        try {
            $preset = DB::transaction(function () use ($request, $service, $presenter, $audit): PricingPreset {
                $preset = $service->create($request->presetData(), (int) $this->admin($request)->id);
                $audit->record(
                    $this->admin($request),
                    $preset,
                    'pricing_preset.created',
                    null,
                    $presenter->present($preset),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );

                return $preset;
            });
        } catch (PricingCalendarException $exception) {
            return $this->conflict($exception);
        } catch (UniqueConstraintViolationException) {
            $this->throwNameConflict($request);
        }

        return response()->json(['data' => $presenter->present($preset)], 201);
    }

    public function copy(
        CopyPricingPresetRequest $request,
        PricingPreset $pricingPreset,
        PricingPresetService $service,
        PricingPresetPresenter $presenter,
        AdminAuditService $audit,
    ): JsonResponse {
        try {
            $preset = DB::transaction(function () use ($request, $pricingPreset, $service, $presenter, $audit): PricingPreset {
                $preset = $service->copy(
                    $pricingPreset,
                    (string) $request->validated('name'),
                    (int) $this->admin($request)->id,
                    $request->has('source_version') ? (int) $request->validated('source_version') : null,
                    $this->locale($request),
                    (string) $request->validated('calendar_revision'),
                );
                $audit->record(
                    $this->admin($request),
                    $preset,
                    'pricing_preset.copied',
                    ['source_pricing_preset_id' => (int) $pricingPreset->id],
                    $presenter->present($preset),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );

                return $preset;
            });
        } catch (PricingPresetConflictException|PricingCalendarException $exception) {
            return $this->conflict($exception);
        } catch (UniqueConstraintViolationException) {
            $this->throwNameConflict($request);
        }

        return response()->json(['data' => $presenter->present($preset)], 201);
    }

    public function update(
        UpdatePricingPresetRequest $request,
        PricingPreset $pricingPreset,
        PricingPresetService $service,
        PricingPresetPresenter $presenter,
        AdminAuditService $audit,
    ): JsonResponse {
        try {
            $preset = DB::transaction(function () use ($request, $pricingPreset, $service, $presenter, $audit): PricingPreset {
                $lockedPreset = PricingPreset::query()
                    ->whereKey($pricingPreset->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();
                $oldValues = $presenter->present($lockedPreset);
                $preset = $service->update(
                    $lockedPreset,
                    $request->presetData(),
                    (int) $this->admin($request)->id,
                    $this->locale($request),
                );
                $audit->record(
                    $this->admin($request),
                    $preset,
                    'pricing_preset.updated',
                    $oldValues,
                    $presenter->present($preset),
                    $this->requestId($request),
                    $request->ip(),
                    $this->userAgent($request),
                );

                return $preset;
            });
        } catch (PricingPresetConflictException|PricingCalendarException $exception) {
            return $this->conflict($exception);
        } catch (UniqueConstraintViolationException) {
            $this->throwNameConflict($request);
        }

        return response()->json(['data' => $presenter->present($preset)]);
    }

    private function conflict(PricingPresetConflictException|PricingCalendarException $exception): JsonResponse
    {
        return response()->json([
            'error' => $exception instanceof PricingCalendarException
                ? ['code' => $exception->errorCode, 'message' => $exception->getMessage()]
                : $exception->errorCode,
            'message' => $exception->getMessage(),
            ...$exception->context,
        ], 409);
    }

    private function locale(Request $request): string
    {
        return $request->cookie('admin_locale') === 'ru' ? 'ru' : 'en';
    }

    private function throwNameConflict(Request $request): never
    {
        throw ValidationException::withMessages([
            'name' => __('pricing_presets.name_unique', [], $this->locale($request)),
        ]);
    }
}
