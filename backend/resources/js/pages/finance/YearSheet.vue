<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed, ref } from 'vue';
import AdminSelect from '@/components/AdminSelect.vue';
import FinanceGrid from '@/components/finance/FinanceGrid.vue';
import type {
    FinanceGridSelection,
    FinanceGridTotal,
} from '@/components/finance/FinanceGrid.vue';
import FinanceLayout from '@/components/finance/FinanceLayout.vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useLocale } from '@/composables/useLocale';
import { bookingStatusLabels, formatDate } from '@/lib/bookings';
import { financeCategoryLabels, financeMoney } from '@/lib/finance';
import type { BookingStatus } from '@/types';

type CellBooking = {
    id: number;
    starts_on: string;
    ends_on: string;
    status: BookingStatus;
    days: number;
    total: number;
    share: number;
};
type CellRecord = {
    id: number | null;
    date: string;
    category: string;
    description: string;
    km: number | null;
    cost: number;
};
type SheetCell = {
    income: number;
    service: number;
    bookings: CellBooking[];
    income_entries: CellRecord[];
    records: CellRecord[];
};
type SheetRow = {
    id: number;
    name: string;
    code: string;
    icon_url: string | null;
    type: string;
    kind: string;
    is_active: boolean;
    sold_on: string | null;
    row_color: string | null;
    cells: SheetCell[];
    income: number;
    service: number;
    net: number;
};

const props = defineProps<{
    sheet: {
        year: number;
        months: Array<{ month: number; season: string | null }>;
        rows: SheetRow[];
        totals: {
            months: Array<{ income: number; service: number; net: number }>;
            income: number;
            service: number;
            net: number;
        };
    };
    groups: Array<{ id: number; name: string; in_owner_balance: boolean }>;
    filters: { year: number; type: string; group: string };
    today: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Finance', href: '/finance' },
            { title: 'Year sheet', href: '/finance/year' },
        ],
    },
});

const { t, locale } = useLocale();
const type = ref(props.filters.type);
const group = ref(props.filters.group);
const groupOptions = computed(() => [
    { value: 'owner', label: t('My balance') },
    ...props.groups.map((item) => ({
        value: String(item.id),
        label: item.name,
    })),
    { value: 'all', label: t('All groups') },
]);
const money = (value: number): string => financeMoney(value, locale.value);

function show(
    year: number,
    nextType = type.value,
    nextGroup = group.value,
): void {
    router.get(
        '/finance/year',
        { year, type: nextType, group: nextGroup },
        { preserveScroll: true, preserveState: true, replace: true },
    );
}

function monthName(month: number, style: 'short' | 'long'): string {
    return new Intl.DateTimeFormat(locale.value === 'ru' ? 'ru-RU' : 'en-US', {
        month: style,
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(props.sheet.year, month - 1, 1)));
}

const groups = computed(() =>
    props.sheet.months.map((month) => ({
        key: String(month.month),
        label: monthName(month.month, 'short').replace('.', '').toUpperCase(),
        band: month.season,
    })),
);
const columns = computed(() => [
    { key: 'income', label: t('income'), tone: 'income' as const },
    { key: 'service', label: t('service'), tone: 'expense' as const },
]);
const rows = computed(() =>
    props.sheet.rows.map((row) => ({
        id: row.id,
        label: row.name,
        sublabel: rowNote(row),
        icon: row.icon_url,
        muted: !row.is_active,
        color: row.row_color,
    })),
);
function rowNote(row: SheetRow): string | undefined {
    const parts: string[] = [];

    if (row.code !== '') {
        parts.push(`№ ${row.code}`);
    }

    if (row.sold_on !== null) {
        parts.push(t('sold :date', { date: formatDate(row.sold_on) }));
    } else if (!row.is_active) {
        parts.push(t('retired'));
    }

    return parts.length > 0 ? parts.join(' · ') : undefined;
}

function recordLabel(record: CellRecord): string {
    const category = t(
        financeCategoryLabels[record.category] ?? record.category,
    );

    return record.description === ''
        ? category
        : `${category} · ${record.description}`;
}

