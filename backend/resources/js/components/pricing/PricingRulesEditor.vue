<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PerDayHint from '@/components/pricing/PerDayHint.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale } from '@/composables/useLocale';
import {
    pricingSeasons,
    pricingTiers,
    pricingTierDays,
    pricingTierLabels,
    pricingSeasonLabels,
} from '@/lib/pricingTools';
import type {
    PricingCalculationSettings,
    PricingInterpolationMode,
} from '@/types';

const settings = defineModel<PricingCalculationSettings>({ required: true });
const props = defineProps<{
    disabled?: boolean;
    errors?: Record<string, string>;
    autoMatrix?: Record<string, number[]> | null;
    previewPending?: boolean;
    autoLongTotal?: number | null;
    prices?: Record<string, Record<string, number | string>>;
}>();
const error = (field: string) =>
    props.errors?.['calculation_settings.' + field];
const auto = (day: number) =>
    props.autoMatrix?.[overrideSeason.value]?.[day - 1];
const emit = defineEmits<{
    recalculate: [];
    previewPeriod: [
        period: { days: number; season: 'high' | 'middle' | 'low' },
    ];
}>();
const { t, locale } = useLocale();
const modeOptions: {
    value: PricingInterpolationMode;
    label: string;
    description: string;
}[] = [
    {
        value: 'linear',
        label: 'Linear between packages',
        description:
            'Every extra day adds the same amount until the next package price is reached.',
    },
    {
        value: 'delayed',
        label: 'Delayed discount',
        description:
            'The first extra days cost the full package daily rate, then the price moves evenly to the next package.',
    },
    {
        value: 'daily_rate',
        label: 'Smooth daily rate',
        description:
            'The price per day decreases evenly from one package daily rate to the next.',
    },
    {
        value: 'package_rate',
        label: 'Package daily rate',
        description:
            'Each extra day costs the daily rate of the previous package, never more than the next package.',
    },
    {
        value: 'late_discount',
        label: 'Late discount (curve)',
        description:
            'Extra days are expensive at first and get cheaper closer to the next package.',
    },
    {
        value: 'early_discount',
        label: 'Early discount (curve)',
        description:
            'The first extra days are cheap; the price climbs faster closer to the next package.',
    },
];
const selectedMode = computed(() =>
    modeOptions.find((option) => option.value === settings.value.rules.mode),
);
const overrideSeason = ref<'high' | 'middle' | 'low'>('high');
const overrideDay = ref(32);
watch(
    [overrideDay, overrideSeason],
    () =>
        emit('previewPeriod', {
            days: overrideDay.value,
            season: overrideSeason.value,
        }),
    { immediate: true },
);
function fieldLabel(field: string): string {
    const override =
        /^calculation_settings\.dayOverrides\.(high|middle|low):(\d+)$/.exec(
            field,
        );

    if (override) {
        return `${t(pricingSeasonLabels[override[1] as 'high' | 'middle' | 'low'])} · ${override[2]} ${t('days')}: ${t('Total, THB')}`;
    }

    const rules: Record<string, string> = {
        step: 'Rounding increment, THB',
        mode: 'Interpolation mode',
        holdDays: 'Days before discount starts',
        monthlyStart: 'Monthly rate start day',
        cap: 'Cap at next package',
        avg: 'Check average daily rate',
        monthly: 'Apply monthly rate early',
    };
    const rule = /^calculation_settings\.rules\.(.+)$/.exec(field);

    if (rule) {
        return t(rules[rule[1]] ?? 'Calculation rules');
    }

    return t(
        field.includes('seasonCalendar')
            ? 'Global season calendar'
            : field.includes('discounts')
              ? 'Discount, %'
              : field.includes('roundSteps')
                ? 'Rounding, THB'
                : 'Calculation rules',
    );
}
function fieldMessage(field: string, message: string): string {
    return message.replaceAll(field, fieldLabel(field));
}
const months = computed(() =>
    Array.from({ length: 12 }, (_, index) =>
        new Date(2026, index, 1).toLocaleDateString(
            locale.value === 'ru' ? 'ru-RU' : 'en-US',
            { month: 'long' },
        ),
    ),
);
function override(day: number, event: Event): void {
    const value = (event.target as HTMLInputElement).value;
    const key = `${overrideSeason.value}:${day}`;

    if (value === '') {
        delete settings.value.dayOverrides[key];
    } else {
        settings.value.dayOverrides[key] = Number(value);
    }
}
</script>

