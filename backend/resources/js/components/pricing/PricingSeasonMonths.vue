<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useLocale } from '@/composables/useLocale';
import {
    pricingRequest,
    pricingSeasonLabels,
    pricingSeasons,
} from '@/lib/pricingTools';
import type { PricingPreset, PricingCalendarState } from '@/types';
type Season = (typeof pricingSeasons)[number];
type Plan = {
    expected_state: string;
    updated_presets: number;
    updated_vehicles: number;
    skipped_presets: number;
    skipped_vehicles: number;
    legacy_vehicles: number;
    activation_required?: boolean;
    divergent_presets?: number;
    divergent_vehicles?: number;
    divergent_calendars?: {
        presets: Array<{ id: number; name: string; stored_calendar: unknown }>;
        vehicles: Array<{ id: number; name: string; stored_calendar: unknown }>;
    };
};
const props = defineProps<{
    calendar?: Season[];
    state?: PricingCalendarState;
    disabled?: boolean;
}>();
const emit = defineEmits<{
    saved: [
        presets: PricingPreset[],
        calendar: Season[],
        state: PricingCalendarState,
    ];
}>();
const { t, locale } = useLocale();
const calendarState = ref<PricingCalendarState>(
    props.state ?? {
        months: props.calendar ?? [],
        revision: null,
        active: false,
    },
);
const base = ref<Season[]>([...calendarState.value.months]);
const draft = ref<Season[]>([...base.value]);
const brush = ref<Season>('high');
const busy = ref(false);
const initialReady = ref(false);
const stale = ref(false);
let loadGeneration = 0;
function acceptServerState(state: PricingCalendarState): void {
    const dirty = draft.value.some(
        (value, index) => value !== base.value[index],
    );
    const newer = state.revision !== calendarState.value.revision;
    calendarState.value = state;

    if (dirty && newer) {
        stale.value = true;

        return;
    }

    if (!dirty) {
        base.value = [...state.months];
        draft.value = [...state.months];
        stale.value = false;
    }
}
function reviewRetainedMonths(): void {
    base.value = [...calendarState.value.months];
    stale.value = false;
    void review();
}
function resetMonths(): void {
    base.value = [...calendarState.value.months];
    draft.value = [...base.value];
    stale.value = false;
}
const error = ref('');
const status = ref('');
const confirmOpen = ref(false);
const plan = ref<Plan | null>(null);
const reviewed = ref<{
    calendar: Season[];
} | null>(null);
const changed = computed(
    () =>
        draft.value.length === 12 &&
        (!calendarState.value.active ||
            draft.value.some((season, index) => season !== base.value[index])),
);
const retainedCalendars = computed(() => [
    ...(plan.value?.divergent_calendars?.presets ?? []).map((item) => ({
        ...item,
        key: `preset-${item.id}`,
        type: 'Preset',
    })),
    ...(plan.value?.divergent_calendars?.vehicles ?? []).map((item) => ({
        ...item,
        key: `vehicle-${item.id}`,
        type: 'Vehicle',
    })),
]);
function retainedSeason(calendar: unknown, index: number): string {
    const value: unknown = Array.isArray(calendar) ? calendar[index] : null;

    return typeof value === 'string' && pricingSeasons.includes(value as Season)
        ? t(pricingSeasonLabels[value as Season])
        : t('Not set');
}
const months = computed(() =>
    Array.from({ length: 12 }, (_, index) => ({
        index,
        label: new Intl.DateTimeFormat(
            locale.value === 'ru' ? 'ru-RU' : 'en-US',
            { month: 'long', timeZone: 'UTC' },
        ).format(new Date(Date.UTC(2026, index, 1))),
    })),
);
watch(
    () => props.state,
    (state) => {
        if (state) {
            loadGeneration++;
            acceptServerState(state);
            initialReady.value = true;
        }
    },
    { deep: true },
);
async function loadCalendar(): Promise<void> {
    const generation = ++loadGeneration;

    try {
        const result = await pricingRequest('/pricing-presets/season-calendar');

        if (generation !== loadGeneration) {
            return;
        }

        acceptServerState(result.calendar as PricingCalendarState);
        initialReady.value = true;
    } catch (exception) {
        if (generation === loadGeneration) {
            error.value =
                exception instanceof Error
                    ? t(exception.message)
                    : t('Request failed.');
        }
    }
}
onMounted(() => {
    void loadCalendar();
});
async function review(): Promise<void> {
    if (
        busy.value ||
        props.disabled ||
        !initialReady.value ||
        stale.value ||
        !changed.value
    ) {
        return;
    }

    busy.value = true;
    error.value = '';
    status.value = '';
    reviewed.value = {
        calendar: [...draft.value],
    };

    try {
        const result = await pricingRequest(
            '/pricing-presets/season-calendar/preview',
            'POST',
            reviewed.value,
        );
        plan.value = result.data as Plan;
        confirmOpen.value = true;
    } catch (exception) {
        error.value =
            exception instanceof Error
                ? t(exception.message)
                : t('Request failed.');
    } finally {
        busy.value = false;
    }
}
async function apply(): Promise<void> {
    if (busy.value || !plan.value || !reviewed.value) {
        return;
    }

    const selection = reviewed.value;
    const expectedState = plan.value.expected_state;
    busy.value = true;
    error.value = '';

    try {
        const result = await pricingRequest(
            '/pricing-presets/season-calendar',
            'PUT',
            {
                ...selection,
                expected_state: expectedState,
                confirmed: true,
            },
        );
        base.value = [...selection.calendar];
        draft.value = [...base.value];
        calendarState.value = result.calendar as PricingCalendarState;
        emit(
            'saved',
            result.presets as PricingPreset[],
            [...base.value],
            calendarState.value,
        );
        confirmOpen.value = false;
        plan.value = null;
        status.value = t('Season calendar saved.');
    } catch (exception) {
        error.value =
            exception instanceof Error
                ? t(exception.message)
                : t('Request failed.');
        confirmOpen.value = false;
        plan.value = null;
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <div class="space-y-4 py-4" data-season-calendar>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'Choose a season for each month. This one calendar applies to the entire fleet. Existing booking prices stay unchanged.',
                )
            }}
        </p>
        <fieldset
            class="flex flex-wrap gap-2"
            :disabled="busy || disabled || !initialReady"
        >
            <legend class="sr-only">{{ t('Season') }}</legend>
            <label
                v-for="season in pricingSeasons"
                :key="season"
                class="season-brush"
                :class="{ selected: brush === season }"
                ><input
                    v-model="brush"
                    type="radio"
                    name="season-calendar-brush"
                    :value="season"
                />{{ t(pricingSeasonLabels[season]) }}</label
            >
        </fieldset>
        <div
            class="grid grid-cols-2 gap-2 min-[380px]:grid-cols-3 sm:grid-cols-6"
        >
            <button
                v-for="month in months"
                :key="month.index"
                type="button"
                class="season-month"
                :data-season-month="month.index + 1"
                :data-season="draft[month.index]"
                :disabled="
                    busy || disabled || !initialReady || draft.length !== 12
                "
                :aria-label="`${month.label}: ${t(pricingSeasonLabels[draft[month.index]] ?? 'Not set')}`"
                @click="draft[month.index] = brush"
            >
                <strong class="capitalize">{{ month.label }}</strong
                ><span>{{
                    t(pricingSeasonLabels[draft[month.index]] ?? 'Not set')
                }}</span
                ><span
                    v-if="draft[month.index] !== base[month.index]"
                    class="text-xs"
                    >{{ t('Changed') }}</span
                >
            </button>
        </div>
        <p
            v-if="!calendarState.active"
            role="status"
            class="rounded-lg border border-amber-500 p-3 text-sm"
            data-calendar-setup-required
        >
            {{
                t(
                    'Review and activate this global calendar before creating new quotes or saving rates. Previous individual calendars will be retained in history.',
                )
            }}
        </p>
        <p v-if="!initialReady && !error" role="status" class="text-sm">
            {{ t('Loading current global calendar…') }}
        </p>
        <div v-if="stale" class="space-y-2 text-sm" role="alert">
            <p>
                {{
                    t(
                        'The global calendar changed. Your month edits are retained. Review them against the current state before applying.',
                    )
                }}
            </p>
            <Button
                type="button"
                variant="outline"
                :disabled="busy || disabled"
                @click="reviewRetainedMonths"
                >{{ t('Review retained month edits') }}</Button
            ><Button
                type="button"
                variant="outline"
                :disabled="busy || disabled"
                @click="resetMonths"
                >{{ t('Load current months and discard these edits') }}</Button
            >
        </div>
        <p v-if="error" role="alert" class="text-sm text-destructive">
            {{ error }}
        </p>
        <p v-if="status" role="status" class="text-sm">{{ status }}</p>
        <div class="flex flex-wrap gap-2">
            <Button
                type="button"
                :disabled="
                    busy || disabled || !initialReady || stale || !changed
                "
                @click="review"
                >{{
                    calendarState.active
                        ? t('Review season changes')
                        : t('Review and activate global calendar')
                }}</Button
            ><Button
                type="button"
                variant="outline"
                :disabled="
                    busy || disabled || !initialReady || stale || !changed
                "
                @click="resetMonths"
                >{{ t('Reset changes') }}</Button
            >
        </div>
        <Dialog v-model:open="confirmOpen"
            ><DialogContent
                viewport-scroll
                class="duration-[350ms] motion-reduce:animate-none"
                ><DialogHeader
                    ><DialogTitle>{{ t('Apply season calendar?') }}</DialogTitle
                    ><DialogDescription>{{
                        t(
                            'The same month calendar will apply to every preset and vehicle. Previous individual calendars are retained in history. Existing booking prices remain unchanged.',
                        )
                    }}</DialogDescription></DialogHeader
                >
                <dl
                    v-if="plan"
                    class="grid grid-cols-2 gap-3 text-sm"
                    data-season-impact
                >
                    <dt>{{ t('Presets to update') }}</dt>
                    <dd>{{ plan.updated_presets }}</dd>
                    <dt>{{ t('Vehicles to update') }}</dt>
                    <dd>{{ plan.updated_vehicles }}</dd>
                    <dt>{{ t('Legacy vehicles included') }}</dt>
                    <dd>{{ plan.legacy_vehicles }}</dd>
                </dl>
                <div
                    v-if="plan?.divergent_calendars"
                    class="max-h-64 overflow-y-auto rounded-lg border p-3 text-sm"
                    data-divergent-calendars
                >
                    <h3 class="font-medium">
                        {{
                            t(
                                'Previous individual calendars retained in history',
                            )
                        }}
                    </h3>
                    <section
                        v-for="item in retainedCalendars"
                        :key="item.key"
                        class="mt-3 min-w-0"
                        data-retained-calendar
                    >
                        <h4 class="font-medium break-words">
                            {{ t(item.type) }} #{{ item.id }} · {{ item.name }}
                        </h4>
                        <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-2">
                            <div
                                v-for="month in months"
                                :key="month.index"
                                class="flex min-w-0 justify-between gap-2"
                            >
                                <dt class="capitalize">{{ month.label }}</dt>
                                <dd class="min-w-0 text-right break-words">
                                    {{
                                        retainedSeason(
                                            item.stored_calendar,
                                            month.index,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>
                    </section>
                </div>
                <DialogFooter
                    ><Button
                        variant="outline"
                        :disabled="busy"
                        @click="confirmOpen = false"
                        >{{ t('Cancel') }}</Button
                    ><Button :disabled="busy" @click="apply">{{
                        calendarState.active
                            ? t('Apply season calendar')
                            : t('Activate global calendar')
                    }}</Button></DialogFooter
                ></DialogContent
            ></Dialog
        >
    </div>
</template>
<style scoped>
.season-brush {
    display: inline-flex;
    min-height: 44px;
    align-items: center;
    gap: 8px;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: 8px;
    cursor: pointer;
}
.season-brush.selected {
    border-color: var(--primary);
    background: var(--accent);
}
.season-month {
    display: flex;
    min-height: 84px;
    min-width: 0;
    flex-direction: column;
    align-items: start;
    justify-content: center;
    gap: 4px;
    padding: 10px;
    border: 1px solid var(--border);
    border-radius: 8px;
    text-align: left;
    font-size: 13px;
    overflow-wrap: anywhere;
}
.season-month[data-season='high'] {
    border-left: 4px solid #c44b53;
}
.season-month[data-season='middle'] {
    border-left: 4px solid #c29e41;
}
.season-month[data-season='low'] {
    border-left: 4px solid #4ea063;
}
.season-month:hover:not(:disabled) {
    background: var(--accent);
}
.season-month:focus-visible,
.season-brush:focus-within {
    outline: 2px solid var(--primary);
    outline-offset: 3px;
}
.season-brush,
.season-month {
    transition:
        background-color 350ms ease,
        border-color 350ms ease,
        color 350ms ease;
}
@media (prefers-reduced-motion: reduce) {
    .season-brush,
    .season-month {
        transition: none;
    }
}
</style>