const totals: FinanceGridTotal[] = [
    { key: 'income', label: '+', tone: 'income' },
    { key: 'service', label: '−', tone: 'expense' },
    { key: 'net', label: '=', tone: 'net' },
];
const fields = ['income', 'service'] as const;

function value(row: number, group: number, column: number): number {
    return props.sheet.rows[row].cells[group][fields[column]];
}

function count(row: number, group: number, column: number): number {
    const cell = props.sheet.rows[row].cells[group];

    return column === 0
        ? cell.bookings.length + cell.income_entries.length
        : cell.records.length;
}

function rowTotal(row: number, key: string): number {
    const item = props.sheet.rows[row];

    return key === 'income'
        ? item.income
        : key === 'service'
          ? item.service
          : item.net;
}

const footer = computed(() => ({
    label: t('Total'),
    value: (group: number, column: number): number =>
        props.sheet.totals.months[group][fields[column]],
    total: (key: string): number =>
        key === 'income'
            ? props.sheet.totals.income
            : key === 'service'
              ? props.sheet.totals.service
              : props.sheet.totals.net,
    net: {
        label: t('Net for the month'),
        value: (group: number): number => props.sheet.totals.months[group].net,
    },
}));

// ---- Cell details
const selected = ref<FinanceGridSelection | null>(null);
const open = ref(false);
const detail = computed(() => {
    if (selected.value === null) {
        return null;
    }

    const row = props.sheet.rows[selected.value.row];

    return {
        row,
        month: selected.value.group + 1,
        kind: fields[selected.value.column],
        cell: row.cells[selected.value.group],
    };
});

function select(selection: FinanceGridSelection): void {
    selected.value = selection;
    open.value = true;
}
</script>

