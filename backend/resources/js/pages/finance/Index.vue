<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import FinanceFleetTable from '@/components/finance/FinanceFleetTable.vue';
import type { VehicleRow } from '@/components/finance/FinanceFleetTable.vue';
import FinanceLayout from '@/components/finance/FinanceLayout.vue';
import FinanceAllocation from '@/components/finance/widgets/FinanceAllocation.vue';
import FinanceFleetDays from '@/components/finance/widgets/FinanceFleetDays.vue';
import FinanceKpiCards from '@/components/finance/widgets/FinanceKpiCards.vue';
import FinanceMovers from '@/components/finance/widgets/FinanceMovers.vue';
import FinanceTrendChart from '@/components/finance/widgets/FinanceTrendChart.vue';
import { Button } from '@/components/ui/button';
import { useLocale } from '@/composables/useLocale';
import { financeMoney, financePlain } from '@/lib/finance';

const props = defineProps<{
    report: {
        period: { from: string; to: string; days: number };
        totals: {
            revenue: number;
            upcoming_revenue: number;
            rented_days: number;
            bookings: number;
            maintenance_days: number;
            incidents: number;
            vehicles: number;
            utilization: number;
            average_per_day: number;
            revenue_per_vehicle: number;
            service_cost: number;
            purchases: number;
            expenses: number;
            net: number;
            purchase_total: number;
            payback: number | null;
        };
        vehicles: VehicleRow[];
        months: Array<{
            month: number;
            revenue: number;
            season: string | null;
        }>;
        year: number;
    };
    filters: { from: string; to: string; type: string };
    today: string;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Finance', href: '/finance' }] },
});

const { t, locale } = useLocale();
const filters = reactive({ ...props.filters });

function apply(): void {
    router.get('/finance', filters, {
        preserveScroll: true,
        preserveState: true,
        replace: true,
    });
}

