<script setup lang="ts">
import { computed } from 'vue';
import { getActiveLocale, useLocale } from '@/composables/useLocale';
import { bookingSourceLabels, formatMoney } from '@/lib/bookings';
import type { BookingSource } from '@/types';

export type DashboardChartsData = {
    fleet_load: { date: string; busy: number; total: number }[];
    months: { month: string; bookings: number; revenue: number }[];
    sources: { source: string; count: number }[];
    currency: string;
};

const props = defineProps<{ charts: DashboardChartsData }>();
const { t } = useLocale();

const intlLocale = computed(() =>
    getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
);

function percent(part: number, whole: number): number {
    return whole > 0 ? Math.round((part / whole) * 100) : 0;
}

const loadDays = computed(() =>
    props.charts.fleet_load.map((day, index) => {
        const date = new Date(`${day.date}T00:00:00Z`);
        const share = percent(day.busy, day.total);

        return {
            ...day,
            share,
            weekday: new Intl.DateTimeFormat(intlLocale.value, {
                weekday: 'short',
                timeZone: 'UTC',
            }).format(date),
            label: new Intl.DateTimeFormat(intlLocale.value, {
                day: 'numeric',
                month: 'short',
                timeZone: 'UTC',
            }).format(date),
            showLabel: index % 7 === 0,
            tone:
                share >= 85
                    ? 'bg-rose-500'
                    : share >= 60
                      ? 'bg-amber-500'
                      : 'bg-emerald-500',
        };
    }),
);

const averageLoad = computed(() => {
    const days = props.charts.fleet_load;

    if (!days.length) {
        return 0;
    }

    return Math.round(
        days.reduce((sum, day) => sum + percent(day.busy, day.total), 0) /
            days.length,
    );
});

const maxRevenue = computed(() =>
    Math.max(1, ...props.charts.months.map((month) => month.revenue)),
);

const months = computed(() =>
    props.charts.months.map((month) => ({
        ...month,
        height: Math.max(
            month.revenue > 0 ? 3 : 0,
            Math.round((month.revenue / maxRevenue.value) * 100),
        ),
        label: new Intl.DateTimeFormat(intlLocale.value, {
            month: 'short',
            timeZone: 'UTC',
        }).format(new Date(`${month.month}-01T00:00:00Z`)),
        year: month.month.slice(0, 4),
    })),
);

const currentMonth = computed(() => props.charts.months.at(-1));

const totalSources = computed(() =>
    props.charts.sources.reduce((sum, source) => sum + source.count, 0),
);

function sourceLabel(source: string): string {
    return t(bookingSourceLabels[source as BookingSource] ?? source);
}
</script>

<template>
    <section
        class="grid gap-4 border-b px-4 py-6 sm:px-6 lg:grid-cols-2 lg:px-8 2xl:grid-cols-3"
        aria-label="Charts"
        data-dashboard-charts
    >
        <article class="rounded-md border p-4" data-chart="fleet-load">
            <header class="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold">{{ t('Fleet load') }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{ t('Busy vehicles for the next 30 days') }}
                    </p>
                </div>
                <p class="text-right">
                    <span class="text-xl font-semibold tabular-nums"
                        >{{ averageLoad }}%</span
                    >
                    <span class="block text-xs text-muted-foreground">{{
                        t('average')
                    }}</span>
                </p>
            </header>
            <div class="flex h-32 items-end gap-[3px]" role="list">
                <div
                    v-for="day in loadDays"
                    :key="day.date"
                    role="listitem"
                    class="group relative flex h-full flex-1 items-end rounded-sm bg-muted/40"
                    :title="`${day.weekday} ${day.label}: ${day.busy} / ${day.total} (${day.share}%)`"
                >
                    <div
                        class="w-full rounded-sm transition-opacity group-hover:opacity-80"
                        :class="day.tone"
                        :style="{ height: `${day.share}%` }"
                    />
                </div>
            </div>
            <div class="mt-2 flex gap-[3px] text-[10px] text-muted-foreground">
                <span
                    v-for="day in loadDays"
                    :key="day.date"
                    class="flex-1 overflow-visible whitespace-nowrap"
                    >{{ day.showLabel ? day.label : '' }}</span
                >
            </div>
            <ul class="mt-3 flex flex-wrap gap-3 text-xs text-muted-foreground">
                <li class="flex items-center gap-1">
                    <span class="size-2 rounded-full bg-emerald-500" />
                    {{ t('under 60%') }}
                </li>
                <li class="flex items-center gap-1">
                    <span class="size-2 rounded-full bg-amber-500" />
                    60–85%
                </li>
                <li class="flex items-center gap-1">
                    <span class="size-2 rounded-full bg-rose-500" />
                    {{ t('85% and more') }}
                </li>
            </ul>
        </article>

        <article class="rounded-md border p-4" data-chart="months">
            <header class="mb-4 flex items-start justify-between gap-3">
                <div>
                    <h2 class="font-semibold">
                        {{ t('Revenue by month') }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Approved, active and completed rentals by start month',
                            )
                        }}
                    </p>
                </div>
                <p v-if="currentMonth" class="text-right">
                    <span class="text-xl font-semibold tabular-nums">{{
                        formatMoney(currentMonth.revenue, charts.currency)
                    }}</span>
                    <span class="block text-xs text-muted-foreground">
                        {{ t('this month') }} · {{ currentMonth.bookings }}
                        {{ t('bookings') }}
                    </span>
                </p>
            </header>
            <div class="flex h-32 items-end gap-1.5" role="list">
                <div
                    v-for="month in months"
                    :key="month.month"
                    role="listitem"
                    class="group flex h-full flex-1 flex-col items-center justify-end gap-1"
                    :title="`${month.label} ${month.year}: ${formatMoney(month.revenue, charts.currency)} · ${month.bookings} ${t('bookings')}`"
                >
                    <span
                        class="text-[10px] text-muted-foreground tabular-nums"
                        >{{ month.bookings || '' }}</span
                    >
                    <div
                        class="w-full rounded-t-sm bg-primary/80 transition-opacity group-hover:opacity-70"
                        :style="{ height: `${month.height}%` }"
                    />
                </div>
            </div>
            <div class="mt-2 flex gap-1.5 text-[10px] text-muted-foreground">
                <span
                    v-for="month in months"
                    :key="month.month"
                    class="flex-1 text-center"
                    >{{ month.label }}</span
                >
            </div>
        </article>

        <article class="rounded-md border p-4" data-chart="sources">
            <header class="mb-4">
                <h2 class="font-semibold">
                    {{ t('Where bookings come from') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ t('Last 90 days') }} · {{ totalSources }}
                    {{ t('bookings') }}
                </p>
            </header>
            <ul v-if="charts.sources.length" class="space-y-3">
                <li v-for="source in charts.sources" :key="source.source">
                    <div class="mb-1 flex justify-between gap-3 text-sm">
                        <span>{{ sourceLabel(source.source) }}</span>
                        <span class="text-muted-foreground tabular-nums"
                            >{{ source.count }} ·
                            {{ percent(source.count, totalSources) }}%</span
                        >
                    </div>
                    <div class="h-2 rounded-full bg-muted">
                        <div
                            class="h-2 rounded-full bg-sky-500"
                            :style="{
                                width: `${percent(source.count, totalSources)}%`,
                            }"
                        />
                    </div>
                </li>
            </ul>
            <p v-else class="text-sm text-muted-foreground">
                {{ t('No bookings yet.') }}
            </p>
        </article>
    </section>
</template>
