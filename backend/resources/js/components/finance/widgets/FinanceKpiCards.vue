<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { financeMoney, financePlain } from '@/lib/finance';
import {
    financeChange,
    financeLatestMonth,
    financeMonthName,
} from '@/lib/financeWidgets';
import type {
    FinanceMonth,
    FinancePeriod,
    FinanceTotals,
} from '@/lib/financeWidgets';

const props = defineProps<{
    totals: FinanceTotals;
    months: FinanceMonth[];
    period: FinancePeriod;
    year: number;
}>();

const { t, locale } = useLocale();
const money = (value: number): string => financeMoney(value, locale.value);
const plain = (value: number): string => financePlain(value, locale.value);

const latest = computed(() => financeLatestMonth(props.period, props.year));
const revenueOf = (month: number): number =>
    props.months.find((item) => item.month === month)?.revenue ?? 0;
const monthChange = computed(() =>
    latest.value > 1
        ? financeChange(revenueOf(latest.value), revenueOf(latest.value - 1))
        : null,
);

// Sparkline over the whole year: a line and the area under it, in a 120 × 40 box.
const sparkline = computed(() => {
    const values = props.months.map((month) => month.revenue);
    const max = Math.max(1, ...values);
    const step = values.length > 1 ? 120 / (values.length - 1) : 0;
    const points = values.map(
        (value, index) =>
            `${(index * step).toFixed(1)},${(38 - (value / max) * 34).toFixed(1)}`,
    );

    return {
        line: points.join(' '),
        area: `0,40 ${points.join(' ')} 120,40`,
    };
});

// The last four months up to the latest one, as small columns (the newest one is lit).
const recent = computed(() => {
    const list: Array<{ month: number; value: number }> = [];

    for (let month = Math.max(1, latest.value - 3); month <= latest.value; month++) {
        list.push({ month, value: revenueOf(month) });
    }

    const max = Math.max(1, ...list.map((item) => item.value));

    return list.map((item) => ({
        ...item,
        label: financeMonthName(item.month, locale.value),
        height: Math.max(6, (item.value / max) * 100),
    }));
});

const margin = computed(() =>
    props.totals.revenue > 0
        ? (props.totals.net / props.totals.revenue) * 100
        : null,
);
const averageLength = computed(() =>
    props.totals.bookings > 0
        ? props.totals.rented_days / props.totals.bookings
        : null,
);
const UTIL_SEGMENTS = 24;
const utilSegments = computed(() =>
    Math.round((Math.min(100, props.totals.utilization) / 100) * UTIL_SEGMENTS),
);

function signed(value: number): string {
    return `${value > 0 ? '+' : value < 0 ? '−' : ''}${Math.abs(value).toFixed(1)}%`;
}
</script>

<template>
    <div class="fin-kpis" data-finance-kpis>
        <section class="fin-card fin-kpi">
            <header>
                <span class="fin-kpi-icon" data-tone="income">฿</span>
                <span class="fin-kpi-title">{{ t('Income') }}</span>
            </header>
            <strong class="fin-kpi-value">{{ money(totals.revenue) }}</strong>
            <div class="fin-kpi-meta">
                <span
                    v-if="monthChange !== null"
                    class="fin-chip"
                    :data-trend="monthChange >= 0 ? 'up' : 'down'"
                    >{{ monthChange >= 0 ? '▲' : '▼' }}
                    {{ signed(monthChange) }}</span
                >
                <small>{{ t('to the previous month') }}</small>
            </div>
            <svg
                class="fin-kpi-spark"
                viewBox="0 0 120 40"
                preserveAspectRatio="none"
                aria-hidden="true"
            >
                <polygon :points="sparkline.area" />
                <polyline :points="sparkline.line" />
            </svg>
            <p class="fin-kpi-foot">
                {{ t('Still expected') }}:
                <b>{{ money(totals.upcoming_revenue) }}</b>
            </p>
        </section>

        <section class="fin-card fin-kpi">
            <header>
                <span class="fin-kpi-icon" data-tone="accent">Σ</span>
                <span class="fin-kpi-title">{{ t('Net result') }}</span>
            </header>
            <strong
                class="fin-kpi-value"
                :class="totals.net < 0 ? 'fin-expense' : undefined"
                >{{ money(totals.net) }}</strong
            >
            <div class="fin-kpi-meta">
                <span
                    v-if="margin !== null"
                    class="fin-chip"
                    :data-trend="margin >= 0 ? 'up' : 'down'"
                    >{{ margin.toFixed(1) }}%</span
                >
                <small>{{ t('margin') }}</small>
            </div>
            <div class="fin-kpi-split" aria-hidden="true">
                <i
                    class="fin-bg-income"
                    :style="{ flexGrow: Math.max(totals.net, 0) || 0.0001 }"
                />
                <i
                    class="fin-bg-accent"
                    :style="{ flexGrow: totals.expenses || 0.0001 }"
                />
            </div>
            <p class="fin-kpi-foot">
                {{ t('Expenses') }}: <b>{{ money(totals.expenses) }}</b>
            </p>
        </section>

        <section class="fin-card fin-kpi">
            <header>
                <span class="fin-kpi-icon" data-tone="warm">%</span>
                <span class="fin-kpi-title">{{ t('Utilisation') }}</span>
            </header>
            <strong class="fin-kpi-value"
                >{{ Math.round(totals.utilization) }}%</strong
            >
            <div class="fin-kpi-meta">
                <span class="fin-chip" data-trend="flat">{{
                    plain(totals.bookings)
                }}</span>
                <small>{{ t('bookings') }}</small>
            </div>
            <div class="fin-segments" aria-hidden="true">
                <i
                    v-for="index in UTIL_SEGMENTS"
                    :key="index"
                    :data-on="index <= utilSegments ? '' : undefined"
                />
            </div>
            <p class="fin-kpi-foot">
                {{ plain(totals.rented_days) }} {{ t('rental days') }}
                <template v-if="averageLength !== null">
                    · ≈ {{ averageLength.toFixed(1) }} {{ t('d. per booking') }}
                </template>
            </p>
        </section>

        <section class="fin-card fin-kpi">
            <header>
                <span class="fin-kpi-icon" data-tone="income">⌁</span>
                <span class="fin-kpi-title">{{ t('Per day') }}</span>
            </header>
            <div class="fin-kpi-columns-wrap">
                <div>
                    <strong class="fin-kpi-value">{{
                        money(totals.average_per_day)
                    }}</strong>
                    <p class="fin-kpi-foot">
                        {{ t('Per vehicle') }}:
                        <b>{{ money(totals.revenue_per_vehicle) }}</b>
                    </p>
                </div>
                <div class="fin-kpi-columns" aria-hidden="true">
                    <div v-for="item in recent" :key="item.month">
                        <i
                            :style="{ height: `${item.height}%` }"
                            :data-on="
                                item.month === latest ? '' : undefined
                            "
                        />
                        <span>{{ item.label }}</span>
                    </div>
                </div>
            </div>
        </section>
    </div>