function iso(date: Date): string {
    return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}-${String(date.getUTCDate()).padStart(2, '0')}`;
}

function preset(kind: 'month' | 'previous' | 'year' | 'last12'): void {
    const [year, month] = props.today.split('-').map(Number);
    const ranges = {
        month: [Date.UTC(year, month - 1, 1), Date.UTC(year, month, 0)],
        previous: [Date.UTC(year, month - 2, 1), Date.UTC(year, month - 1, 0)],
        year: [Date.UTC(year, 0, 1), Date.UTC(year, 11, 31)],
        last12: [Date.UTC(year, month - 12, 1), Date.UTC(year, month, 0)],
    };
    filters.from = iso(new Date(ranges[kind][0]));
    filters.to = iso(new Date(ranges[kind][1]));
    apply();
}

const money = (value: number): string => financeMoney(value, locale.value);
const plain = (value: number): string => financePlain(value, locale.value);

// ---- Summary figures
const totals = computed(() => props.report.totals);
const expenseRatio = computed(() =>
    totals.value.revenue > 0
        ? totals.value.expenses / totals.value.revenue
        : null,
);
const gauges = computed(() => [
    {
        key: 'payback',
        label: 'Fleet payback',
        text:
            totals.value.payback === null
                ? '—'
                : `${Math.round(totals.value.payback)}%`,
        share: (totals.value.payback ?? 0) / 100,
        tone: 'income',
    },
    {
        key: 'utilization',
        label: 'Utilisation',
        text: `${Math.round(totals.value.utilization)}%`,
        share: totals.value.utilization / 100,
        tone: 'warm',
    },
    {
        key: 'ratio',
        label: 'Expenses to income',
        text:
            expenseRatio.value === null
                ? '—'
                : `${expenseRatio.value.toFixed(1)}×`,
        share: expenseRatio.value ?? 0,
        tone: 'accent',
    },
]);
// Half-circle gauge: the arc length of a radius-50 semicircle.
const GAUGE_LENGTH = Math.PI * 50;

function gaugeDash(share: number): string {
    const filled = Math.max(0, Math.min(1, share)) * GAUGE_LENGTH;

    return `${filled} ${GAUGE_LENGTH}`;
}

const flowScale = computed(() =>
    Math.max(1, totals.value.revenue, totals.value.expenses),
);
const expenseParts = computed(() =>
    [
        {
            key: 'purchases',
            label: 'New vehicles',
            value: totals.value.purchases,
            tone: 'accent',
        },
        {
            key: 'service',
            label: 'Service',
            value: totals.value.service_cost,
            tone: 'warm',
        },
    ].map((part) => ({
        ...part,
        share:
            totals.value.expenses > 0
                ? (part.value / totals.value.expenses) * 100
                : 0,
    })),
);
const donutStyle = computed(() => {
    if (totals.value.expenses <= 0) {
        return { background: 'var(--fin-line)' };
    }

    const first = expenseParts.value[0].share;

    return {
        background: `conic-gradient(var(--fin-accent) 0 ${first}%, var(--fin-warm) ${first}% 100%)`,
    };
});

const periodLabel = computed(() => {
    const format = (value: string): string =>
        new Intl.DateTimeFormat(locale.value === 'ru' ? 'ru-RU' : 'en-GB', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC',
        }).format(new Date(`${value}T00:00:00Z`));

    return `${format(props.report.period.from)} – ${format(props.report.period.to)}`;
});

const monthScale = computed(() =>
    Math.max(1, ...props.report.months.map((month) => month.revenue)),
);

function monthLetter(month: number): string {
    return new Intl.DateTimeFormat(locale.value === 'ru' ? 'ru-RU' : 'en-US', {
        month: 'narrow',
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(2026, month - 1, 1)))
        .toUpperCase();
}
</script>

<template>
    <Head :title="t('Finance')" />

    <FinanceLayout :title="t('Fleet finance')">
        <template #actions>
            <form class="fin-filters" @submit.prevent="apply">
                <label>
                    {{ t('From') }}
                    <AdminDateInput v-model="filters.from" :max="filters.to" />
                </label>
                <label>
                    {{ t('To') }}
                    <AdminDateInput v-model="filters.to" :min="filters.from" />
                </label>
                <AdminSelect
                    v-model="filters.type"
                    class="w-36"
                    :aria-label="t('Vehicle type')"
                    :options="[
                        { value: 'scooter', label: t('Scooters') },
                        { value: 'car', label: t('Cars') },
                        { value: 'all', label: t('All vehicles') },
                    ]"
                    @update:model-value="apply"
                />
                <Button type="submit">{{ t('Show') }}</Button>
            </form>
        </template>

        <div class="fin-presets">
            <button type="button" @click="preset('month')">
                {{ t('This month') }}
            </button>
            <button type="button" @click="preset('previous')">
                {{ t('Previous month') }}
            </button>
            <button type="button" @click="preset('year')">
                {{ t('This year') }}
            </button>
            <button type="button" @click="preset('last12')">
                {{ t('Last 12 months') }}
            </button>
        </div>

        <FinanceKpiCards
            :totals="totals"
            :months="report.months"
            :period="report.period"
            :year="report.year"
        />

        <div class="fin-grid-3">
            <FinanceTrendChart
                class="fin-span-2"
                :months="report.months"
                :period="report.period"
                :year="report.year"
            />
            <FinanceAllocation :vehicles="report.vehicles" />
        </div>

        <div class="fin-grid" data-finance-summary>
            <section class="fin-card">
                <h2>{{ t('Summary') }}</h2>
                <div class="fin-gauges">
                    <div
                        v-for="gauge in gauges"
                        :key="gauge.key"
                        class="fin-gauge"
                        :data-tone="gauge.tone"
                    >
                        <svg viewBox="0 0 120 68" aria-hidden="true">
                            <path
                                class="fin-gauge-track"
                                d="M10 60 A50 50 0 0 1 110 60"
                            />
                            <path
                                v-if="gauge.share > 0"
                                class="fin-gauge-value"
                                d="M10 60 A50 50 0 0 1 110 60"
                                :stroke-dasharray="gaugeDash(gauge.share)"
                            />
                        </svg>
                        <strong>{{ gauge.text }}</strong>
                        <span>{{ t(gauge.label) }}</span>
                    </div>
                </div>
            </section>

            <section class="fin-card">
                <h2>{{ t('Cash flow') }}</h2>
                <div class="fin-flow">
                    <div class="fin-flow-row">
                        <span>{{ t('Income') }}</span>
                        <strong class="fin-income">{{
                            money(totals.revenue)
                        }}</strong>
                    </div>
                    <div class="fin-bar">
                        <i
                            class="fin-bg-income"
                            :style="{
                                width: `${(totals.revenue / flowScale) * 100}%`,
                            }"
                        />
                    </div>
                    <div class="fin-flow-row">
                        <span>{{ t('Expenses') }}</span>
                        <strong class="fin-expense">{{
                            money(totals.expenses)
                        }}</strong>
                    </div>
                    <div class="fin-bar">
                        <i
                            class="fin-bg-accent"
                            :style="{
                                width: `${(totals.expenses / flowScale) * 100}%`,
                            }"
                        />
                    </div>
                    <div class="fin-flow-row fin-flow-total">
                        <span>{{ t('Net result') }}</span>
                        <strong
                            :class="
                                totals.net < 0 ? 'fin-expense' : 'fin-income'
                            "
                            >{{ money(totals.net) }}</strong
                        >
                    </div>
                </div>
            </section>

            <section class="fin-card">
                <h2>{{ t('Expense structure') }}</h2>
                <div class="fin-structure">
                    <div class="fin-donut" :style="donutStyle">
                        <div>
                            <strong>{{ money(totals.expenses) }}</strong>
                            <span>{{ t('Expenses') }}</span>
                        </div>
                    </div>
                    <ul>
                        <li v-for="part in expenseParts" :key="part.key">
                            <i :class="`fin-bg-${part.tone}`" />
                            <span>{{ t(part.label) }}</span>
                            <strong>{{ plain(part.value) }}</strong>
                            <em>{{ part.share.toFixed(1) }}%</em>
                        </li>
                    </ul>
                </div>
                <p class="fin-note">
                    {{
                        t(
                            'Only purchases and service entered here are counted. Loans, leasing and other costs are not included yet.',
                        )
                    }}
                </p>
            </section>

            <section class="fin-card">
                <h2>
                    {{ t('Income by months') }} · {{ report.year }}
                    <small>{{ t('seasons') }}</small>
                </h2>
                <div class="fin-months">
                    <div
                        v-for="month in report.months"
                        :key="month.month"
                        :title="money(month.revenue)"
                    >
                        <i
                            :data-season="month.season ?? 'none'"
                            :style="{
                                height: `${Math.max(2, (month.revenue / monthScale) * 100)}%`,
                            }"
                        />
                        <span>{{ monthLetter(month.month) }}</span>
                    </div>
                </div>
                <div class="fin-legend">
                    <span><i data-season="high" />{{ t('high season') }}</span>
                    <span
                        ><i data-season="middle" />{{
                            t('middle season')
                        }}</span
                    >
                    <span><i data-season="low" />{{ t('low season') }}</span>
                </div>
            </section>

        </div>

        <div class="fin-grid-3">
            <FinanceFleetDays :totals="totals" :period="report.period" />
            <FinanceMovers
                class="fin-span-2"
                :vehicles="report.vehicles"
                :utilization="totals.utilization"
            />
        </div>

        <div class="fin-grid">
            <FinanceFleetTable
                :vehicles="report.vehicles"
                :totals="totals"
                :today="today"
            />
        </div>

        <footer class="fin-status" data-finance-status>
            <span class="fin-status-dot" />
            {{ t('Data for the period') }}
            {{ periodLabel }}
            <span aria-hidden="true">|</span>
            {{ totals.vehicles }} {{ t('vehicles in the report') }}
        </footer>
    </FinanceLayout>
</template>

<style scoped>
.fin-presets {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.fin-presets button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid var(--fin-line);
    border-radius: 999px;
    background: var(--fin-card);
    padding: 6px 14px;
    color: var(--fin-text);
    font-size: 13px;
    font-weight: 600;
}
.fin-presets button:hover {
    border-color: var(--fin-accent);
}
.fin-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}
.fin-wide {
    grid-column: 1 / -1;
}
.fin-grid-3 {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
}
.fin-span-2 {
    grid-column: span 2;
}
.fin-status {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-status-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--fin-income);
    box-shadow: 0 0 8px var(--fin-income);
}
@media (max-width: 1100px) {
    .fin-grid-3 {
        grid-template-columns: minmax(0, 1fr);
    }
    .fin-span-2 {
        grid-column: auto;
    }
}
.fin-gauges {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin-top: 14px;
}
.fin-gauge {
    display: grid;
    justify-items: center;
    text-align: center;
}
.fin-gauge svg {
    width: 100%;
    max-width: 150px;
}
.fin-gauge path {
    fill: none;
    stroke-width: 11;
    stroke-linecap: round;
}
.fin-gauge-track {
    stroke: var(--fin-line);
}
.fin-gauge[data-tone='income'] .fin-gauge-value {
    stroke: var(--fin-income);
}
.fin-gauge[data-tone='warm'] .fin-gauge-value {
    stroke: var(--fin-warm);
}
.fin-gauge[data-tone='accent'] .fin-gauge-value {
    stroke: var(--fin-accent);
}
.fin-gauge strong {
    margin-top: -30px;
    font-size: 22px;
    font-weight: 700;
}
.fin-gauge span {
    margin-top: 12px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-flow {
    display: grid;
    gap: 8px;
    margin-top: 14px;
}
.fin-flow-row {
    display: flex;
    justify-content: space-between;
    font-size: 14px;
}
.fin-flow-row strong {
    font-size: 16px;
}
.fin-flow-total {
    margin-top: 6px;
    border-top: 1px solid var(--fin-line);
    padding-top: 12px;
}
.fin-structure {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 20px;
    margin-top: 14px;
}
.fin-donut {
    display: grid;
    width: 150px;
    height: 150px;
    flex: none;
    place-items: center;
    border-radius: 50%;
}
.fin-donut > div {
    display: grid;
    width: 104px;
    height: 104px;
    place-content: center;
    border-radius: 50%;
    background: var(--fin-card);
    text-align: center;
}
.fin-donut strong {
    font-size: 17px;
}
.fin-donut span {
    color: var(--fin-muted);
    font-size: 11px;
}
.fin-structure ul {
    display: grid;
    min-width: 200px;
    flex: 1;
    gap: 10px;
}
.fin-structure li {
    display: grid;
    grid-template-columns: 12px 1fr auto 52px;
    align-items: center;
    gap: 10px;
    font-size: 14px;
}
.fin-structure li i {
    width: 12px;
    height: 12px;
    border-radius: 3px;
}
.fin-structure li em {
    color: var(--fin-muted);
    font-style: normal;
    text-align: right;
}
.fin-months {
    display: grid;
    height: 150px;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    gap: 5px;
    margin-top: 14px;
}
.fin-months > div {
    display: grid;
    grid-template-rows: 1fr auto;
    gap: 6px;
    text-align: center;
}
.fin-months i {
    align-self: end;
    border-radius: 5px 5px 2px 2px;
}
.fin-months span {
    color: var(--fin-muted);
    font-size: 11px;
}
@media (max-width: 900px) {
    .fin-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