<template>
    <Head :title="t('Year sheet')" />

    <FinanceLayout :title="t('Year sheet')">
        <template #actions>
            <div class="fin-filters">
                <div class="fin-year" data-finance-year>
                    <button
                        type="button"
                        class="fin-button"
                        :aria-label="t('Previous year')"
                        @click="show(sheet.year - 1)"
                    >
                        <ChevronLeft />
                    </button>
                    <strong>{{ sheet.year }}</strong>
                    <button
                        type="button"
                        class="fin-button"
                        :aria-label="t('Next year')"
                        @click="show(sheet.year + 1)"
                    >
                        <ChevronRight />
                    </button>
                </div>
                <AdminSelect
                    v-model="group"
                    class="w-44"
                    :aria-label="t('Finance group')"
                    :options="groupOptions"
                    @update:model-value="
                        show(sheet.year, type, String($event ?? 'owner'))
                    "
                />
                <AdminSelect
                    v-model="type"
                    class="w-36"
                    :aria-label="t('Vehicle type')"
                    :options="[
                        { value: 'scooter', label: t('Scooters') },
                        { value: 'car', label: t('Cars') },
                        { value: 'all', label: t('All vehicles') },
                    ]"
                    @update:model-value="
                        show(sheet.year, String($event ?? 'all'))
                    "
                />
            </div>
        </template>

        <FinanceGrid
            :title="`DRIVE ${sheet.year}`"
            :groups="groups"
            :columns="columns"
            :rows="rows"
            :value="value"
            :count="count"
            :totals="totals"
            :row-total="rowTotal"
            :footer="footer"
            @select="select"
        />

        <div class="fin-legend">
            <span><i data-season="high" />{{ t('high season') }}</span>
            <span><i data-season="middle" />{{ t('middle season') }}</span>
            <span><i data-season="low" />{{ t('low season') }}</span>
        </div>
        <p class="fin-note">
            {{
                t(
                    'Income comes from confirmed bookings, spread over the rental days, plus typed income. Expenses are the typed amounts and the purchase price in the month of purchase. Tap a cell to see what it is made of. Typing amounts straight into the cells comes in the next stage.',
                )
            }}
        </p>

        <Sheet v-model:open="open">
            <SheetContent
                side="right"
                class="w-full gap-0 overflow-y-auto p-0 sm:max-w-md"
            >
                <template v-if="detail">
                    <SheetHeader class="border-b px-5 py-4 pr-12">
                        <SheetTitle>{{ detail.row.name }}</SheetTitle>
                        <SheetDescription>
                            {{ monthName(detail.month, 'long') }}
                            {{ sheet.year }} ·
                            {{
                                detail.kind === 'income'
                                    ? t('income')
                                    : t('service')
                            }}
                            ·
                            {{ money(detail.cell[detail.kind]) }}
                        </SheetDescription>
                    </SheetHeader>

                    <div class="fin-cell-detail" data-finance-cell-detail>
                        <template v-if="detail.kind === 'income'">
                            <ul v-if="detail.cell.bookings.length">
                                <li
                                    v-for="booking in detail.cell.bookings"
                                    :key="booking.id"
                                >
                                    <Link :href="`/bookings/${booking.id}`">
                                        {{ formatDate(booking.starts_on) }} —
                                        {{ formatDate(booking.ends_on) }}
                                    </Link>
                                    <small>
                                        {{
                                            t(
                                                bookingStatusLabels[
                                                    booking.status
                                                ],
                                            )
                                        }}
                                        ·
                                        {{
                                            t('Days in this month: :count', {
                                                count: booking.days,
                                            })
                                        }}
                                        ·
                                        {{
                                            t('booking total :total', {
                                                total: money(booking.total),
                                            })
                                        }}
                                    </small>
                                    <strong>{{ money(booking.share) }}</strong>
                                </li>
                            </ul>
                            <ul v-if="detail.cell.income_entries.length">
                                <li
                                    v-for="entry in detail.cell.income_entries"
                                    :key="`entry-${entry.id}`"
                                >
                                    <span>{{ recordLabel(entry) }}</span>
                                    <small>{{ formatDate(entry.date) }}</small>
                                    <strong>{{ money(entry.cost) }}</strong>
                                </li>
                            </ul>
                            <p
                                v-if="
                                    !detail.cell.bookings.length &&
                                    !detail.cell.income_entries.length
                                "
                            >
                                {{ t('No rentals in this month.') }}
                            </p>
                        </template>
                        <template v-else>
                            <ul v-if="detail.cell.records.length">
                                <li
                                    v-for="record in detail.cell.records"
                                    :key="`${record.category}-${record.id}`"
                                >
                                    <span>{{ recordLabel(record) }}</span>
                                    <small>
                                        {{ formatDate(record.date) }}
                                        <template v-if="record.km !== null">
                                            · {{ record.km }} km
                                        </template>
                                    </small>
                                    <strong>{{ money(record.cost) }}</strong>
                                </li>
                            </ul>
                            <p v-else>
                                {{ t('No service records in this month.') }}
                            </p>
                            <p class="fin-cell-hint">
                                {{
                                    t(
                                        'Service records are added on the Overview tab, in the vehicle row. Groups, rows and their colours are set up on the Settings tab.',
                                    )
                                }}
                            </p>
                        </template>
                    </div>
                </template>
            </SheetContent>
        </Sheet>
    </FinanceLayout>
</template>

<style scoped>
.fin-year {
    display: flex;
    align-items: center;
    gap: 8px;
}
.fin-year strong {
    min-width: 56px;
    font-size: 22px;
    text-align: center;
}
.fin-year .fin-button {
    padding: 6px 8px;
}
.fin-legend,
.fin-note {
    margin-top: 0;
}
.fin-cell-detail {
    display: grid;
    gap: 10px;
    padding: 16px 20px;
    font-size: 14px;
}
.fin-cell-detail ul {
    display: grid;
}
.fin-cell-detail li {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: 2px 12px;
    border-bottom: 1px solid var(--border);
    padding: 10px 0;
}
.fin-cell-detail li > :first-child {
    font-weight: 600;
}
.fin-cell-detail li a {
    text-decoration: underline;
    text-underline-offset: 3px;
}
.fin-cell-detail small {
    grid-column: 1;
    color: var(--muted-foreground);
    font-size: 12px;
}
.fin-cell-detail strong {
    grid-column: 2;
    grid-row: 1 / span 2;
    align-self: center;
}
.fin-cell-hint {
    color: var(--muted-foreground);
    font-size: 12px;
}
</style>