<template>
    <section class="space-y-5 rounded-lg border p-4">
        <h3 class="font-semibold">{{ t('Calculation rules') }}</h3>
        <div class="grid gap-4 sm:grid-cols-3">
            <label
                >{{ t('Interpolation mode')
                }}<AdminSelect
                    v-model="settings.rules.mode"
                    :disabled="disabled"
                    :options="
                        modeOptions.map((option) => ({
                            value: option.value,
                            label: t(option.label),
                        }))
                    "
                /><span
                    v-if="selectedMode"
                    class="mt-1 block text-xs text-muted-foreground"
                    data-mode-description
                    >{{ t(selectedMode.description) }}</span
                ></label
            >
            <label
                >{{ t('Rounding increment, THB')
                }}<Input
                    v-model.number="settings.rules.step"
                    type="number"
                    min="1"
                    max="100000"
                    :disabled="disabled" /><InputError
                    :message="error('rules.step')"
            /></label>
            <label
                >{{ t('Days before discount starts')
                }}<Input
                    v-model.number="settings.rules.holdDays"
                    type="number"
                    min="0"
                    max="30"
                    :disabled="
                        disabled || settings.rules.mode !== 'delayed'
                    " /><span
                    v-if="settings.rules.mode !== 'delayed'"
                    class="mt-1 block text-xs text-muted-foreground"
                    >{{ t('Used only by Delayed discount.') }}</span
                ><InputError :message="error('rules.holdDays')"
            /></label>
            <label
                ><input
                    v-model="settings.rules.cap"
                    type="checkbox"
                    :disabled="disabled"
                />
                {{ t('Cap at next package') }}</label
            >
            <label
                ><input
                    v-model="settings.rules.avg"
                    type="checkbox"
                    :disabled="disabled"
                />
                {{ t('Check average daily rate') }}</label
            >
            <label
                ><input
                    v-model="settings.rules.monthly"
                    type="checkbox"
                    :disabled="disabled"
                />
                {{ t('Apply monthly rate early') }}</label
            >
            <label
                >{{ t('Monthly rate start day')
                }}<Input
                    v-model.number="settings.rules.monthlyStart"
                    type="number"
                    min="1"
                    max="30"
                    :disabled="disabled" /><InputError
                    :message="error('rules.monthlyStart')"
            /></label>
        </div>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'Package totals remain exact. Intermediate days use interpolation and the selected rounding increment. A full calendar month uses the monthly rate.',
                )
            }}
        </p>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'The rounding increment applies to the automatic total, not the average per day.',
                )
            }}
        </p>
        <h3 class="font-semibold">
            {{ t('Seasonal discounts and package rounding') }}
        </h3>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'These increments round linked middle- and low-season packages. High-season packages are entered exactly.',
                )
            }}
        </p>
        <div class="flex flex-wrap gap-4">
            <label
                ><input
                    v-model="settings.prefs.linkMiddle"
                    type="checkbox"
                    :disabled="disabled"
                    @change="emit('recalculate')"
                />
                {{ t('Calculate middle season from high season') }}</label
            >
            <label
                ><input
                    v-model="settings.prefs.linkLow"
                    type="checkbox"
                    :disabled="disabled"
                    @change="emit('recalculate')"
                />
                {{ t('Calculate low season from high season') }}</label
            >
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[700px] text-sm">
                <thead>
                    <tr>
                        <th>{{ t('Season') }}</th>
                        <th v-for="tier in pricingTiers" :key="tier">
                            {{ t(pricingTierLabels[tier]) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="season in pricingSeasons" :key="season">
                        <th>{{ t(pricingSeasonLabels[season]) }}</th>
                        <td
                            v-for="(tier, index) in pricingTiers"
                            :key="tier"
                            class="p-2"
                        >
                            <label class="text-xs"
                                >{{ t('Rounding, THB') }}
                                <div class="relative">
                                    <Input
                                        v-model.number="
                                            settings.prefs.roundSteps[season][
                                                index
                                            ]
                                        "
                                        class="pr-20"
                                        type="number"
                                        min="1"
                                        max="100000"
                                        :disabled="
                                            disabled ||
                                            season === 'high' ||
                                            !settings.prefs[
                                                season === 'middle'
                                                    ? 'linkMiddle'
                                                    : 'linkLow'
                                            ]
                                        "
                                        :aria-label="`${t(pricingSeasonLabels[season])} ${t(pricingTierLabels[tier])} ${t('Rounding, THB')}`"
                                        @change="emit('recalculate')"
                                    /><PerDayHint
                                        :total="prices?.[season]?.[tier]"
                                        :days="pricingTierDays[tier]"
                                    /></div
                            ></label>
                            <label v-if="season !== 'high'" class="text-xs"
                                >{{ t('Discount, %')
                                }}<Input
                                    v-model.number="
                                        settings.prefs.discounts[season][index]
                                    "
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.1"
                                    :disabled="
                                        disabled ||
                                        !settings.prefs[
                                            season === 'middle'
                                                ? 'linkMiddle'
                                                : 'linkLow'
                                        ]
                                    "
                                    :aria-label="`${t(pricingSeasonLabels[season])} ${t(pricingTierLabels[tier])} ${t('Discount, %')}`"
                                    @change="emit('recalculate')"
                            /></label>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <h3 class="font-semibold">{{ t('Global season calendar') }}</h3>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'Months and seasons are shared by the entire fleet. Edit them in the global calendar, not in an individual preset.',
                )
            }}
        </p>
        <dl class="grid gap-3 sm:grid-cols-3 lg:grid-cols-4">
            <div v-for="(month, index) in months" :key="month" class="text-sm">
                <dt>{{ month }}</dt>
                <dd>
                    {{
                        t(
                            pricingSeasonLabels[
                                settings.prefs.seasonCalendar[index]
                            ] ?? 'Not set',
                        )
                    }}
                </dd>
            </div>
        </dl>
        <h3 class="font-semibold">{{ t('Daily price overrides') }}</h3>
        <div class="flex items-center gap-3">
            <AdminSelect
                v-model="overrideSeason"
                :options="
                    pricingSeasons.map((s) => ({
                        value: s,
                        label: t(pricingSeasonLabels[s]),
                    }))
                "
                :aria-label="t('Season')"
            /><Button
                type="button"
                variant="outline"
                :disabled="disabled"
                @click="
                    Object.keys(settings.dayOverrides)
                        .filter((k) => k.startsWith(overrideSeason + ':'))
                        .forEach((k) => delete settings.dayOverrides[k])
                "
                >{{ t('Reset season overrides') }}</Button
            >
        </div>
        <p class="text-sm text-muted-foreground">
            {{
                t(
                    'Leave an override empty to use the formula. Overrides for days 30 and 31 also set calendar-month and preliminary-month rates respectively.',
                )
            }}
        </p>
        <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
            <label
                v-for="day in 31"
                :key="`${overrideSeason}:${day}`"
                class="text-xs"
                >{{ day }} {{ t('days') }}
                <div class="relative">
                    <Input
                        :model-value="
                            settings.dayOverrides[`${overrideSeason}:${day}`] ??
                            ''
                        "
                        class="pr-20"
                        type="number"
                        min="0"
                        max="100000000"
                        :disabled="disabled"
                        :placeholder="t('Auto')"
                        :aria-label="`${day} ${t('days')}: ${t('Total, THB')}`"
                        :aria-invalid="
                            Boolean(
                                error(
                                    'dayOverrides.' +
                                        overrideSeason +
                                        ':' +
                                        day,
                                ),
                            )
                        "
                        @input="override(day, $event)"
                    /><PerDayHint
                        :total="
                            settings.dayOverrides[`${overrideSeason}:${day}`] ??
                            auto(day)
                        "
                        :days="day"
                    />
                </div>
                <span
                    class="mt-1 block text-muted-foreground"
                    :data-auto-day="day"
                    >{{
                        previewPending
                            ? t('Calculating…')
                            : auto(day) == null
                              ? t('Auto: not available')
                              : t('Auto: :total THB total', {
                                    total: new Intl.NumberFormat(
                                        locale === 'ru' ? 'ru-RU' : 'en-US',
                                    ).format(auto(day)!),
                                })
                    }}</span
                ><InputError
                    :message="
                        error('dayOverrides.' + overrideSeason + ':' + day)
                    "
            /></label>
        </div>
        <p
            v-if="
                Object.keys(settings.dayOverrides).some(
                    (k) => Number(k.split(':')[1]) > 31,
                )
            "
            class="text-sm text-muted-foreground"
        >
            {{
                t(
                    'Long-period overrides are retained in this preset and its JSON export.',
                )
            }}
        </p>
        <div class="grid gap-3 sm:grid-cols-2">
            <label class="text-sm"
                >{{ t('Long-period override day')
                }}<Input
                    v-model.number="overrideDay"
                    type="number"
                    min="1"
                    max="365"
                    :disabled="disabled" /></label
            ><label class="text-sm"
                >{{ t('Long-period override, THB') }}
                <div class="relative">
                    <Input
                        class="pr-20"
                        :model-value="
                            settings.dayOverrides[
                                `${overrideSeason}:${overrideDay}`
                            ] ?? ''
                        "
                        type="number"
                        min="0"
                        max="100000000"
                        :disabled="
                            disabled ||
                            !Number.isInteger(overrideDay) ||
                            overrideDay < 1 ||
                            overrideDay > 365
                        "
                        :placeholder="t('Auto')"
                        :aria-invalid="
                            Boolean(
                                error(
                                    'dayOverrides.' +
                                        overrideSeason +
                                        ':' +
                                        overrideDay,
                                ),
                            )
                        "
                        @input="override(overrideDay, $event)"
                    /><PerDayHint
                        :total="
                            settings.dayOverrides[
                                `${overrideSeason}:${overrideDay}`
                            ] ?? autoLongTotal
                        "
                        :days="overrideDay"
                    />
                </div>
                <span
                    class="mt-1 block text-xs text-muted-foreground"
                    data-auto-long-period
                    >{{
                        previewPending
                            ? t('Calculating…')
                            : autoLongTotal == null
                              ? t('Auto: not available')
                              : t('Auto: :total THB total', {
                                    total: new Intl.NumberFormat(
                                        locale === 'ru' ? 'ru-RU' : 'en-US',
                                    ).format(autoLongTotal),
                                })
                    }}</span
                ><InputError
                    :message="
                        error(
                            'dayOverrides.' +
                                overrideSeason +
                                ':' +
                                overrideDay,
                        )
                    "
            /></label>
        </div>
        <ul
            v-if="
                Object.keys(errors ?? {}).some((key) =>
                    key.startsWith('calculation_settings.'),
                )
            "
            class="space-y-1 text-sm text-destructive"
            role="alert"
        >
            <li
                v-for="(message, field) in errors"
                :key="field"
                :data-error-field="field"
                v-show="field.startsWith('calculation_settings.')"
            >
                <span class="font-medium">{{ fieldLabel(field) }}:</span>
                {{ fieldMessage(field, message) }}
            </li>
        </ul>
    </section>
</template>
