<script setup lang="ts">
import {
    Bike,
    Car,
    Gauge,
    Receipt,
    TrendingDown,
    TrendingUp,
    Wallet,
} from '@lucide/vue';
import { computed } from 'vue';
import type { DashboardChartsData } from '@/components/dashboard/DashboardCharts.vue';
import { getActiveLocale, useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/bookings';

const props = defineProps<{
    charts: DashboardChartsData;
    fleetByType: Array<{ type: string; total: number; free: number }>;
}>();

const { t } = useLocale();

function percent(part: number, whole: number): number {
    return whole > 0 ? Math.round((part / whole) * 100) : 0;
}

const thisMonth = computed(
    () => props.charts.months[props.charts.months.length - 1],
);
const lastMonth = computed(
    () => props.charts.months[props.charts.months.length - 2],
);

const monthName = computed(() =>
    thisMonth.value
        ? new Intl.DateTimeFormat(
              getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
              { month: 'long', timeZone: 'UTC' },
          ).format(new Date(`${thisMonth.value.month}-01T00:00:00Z`))
        : '',
);

const revenueChange = computed(() => {
    if (!thisMonth.value || !lastMonth.value || lastMonth.value.revenue <= 0) {
        return null;
    }

    return Math.round(
        ((thisMonth.value.revenue - lastMonth.value.revenue) /
            lastMonth.value.revenue) *
            100,
    );
});

const averageCheck = computed(() =>
    thisMonth.value && thisMonth.value.bookings > 0
        ? Math.round(thisMonth.value.revenue / thisMonth.value.bookings)
        : 0,
);

const loadToday = computed(() => {
    const day = props.charts.fleet_load[0];

    return day ? percent(day.busy, day.total) : 0;
});

const loadWeek = computed(() => {
    const days = props.charts.fleet_load.slice(0, 7);

    if (!days.length) {
        return 0;
    }

    return Math.round(
        days.reduce((sum, day) => sum + percent(day.busy, day.total), 0) /
            days.length,
    );
});

function loadTone(share: number): string {
    return share >= 85
        ? 'text-rose-600'
        : share >= 60
          ? 'text-amber-600'
          : 'text-emerald-600';
}
</script>

<template>
    <section
        class="grid border-b sm:grid-cols-2 xl:grid-cols-4"
        data-dashboard-kpis
    >
        <div class="border-b px-4 py-4 sm:border-r lg:px-6 xl:border-b-0">
            <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <Wallet class="size-3.5" />
                {{ t('Revenue in :month', { month: monthName }) }}
            </p>
            <p class="mt-1 text-xl font-semibold tabular-nums">
                {{ formatMoney(thisMonth?.revenue ?? 0, charts.currency) }}
            </p>
            <p
                v-if="revenueChange !== null"
                class="mt-0.5 flex items-center gap-1 text-xs tabular-nums"
                :class="
                    revenueChange >= 0 ? 'text-emerald-600' : 'text-rose-600'
                "
            >
                <component
                    :is="revenueChange >= 0 ? TrendingUp : TrendingDown"
                    class="size-3.5"
                />
                {{ revenueChange > 0 ? '+' : '' }}{{ revenueChange }}%
                <span class="text-muted-foreground">{{
                    t('vs last month (:amount)', {
                        amount: formatMoney(
                            lastMonth?.revenue ?? 0,
                            charts.currency,
                        ),
                    })
                }}</span>
            </p>
        </div>
        <div class="border-b px-4 py-4 lg:px-6 xl:border-r xl:border-b-0">
            <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <Receipt class="size-3.5" />
                {{ t('Average booking') }}
            </p>
            <p class="mt-1 text-xl font-semibold tabular-nums">
                {{ formatMoney(averageCheck, charts.currency) }}
            </p>
            <p class="mt-0.5 text-xs text-muted-foreground tabular-nums">
                {{
                    t('Bookings this month: :count', {
                        count: thisMonth?.bookings ?? 0,
                    })
                }}
            </p>
        </div>
        <div class="border-b px-4 py-4 sm:border-r sm:border-b-0 lg:px-6">
            <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <Gauge class="size-3.5" />
                {{ t('Fleet load') }}
            </p>
            <p
                class="mt-1 text-xl font-semibold tabular-nums"
                :class="loadTone(loadToday)"
            >
                {{ loadToday }}%
                <span class="text-sm font-normal text-muted-foreground">{{
                    t('today')
                }}</span>
            </p>
            <p class="mt-0.5 text-xs text-muted-foreground tabular-nums">
                {{ t('Next 7 days: :percent%', { percent: loadWeek }) }}
            </p>
        </div>
        <div class="px-4 py-4 lg:px-6">
            <p class="text-xs text-muted-foreground">
                {{ t('Free today by type') }}
            </p>
            <div class="mt-1.5 flex flex-wrap gap-x-5 gap-y-1">
                <p
                    v-for="row in fleetByType"
                    :key="row.type"
                    class="flex items-center gap-1.5 tabular-nums"
                    :data-free-type="row.type"
                >
                    <component
                        :is="row.type === 'car' ? Car : Bike"
                        class="size-4 text-muted-foreground"
                    />
                    <span class="text-xl font-semibold">{{ row.free }}</span>
                    <span class="text-sm text-muted-foreground"
                        >/ {{ row.total }} {{ t(row.type) }}</span
                    >
                </p>
                <p
                    v-if="fleetByType.length === 0"
                    class="text-sm text-muted-foreground"
                >
                    —
                </p>
            </div>
        </div>
    </section>
</template>
