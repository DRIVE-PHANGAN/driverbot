<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ChevronDown, Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import ColorSchemeManager from '@/components/ColorSchemeManager.vue';
import { Button } from '@/components/ui/button';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import {
    readDisplayPreference,
    saveDisplayPreference,
} from '@/lib/displayPreferences';

type ServiceRecord = {
    id: number;
    date: string;
    description: string;
    cost: number;
};

type VehicleRow = {
    id: number;
    name: string;
    code: string;
    icon_url: string | null;
    type: string;
    is_active: boolean;
    revenue: number;
    upcoming_revenue: number;
    rented_days: number;
    bookings: number;
    maintenance_days: number;
    incidents: number;
    utilization: number;
    average_per_day: number;
    service_cost: number;
    net: number;
    purchase_price: number | null;
    purchased_on: string | null;
    purchased_in_period: boolean;
    lifetime_revenue: number;
    lifetime_service_cost: number;
    payback: number | null;
    service_records: ServiceRecord[];
};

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
const { canDeleteRecords } = useAdminCapabilities();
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

function money(value: number): string {
    const amount = new Intl.NumberFormat(
        locale.value === 'ru' ? 'ru-RU' : 'en-US',
        { maximumFractionDigits: 0 },
    ).format(Math.abs(value));

    return `${value < 0 ? '−' : ''}฿${amount}`;
}

function plain(value: number): string {
    return new Intl.NumberFormat(locale.value === 'ru' ? 'ru-RU' : 'en-US', {
        maximumFractionDigits: 0,
    }).format(value);
}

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

function paybackTone(payback: number): string {
    if (payback >= 100) {
        return 'income';
    }

    return payback >= 50 ? 'warm' : 'accent';
}

// ---- Vehicle drill-in
const openId = ref<number | null>(null);
const purchase = reactive({ price: '', date: '' });
const service = reactive({ date: '', description: '', cost: '' });
const formErrors = ref<Record<string, string>>({});
const saving = ref(false);

function toggle(vehicle: VehicleRow): void {
    formErrors.value = {};

    if (openId.value === vehicle.id) {
        openId.value = null;

        return;
    }

    openId.value = vehicle.id;
    purchase.price =
        vehicle.purchase_price === null ? '' : String(vehicle.purchase_price);
    purchase.date = vehicle.purchased_on ?? '';
    service.date = props.today;
    service.description = '';
    service.cost = '';
}

const requestOptions = {
    preserveScroll: true,
    preserveState: true,
    onStart: () => {
        saving.value = true;
        formErrors.value = {};
    },
    onError: (errors: Record<string, string>) => {
        formErrors.value = errors;
    },
    onFinish: () => {
        saving.value = false;
    },
};

function savePurchase(vehicle: VehicleRow): void {
    router.put(
        `/finance/vehicles/${vehicle.id}/purchase`,
        {
            purchase_price_thb:
                purchase.price === '' ? null : Number(purchase.price),
            purchased_on: purchase.date === '' ? null : purchase.date,
        },
        requestOptions,
    );
}

function addService(vehicle: VehicleRow): void {
    router.post(
        `/finance/vehicles/${vehicle.id}/service-records`,
        {
            performed_on: service.date,
            description: service.description,
            cost_thb: service.cost === '' ? null : Number(service.cost),
        },
        {
            ...requestOptions,
            onSuccess: () => {
                service.description = '';
                service.cost = '';
            },
        },
    );
}

function removeService(record: ServiceRecord): void {
    if (!window.confirm(t('Delete this service record?'))) {
        return;
    }

    router.delete(`/finance/service-records/${record.id}`, requestOptions);
}