</template>

<style scoped>
.fin-kpis {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}
.fin-kpi {
    display: flex;
    flex-direction: column;
    gap: 8px;
    overflow: hidden;
}
.fin-kpi header {
    display: flex;
    align-items: center;
    gap: 10px;
}
.fin-kpi-icon {
    display: grid;
    width: 30px;
    height: 30px;
    flex: none;
    place-items: center;
    border-radius: 50%;
    color: #fff;
    font-size: 14px;
    font-weight: 700;
}
.fin-kpi-icon[data-tone='income'] {
    background: var(--fin-income);
}
.fin-kpi-icon[data-tone='accent'] {
    background: var(--fin-accent);
}
.fin-kpi-icon[data-tone='warm'] {
    background: var(--fin-warm);
}
.fin-kpi-title {
    color: var(--fin-muted);
    font-size: 13px;
    font-weight: 600;
}
.fin-kpi-value {
    font-size: 26px;
    font-weight: var(--fin-figure-weight, 700);
    letter-spacing: -0.01em;
    line-height: 1.1;
}
.fin-kpi-meta {
    display: flex;
    align-items: center;
    gap: 8px;
}
.fin-kpi-meta small {
    color: var(--fin-muted);
    font-size: 11px;
}
.fin-kpi-foot {
    margin-top: auto;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-kpi-foot b {
    color: var(--fin-text);
    font-weight: 600;
}
.fin-kpi-spark {
    width: 100%;
    height: 44px;
}
.fin-kpi-spark polyline {
    fill: none;
    stroke: var(--fin-chart-line, var(--fin-income));
    stroke-width: 2;
    stroke-linejoin: round;
    vector-effect: non-scaling-stroke;
    filter: var(--fin-line-glow, none);
}
.fin-kpi-spark polygon {
    fill: var(--fin-chart-area, color-mix(in srgb, var(--fin-income) 18%, transparent));
}
.fin-kpi-split {
    display: flex;
    height: 10px;
    gap: 3px;
    margin: 17px 0;
}
.fin-kpi-split i {
    border-radius: 999px;
}
.fin-segments {
    display: grid;
    grid-template-columns: repeat(24, minmax(0, 1fr));
    gap: 3px;
    margin: 14px 0;
}
.fin-segments i {
    height: 16px;
    border-radius: 2px;
    background: var(--fin-track, var(--fin-line));
}
.fin-segments i[data-on] {
    background: var(--fin-warm);
}
.fin-kpi-columns-wrap {
    display: flex;
    flex: 1;
    align-items: flex-end;
    justify-content: space-between;
    gap: 12px;
}
.fin-kpi-columns-wrap > div:first-child {
    display: grid;
    gap: 8px;
}
.fin-kpi-columns {
    display: flex;
    height: 92px;
    align-items: stretch;
    gap: 6px;
}
.fin-kpi-columns > div {
    display: grid;
    width: 22px;
    grid-template-rows: 1fr auto;
    gap: 4px;
    text-align: center;
}
.fin-kpi-columns i {
    align-self: end;
    border-radius: 4px;
    background: var(--fin-bar-idle, var(--fin-line));
}
.fin-kpi-columns i[data-on] {
    background: var(--fin-bar-hot, var(--fin-accent));
    box-shadow: var(--fin-glow, 0 0 0) color-mix(in srgb, var(--fin-accent) 60%, transparent);
}
.fin-kpi-columns span {
    color: var(--fin-muted);
    font-size: 10px;
}
@media (max-width: 1200px) {
    .fin-kpis {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 640px) {
    .fin-kpis {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