// ---- Dashboard colours: a personal display preference saved in the administrator's account.
const PALETTE_KEY = 'finance_palette';
const paletteControls = [
    { key: 'bg', label: 'Background' },
    { key: 'card', label: 'Cards' },
    { key: 'text', label: 'Text' },
    { key: 'muted', label: 'Secondary text' },
    { key: 'line', label: 'Grid lines' },
    { key: 'accent', label: 'Accent' },
    { key: 'income', label: 'Income colour' },
    { key: 'expense', label: 'Expense colour' },
    { key: 'warm', label: 'Warm colour' },
] as const;
type PaletteKey = (typeof paletteControls)[number]['key'];
const emptyPalette = (): Record<PaletteKey, string> => ({
    bg: '',
    card: '',
    text: '',
    muted: '',
    line: '',
    accent: '',
    income: '',
    expense: '',
    warm: '',
});
// An empty colour follows the built-in warm scheme of the current admin theme.
const palette = ref<Record<PaletteKey, string>>(emptyPalette());
const schemeColors = ref<Record<PaletteKey, string>>(emptyPalette());
const root = ref<HTMLElement | null>(null);
const paletteStyle = computed(() => {
    const style: Record<string, string> = {};

    for (const { key } of paletteControls) {
        if (palette.value[key] !== '') {
            style[`--fin-${key}`] = palette.value[key];
        }
    }

    return style;
});

function readSchemeColors(): void {
    if (!root.value) {
        return;
    }

    // Read the scheme without the personal overrides applied on the element itself.
    const probe = document.createElement('div');
    probe.className = 'finance-page';
    probe.style.display = 'none';
    root.value.parentElement?.appendChild(probe);
    const computedStyle = window.getComputedStyle(probe);

    for (const { key } of paletteControls) {
        schemeColors.value[key] = computedStyle
            .getPropertyValue(`--fin-${key}`)
            .trim();
    }

    probe.remove();
}

function setPaletteColor(key: PaletteKey, event: Event): void {
    palette.value[key] = (event.target as HTMLInputElement).value;
}

function resetPalette(): void {
    palette.value = emptyPalette();
    void nextTick(readSchemeColors);
}

// Saved values are checked one by one before use.
function applyPalette(saved: unknown): void {
    if (saved === null || typeof saved !== 'object') {
        return;
    }

    const source = saved as Record<string, unknown>;
    const next = emptyPalette();

    for (const { key } of paletteControls) {
        const value = source[key];

        if (typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value)) {
            next[key] = value;
        }
    }

    palette.value = next;
}

onMounted(() => {
    readSchemeColors();

    applyPalette(readDisplayPreference(PALETTE_KEY));
});

watch(palette, (value) => saveDisplayPreference(PALETTE_KEY, value), {
    deep: true,
});
</script>

<template>
    <Head :title="t('Finance')" />

    <div ref="root" class="finance-page" :style="paletteStyle">
        <header class="fin-header">
            <div>
                <p class="fin-eyebrow">{{ t('Private owner area') }}</p>
                <h1>{{ t('Fleet finance') }}</h1>
            </div>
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
        </header>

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

        <details class="fin-card fin-palette" data-finance-palette>
            <summary>{{ t('Dashboard colours') }}</summary>
            <p class="fin-note">{{ t('Saved in your account.') }}</p>
            <div class="fin-palette-grid">
                <label v-for="control in paletteControls" :key="control.key">
                    <span>{{ t(control.label) }}</span>
                    <input
                        type="color"
                        :value="
                            palette[control.key] || schemeColors[control.key]
                        "
                        :data-finance-color="control.key"
                        @input="setPaletteColor(control.key, $event)"
                    />
                </label>
                <button type="button" class="fin-button" @click="resetPalette">
                    {{ t('Reset colours') }}
                </button>
            </div>
            <ColorSchemeManager
                class="fin-schemes"
                storage-key="finance_palette_schemes"
                :values="palette"
                @apply="applyPalette"
            />
        </details>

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

            <section class="fin-card fin-wide" data-finance-vehicles>
                <h2>
                    {{ t('Fleet') }}
                    <small>{{ t('purchase · income · service') }}</small>
                </h2>
                <div class="fin-table">
                    <div class="fin-row fin-head">
                        <span>{{ t('Vehicle') }}</span>
                        <span>{{ t('Purchase') }}</span>
                        <span>{{ t('Income') }}</span>
                        <span>{{ t('Service') }}</span>
                        <span>{{ t('Net result') }}</span>
                        <span>{{ t('Payback') }}</span>
                    </div>
                    <template
                        v-for="vehicle in report.vehicles"
                        :key="vehicle.id"
                    >
                        <button
                            type="button"
                            class="fin-row fin-vehicle"
                            :class="{
                                'fin-inactive': !vehicle.is_active,
                                'fin-open': openId === vehicle.id,
                            }"
                            :aria-expanded="openId === vehicle.id"
                            :data-finance-vehicle="vehicle.id"
                            @click="toggle(vehicle)"
                        >
                            <span class="fin-name">
                                <i
                                    v-if="vehicle.icon_url"
                                    class="vehicle-icon-glow vehicle-icon-glow--grow-right fin-icon"
                                    ><img
                                        :src="vehicle.icon_url"
                                        alt=""
                                        loading="lazy"
                                /></i>
                                <b v-else />
                                <span
                                    >{{ vehicle.name
                                    }}<small>{{ vehicle.code }}</small></span
                                >
                                <ChevronDown class="fin-chevron" />
                            </span>
                            <span :data-label="t('Purchase')">{{
                                vehicle.purchase_price === null
                                    ? '—'
                                    : plain(vehicle.purchase_price)
                            }}</span>
                            <span
                                :data-label="t('Income')"
                                class="fin-income"
                                >{{ plain(vehicle.revenue) }}</span
                            >
                            <span
                                :data-label="t('Service')"
                                class="fin-expense"
                                >{{ plain(vehicle.service_cost) }}</span
                            >
                            <span
                                :data-label="t('Net result')"
                                :class="
                                    vehicle.net < 0
                                        ? 'fin-expense'
                                        : 'fin-income'
                                "
                                >{{ plain(vehicle.net) }}</span
                            >
                            <span
                                :data-label="t('Payback')"
                                class="fin-payback"
                            >
                                <template v-if="vehicle.payback !== null">
                                    <span class="fin-bar"
                                        ><i
                                            :class="`fin-bg-${paybackTone(vehicle.payback)}`"
                                            :style="{
                                                width: `${Math.min(100, vehicle.payback)}%`,
                                            }"
                                    /></span>
                                    <em>{{
                                        vehicle.payback >= 100
                                            ? t('paid off')
                                            : `${Math.round(vehicle.payback)}%`
                                    }}</em>
                                </template>
                                <em v-else>{{ t('not set') }}</em>
                            </span>
                        </button>

                        <div
                            v-if="openId === vehicle.id"
                            class="fin-detail"
                            data-finance-detail
                        >
                            <dl class="fin-facts">
                                <div>
                                    <dt>{{ t('Rental days') }}</dt>
                                    <dd>{{ vehicle.rented_days }}</dd>
                                </div>
                                <div>
                                    <dt>{{ t('Utilisation') }}</dt>
                                    <dd>{{ vehicle.utilization }}%</dd>
                                </div>
                                <div>
                                    <dt>{{ t('Per day') }}</dt>
                                    <dd>
                                        {{ money(vehicle.average_per_day) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt>{{ t('Bookings') }}</dt>
                                    <dd>{{ vehicle.bookings }}</dd>
                                </div>
                                <div>
                                    <dt>{{ t('Income for all time') }}</dt>
                                    <dd class="fin-income">
                                        {{ money(vehicle.lifetime_revenue) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt>{{ t('Service for all time') }}</dt>
                                    <dd class="fin-expense">
                                        {{
                                            money(vehicle.lifetime_service_cost)
                                        }}
                                    </dd>
                                </div>
                            </dl>

                            <form
                                class="fin-form"
                                @submit.prevent="savePurchase(vehicle)"
                            >
                                <label>
                                    {{ t('Purchase price, THB') }}
                                    <input
                                        v-model="purchase.price"
                                        type="number"
                                        min="0"
                                        step="1"
                                        inputmode="numeric"
                                        data-finance-purchase-price
                                    />
                                </label>
                                <label>
                                    {{ t('Purchase date') }}
                                    <input
                                        v-model="purchase.date"
                                        type="date"
                                    />
                                </label>
                                <button
                                    type="submit"
                                    class="fin-button"
                                    :disabled="saving"
                                >
                                    {{ t('Save purchase') }}
                                </button>
                            </form>

                            <h3>{{ t('Service history') }}</h3>
                            <ul
                                v-if="vehicle.service_records.length"
                                class="fin-history"
                            >
                                <li
                                    v-for="record in vehicle.service_records"
                                    :key="record.id"
                                >
                                    <time>{{ formatDate(record.date) }}</time>
                                    <span>{{ record.description }}</span>
                                    <strong class="fin-expense">{{
                                        money(record.cost)
                                    }}</strong>
                                    <button
                                        v-if="canDeleteRecords"
                                        type="button"
                                        :title="t('Delete')"
                                        :disabled="saving"
                                        @click="removeService(record)"
                                    >
                                        <Trash2 /><span class="sr-only">{{
                                            t('Delete')
                                        }}</span>
                                    </button>
                                </li>
                            </ul>
                            <p v-else class="fin-note">
                                {{ t('No service records yet.') }}
                            </p>

                            <form
                                class="fin-form"
                                @submit.prevent="addService(vehicle)"
                            >
                                <label>
                                    {{ t('Date') }}
                                    <input
                                        v-model="service.date"
                                        type="date"
                                        required
                                    />
                                </label>
                                <label class="fin-grow">
                                    {{ t('What was done') }}
                                    <input
                                        v-model="service.description"
                                        type="text"
                                        maxlength="255"
                                        required
                                        data-finance-service-description
                                    />
                                </label>
                                <label>
                                    {{ t('Cost, THB') }}
                                    <input
                                        v-model="service.cost"
                                        type="number"
                                        min="0"
                                        step="1"
                                        inputmode="numeric"
                                        required
                                        data-finance-service-cost
                                    />
                                </label>
                                <button
                                    type="submit"
                                    class="fin-button"
                                    :disabled="saving"
                                >
                                    <Plus />{{ t('Add record') }}
                                </button>
                            </form>
                            <p
                                v-for="(message, field) in formErrors"
                                :key="field"
                                class="fin-error"
                                role="alert"
                            >
                                {{ message }}
                            </p>
                        </div>
                    </template>

                    <p v-if="!report.vehicles.length" class="fin-note">
                        {{ t('No vehicles of this type.') }}
                    </p>

                    <div v-else class="fin-row fin-foot">
                        <span>{{ t('Total') }}</span>
                        <span :data-label="t('Purchase')">{{
                            plain(totals.purchase_total)
                        }}</span>
                        <span :data-label="t('Income')" class="fin-income">{{
                            plain(totals.revenue)
                        }}</span>
                        <span :data-label="t('Service')" class="fin-expense">{{
                            plain(totals.service_cost)
                        }}</span>
                        <span
                            :data-label="t('Net result')"
                            :class="
                                totals.revenue - totals.service_cost < 0
                                    ? 'fin-expense'
                                    : 'fin-income'
                            "
                            >{{
                                plain(totals.revenue - totals.service_cost)
                            }}</span
                        >
                        <span :data-label="t('Payback')">{{
                            totals.payback === null
                                ? '—'
                                : `${Math.round(totals.payback)}%`
                        }}</span>
                    </div>
                </div>
            </section>
        </div>
    </div>
</template>

<style>
/* The warm scheme; personal colours override these variables on the element itself. */
.finance-page {
    --fin-bg: #ead9c0;
    --fin-card: #fffdf8;
    --fin-text: #1c1209;
    --fin-muted: #65523f;
    --fin-line: #d2b892;
    --fin-accent: #d9580f;
    --fin-income: #22701f;
    --fin-expense: #b12f12;
    --fin-warm: #e08f12;
}
.dark .finance-page {
    --fin-bg: #0b0705;
    --fin-card: #271d14;
    --fin-text: #fff8ee;
    --fin-muted: #cdb9a2;
    --fin-line: #52402e;
    --fin-accent: #ff7a26;
    --fin-income: #a6e68f;
    --fin-expense: #ff8f6b;
    --fin-warm: #ffc247;
}
</style>

<style scoped>
.finance-page {
    display: flex;
    min-width: 0;
    flex: 1;
    flex-direction: column;
    gap: 14px;
    padding: 18px;
    background: var(--fin-bg);
    color: var(--fin-text);
    font-variant-numeric: tabular-nums;
}
.fin-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 14px;
}
.fin-header h1 {
    font-size: 24px;
    font-weight: 700;
}
.fin-eyebrow {
    color: var(--fin-muted);
    font-size: 12px;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.fin-filters {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 8px;
}
.fin-filters label {
    display: grid;
    gap: 4px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-presets {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.fin-presets button,
.fin-button {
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
.fin-presets button:hover,
.fin-button:hover:not(:disabled) {
    border-color: var(--fin-accent);
}
.fin-button:disabled {
    opacity: 0.6;
}
.fin-button :deep(svg) {
    width: 15px;
    height: 15px;
}
.fin-card {
    min-width: 0;
    border: 1px solid var(--fin-line);
    border-radius: 14px;
    background: var(--fin-card);
    padding: 16px;
}
.fin-card h2 {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    font-size: 15px;
    font-weight: 700;
}
.fin-card h2 small {
    color: var(--fin-muted);
    font-size: 12px;
    font-weight: 400;
}
.fin-note {
    margin-top: 10px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-schemes {
    --scheme-line: var(--fin-line);
    --scheme-muted: var(--fin-muted);
    --scheme-field: var(--fin-card);
}
.fin-palette > summary {
    cursor: pointer;
    font-size: 14px;
    font-weight: 700;
}
.fin-palette-grid {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 14px 18px;
    margin-top: 12px;
}
.fin-palette-grid label {
    display: grid;
    gap: 6px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-palette-grid input {
    width: 56px;
    height: 32px;
    border: 1px solid var(--fin-line);
    border-radius: 6px;
    background: transparent;
    padding: 0;
    cursor: pointer;
}
.fin-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 14px;
}
.fin-wide {
    grid-column: 1 / -1;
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
.fin-bar {
    display: block;
    height: 9px;
    overflow: hidden;
    border-radius: 999px;
    background: var(--fin-line);
}
.fin-bar i {
    display: block;
    height: 100%;
    border-radius: 999px;
}
.fin-income {
    color: var(--fin-income);
}
.fin-expense {
    color: var(--fin-expense);
}
.fin-bg-income {
    background: var(--fin-income);
}
.fin-bg-accent {
    background: var(--fin-accent);
}
.fin-bg-warm {
    background: var(--fin-warm);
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
[data-season='high'] {
    background: var(--fin-accent);
}
[data-season='middle'] {
    background: var(--fin-warm);
}
[data-season='low'] {
    background: var(--fin-income);
}
[data-season='none'] {
    background: var(--fin-muted);
}
.fin-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-top: 10px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-legend span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.fin-legend i {
    width: 10px;
    height: 10px;
    border-radius: 3px;
}
.fin-table {
    margin-top: 10px;
}
.fin-row {
    display: grid;
    width: 100%;
    grid-template-columns:
        minmax(200px, 2.4fr) repeat(4, minmax(80px, 1fr))
        minmax(150px, 1.4fr);
    align-items: center;
    gap: 12px;
    border-bottom: 1px solid var(--fin-line);
    padding: 10px 6px;
    font-size: 14px;
    text-align: right;
}
.fin-row > :first-child,
.fin-row > :last-child {
    text-align: left;
}
.fin-head {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-foot {
    border-bottom: 0;
    font-weight: 700;
}
.fin-vehicle {
    cursor: pointer;
    color: inherit;
}
.fin-vehicle:hover,
.fin-open {
    background: color-mix(in srgb, var(--fin-accent) 10%, transparent);
}
.fin-inactive {
    opacity: 0.6;
}
.fin-name {
    display: flex;
    min-width: 0;
    align-items: center;
    gap: 10px;
    font-weight: 600;
}
.fin-name img,
.fin-name b {
    width: 81px;
    height: 54px;
    flex: none;
    object-fit: contain;
    border-radius: 6px;
    background: #000;
}
.fin-name .fin-icon {
    position: relative;
    display: grid;
    width: 81px;
    height: 54px;
    flex: none;
    place-items: center;
    overflow: hidden;
    border: 1px solid transparent;
    border-radius: 6px;
    background: #000;
}
.fin-name .fin-icon img {
    border-radius: 0;
}
.fin-name > span {
    min-width: 0;
    flex: 1;
}
.fin-name small {
    display: block;
    overflow: hidden;
    color: var(--fin-muted);
    font-size: 11px;
    font-weight: 400;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.fin-chevron {
    width: 16px;
    height: 16px;
    flex: none;
    color: var(--fin-muted);
    transition: transform 200ms ease;
}
.fin-open .fin-chevron {
    transform: rotate(180deg);
}
.fin-payback {
    display: flex;
    align-items: center;
    gap: 8px;
}
.fin-payback .fin-bar {
    flex: 1;
}
.fin-payback em {
    min-width: 64px;
    color: var(--fin-muted);
    font-size: 12px;
    font-style: normal;
}
.fin-detail {
    display: grid;
    gap: 14px;
    border-bottom: 1px solid var(--fin-line);
    background: color-mix(in srgb, var(--fin-accent) 5%, transparent);
    padding: 16px;
}
.fin-detail h3 {
    font-size: 14px;
    font-weight: 700;
}
.fin-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 12px;
}
.fin-facts dt {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-facts dd {
    font-size: 16px;
    font-weight: 700;
}
.fin-form {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
}
.fin-form label {
    display: grid;
    gap: 4px;
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-grow {
    min-width: 200px;
    flex: 1;
}
.fin-form input {
    height: 36px;
    border: 1px solid var(--fin-line);
    border-radius: 8px;
    background: var(--fin-card);
    padding: 0 10px;
    color: var(--fin-text);
    font-size: 14px;
}
.fin-form input:focus {
    border-color: var(--fin-accent);
    outline: none;
}
.fin-history {
    display: grid;
}
.fin-history li {
    display: grid;
    grid-template-columns: 110px 1fr auto 28px;
    align-items: center;
    gap: 10px;
    border-bottom: 1px solid var(--fin-line);
    padding: 8px 0;
    font-size: 14px;
}
.fin-history time {
    color: var(--fin-muted);
    font-size: 12px;
}
.fin-history button {
    color: var(--fin-muted);
}
.fin-history button:hover {
    color: var(--fin-expense);
}
.fin-history button :deep(svg) {
    width: 16px;
    height: 16px;
}
.fin-error {
    color: var(--fin-expense);
    font-size: 13px;
}
@media (max-width: 900px) {
    .fin-grid {
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 767px) {
    .finance-page {
        padding: 12px;
    }
    .fin-head {
        display: none;
    }
    .fin-row {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 6px 12px;
        border: 1px solid var(--fin-line);
        border-radius: 12px;
        margin-bottom: 8px;
        padding: 12px;
        text-align: left;
    }
    .fin-row > :first-child,
    .fin-row > :last-child {
        grid-column: 1 / -1;
    }
    .fin-row > [data-label]::before {
        display: block;
        color: var(--fin-muted);
        content: attr(data-label);
        font-size: 11px;
        font-weight: 400;
    }
    .fin-payback {
        flex-wrap: wrap;
    }
    .fin-payback::before {
        width: 100%;
    }
    .fin-detail {
        border: 1px solid var(--fin-line);
        border-radius: 12px;
        margin-bottom: 8px;
    }
    .fin-history li {
        grid-template-columns: 1fr auto 28px;
    }
    .fin-history time {
        grid-column: 1 / -1;
    }
}
</style>
