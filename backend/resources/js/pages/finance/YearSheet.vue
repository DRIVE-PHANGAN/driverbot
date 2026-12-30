<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, Pencil, Plus, Trash2 } from '@lucide/vue';
import { computed, nextTick, reactive, ref } from 'vue';
import AdminDateInput from '@/components/AdminDateInput.vue';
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
import {
    financeCategoryLabels,
    financeExpenseCategories,
    financeIncomeCategories,
    financeMoney,
    financePlain,
} from '@/lib/finance';
import type { BookingStatus } from '@/types';

type CellBooking = {
    id: number;
    starts_on: string;
    ends_on: string;
    status: BookingStatus;
    days: number;
    total: number;
    delivery: number;
    share: number;
};
type CellRecord = {
    id: number | null;
    date: string;
    category: string;
    description: string;
    km: number | null;
    cost: number;
    recurring: boolean;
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
    { key: 'service', label: t('expense'), tone: 'expense' as const },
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

const page = usePage();
const errors = computed(() =>
    Object.values((page.props.errors ?? {}) as Record<string, string>),
);
/** Typed amounts of the open cell, plus the purchase price in its month. */
const detailEntries = computed<CellRecord[]>(() =>
    detail.value === null
        ? []
        : detail.value.kind === 'income'
          ? detail.value.cell.income_entries
          : detail.value.cell.records,
);

function select(selection: FinanceGridSelection): void {
    selected.value = selection;
    open.value = true;
    resetForm(selection.typed ?? '');

    if (selection.typed) {
        void nextTick(() =>
            document
                .querySelector<HTMLInputElement>('[data-finance-entry-amount]')
                ?.focus(),
        );
    }
}

// ---- Typing amounts
/** Amounts typed by hand in a cell (not bookings and not the purchase price). */
function typedEntries(
    row: number,
    group: number,
    column: number,
): CellRecord[] {
    const cell = props.sheet.rows[row].cells[group];

    return (column === 0 ? cell.income_entries : cell.records).filter(
        (entry) => entry.id !== null,
    );
}

/** A cell takes a typed number in place when it is empty or holds exactly one typed amount. */
function editable(row: number, group: number, column: number): boolean {
    const cell = props.sheet.rows[row].cells[group];
    const parts =
        column === 0
            ? cell.bookings.length + cell.income_entries.length
            : cell.records.length;

    return (
        parts === 0 ||
        (parts === 1 && typedEntries(row, group, column).length === 1)
    );
}

function marked(row: number, group: number, column: number): boolean {
    return typedEntries(row, group, column).some(
        (entry) => entry.description !== '',
    );
}

/** The day new amounts get: today in the current month, otherwise the 1st of the month. */
function defaultDate(month: number): string {
    const first = `${props.sheet.year}-${String(month).padStart(2, '0')}-01`;

    return props.today.slice(0, 7) === first.slice(0, 7) ? props.today : first;
}

const reload = { preserveScroll: true, preserveState: true };

function onEdit(selection: FinanceGridSelection, amount: number): void {
    const row = props.sheet.rows[selection.row];
    const [entry] = typedEntries(
        selection.row,
        selection.group,
        selection.column,
    );

    if (entry) {
        router.put(
            `/finance/entries/${entry.id}`,
            {
                entry_on: entry.date,
                category: entry.category,
                amount_thb: amount,
                odometer_km: entry.km,
                note: entry.description || null,
            },
            reload,
        );

        return;
    }

    router.post(
        `/finance/rows/${row.id}/entries`,
        {
            entry_on: defaultDate(selection.group + 1),
            category: selection.column === 0 ? 'rental' : 'service',
            amount_thb: amount,
        },
        reload,
    );
}

// ---- Add / change form in the side sheet
const busy = ref(false);
const form = reactive({
    id: null as number | null,
    entry_on: '',
    category: '',
    amount_thb: '',
    odometer_km: '',
    note: '',
});
const formCategories = computed(() =>
    (detail.value?.kind === 'income'
        ? financeIncomeCategories
        : financeExpenseCategories
    ).map((value) => ({ value, label: t(financeCategoryLabels[value]) })),
);

function resetForm(amount = ''): void {
    const current = selected.value;

    Object.assign(form, {
        id: null,
        entry_on: current ? defaultDate(current.group + 1) : '',
        category: current?.column === 0 ? 'rental' : 'service',
        amount_thb: amount,
        odometer_km: '',
        note: '',
    });
}

function editEntry(entry: CellRecord): void {
    Object.assign(form, {
        id: entry.id,
        entry_on: entry.date,
        category: entry.category,
        amount_thb: String(entry.cost),
        odometer_km: entry.km === null ? '' : String(entry.km),
        note: entry.description,
    });
}

function saveForm(): void {
    if (detail.value === null) {
        return;
    }

    const payload = {
        entry_on: form.entry_on,
        category: form.category,
        amount_thb: Number(form.amount_thb),
        odometer_km:
            detail.value.kind === 'service' && form.odometer_km !== ''
                ? Number(form.odometer_km)
                : null,
        note: form.note.trim() || null,
    };
    const options = {
        ...reload,
        onStart: () => (busy.value = true),
        onFinish: () => (busy.value = false),
        onSuccess: () => resetForm(),
    };

    if (form.id === null) {
        router.post(
            `/finance/rows/${detail.value.row.id}/entries`,
            payload,
            options,
        );
    } else {
        router.put(`/finance/entries/${form.id}`, payload, options);
    }
}

function removeEntry(entry: CellRecord): void {
    if (window.confirm(t('Remove this amount?'))) {
        router.delete(`/finance/entries/${entry.id}`, {
            ...reload,
            onSuccess: () => resetForm(),
        });
    }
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

        <div v-if="errors.length" class="fin-card fin-error" role="alert">
            <p v-for="error in errors" :key="error">{{ t(error) }}</p>
        </div>

        <FinanceGrid
            :title="`DRIVE ${sheet.year}`"
            :groups="groups"
            :columns="columns"
            :rows="rows"
            :value="value"
            :count="count"
            :editable="editable"
            :marked="marked"
            :totals="totals"
            :row-total="rowTotal"
            :footer="footer"
            @select="select"
            @edit="onEdit"
        />

        <div class="fin-legend">
            <span><i data-season="high" />{{ t('high season') }}</span>
            <span><i data-season="middle" />{{ t('middle season') }}</span>
            <span><i data-season="low" />{{ t('low season') }}</span>
        </div>
        <p class="fin-note">
            {{
                t(
                    'Income comes from confirmed bookings, spread over the rental days, plus typed income. Expenses are the typed amounts and the purchase price in the month of purchase. To put an amount in a cell, select it and type the number, then press Enter. Tap a cell to see its amounts, add one with a date, category and note, change or remove it.',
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
                                    : t('expense')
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
                                        <template v-if="booking.delivery">
                                            ·
                                            {{
                                                t('incl. delivery :amount', {
                                                    amount: money(
                                                        booking.delivery,
                                                    ),
                                                })
                                            }}
                                        </template>
                                    </small>
                                    <strong>{{ money(booking.share) }}</strong>
                                </li>
                            </ul>
                        </template>

                        <ul v-if="detailEntries.length" data-finance-entries>
                            <li
                                v-for="entry in detailEntries"
                                :key="`${entry.category}-${entry.id}`"
                                :data-finance-entry="entry.id ?? 'purchase'"
                            >
                                <span>{{ recordLabel(entry) }}</span>
                                <small>
                                    {{ formatDate(entry.date) }}
                                    <template v-if="entry.km !== null">
                                        · {{ financePlain(entry.km, locale) }}
                                        {{ t('km') }}
                                    </template>
                                    <template v-if="entry.recurring">
                                        · {{ t('monthly payment') }}
                                    </template>
                                    <template v-if="entry.id === null">
                                        ·
                                        {{
                                            t(
                                                'the purchase price is changed on the Overview tab',
                                            )
                                        }}
                                    </template>
                                </small>
                                <strong>{{ money(entry.cost) }}</strong>
                                <span
                                    v-if="entry.id !== null"
                                    class="fin-entry-actions"
                                >
                                    <button
                                        type="button"
                                        class="fin-button"
                                        :aria-label="t('Change the amount')"
                                        @click="editEntry(entry)"
                                    >
                                        <Pencil />
                                    </button>
                                    <button
                                        type="button"
                                        class="fin-button"
                                        :aria-label="t('Remove')"
                                        @click="removeEntry(entry)"
                                    >
                                        <Trash2 />
                                    </button>
                                </span>
                            </li>
                        </ul>
                        <p
                            v-if="
                                !detailEntries.length &&
                                !(
                                    detail.kind === 'income' &&
                                    detail.cell.bookings.length
                                )
                            "
                        >
                            {{
                                detail.kind === 'income'
                                    ? t('No rentals in this month.')
                                    : t('No expenses in this month.')
                            }}
                        </p>

                        <form
                            class="fin-form fin-entry-form"
                            data-finance-entry-form
                            @submit.prevent="saveForm"
                        >
                            <h3>
                                {{
                                    form.id === null
                                        ? t('Add an amount')
                                        : t('Change the amount')
                                }}
                            </h3>
                            <label>
                                {{ t('Amount, THB') }}
                                <input
                                    v-model="form.amount_thb"
                                    data-finance-entry-amount
                                    type="number"
                                    min="0"
                                    required
                                />
                            </label>
                            <label>
                                {{ t('Date') }}
                                <AdminDateInput
                                    v-model="form.entry_on"
                                    required
                                />
                            </label>
                            <label>
                                {{ t('Category') }}
                                <select v-model="form.category" required>
                                    <option
                                        v-for="option in formCategories"
                                        :key="option.value"
                                        :value="option.value"
                                    >
                                        {{ option.label }}
                                    </option>
                                </select>
                            </label>
                            <label v-if="detail.kind === 'service'">
                                {{ t('Odometer, km') }}
                                <input
                                    v-model="form.odometer_km"
                                    type="number"
                                    min="0"
                                />
                            </label>
                            <label class="fin-entry-note">
                                {{ t('Note') }}
                                <input v-model="form.note" maxlength="500" />
                            </label>
                            <div class="fin-entry-buttons">
                                <button
                                    type="submit"
                                    class="fin-button"
                                    :disabled="busy"
                                >
                                    <Plus v-if="form.id === null" />
                                    {{
                                        form.id === null ? t('Add') : t('Save')
                                    }}
                                </button>
                                <button
                                    v-if="form.id !== null"
                                    type="button"
                                    class="fin-button"
                                    @click="resetForm()"
                                >
                                    {{ t('Cancel') }}
                                </button>
                            </div>
                        </form>
                        <p class="fin-cell-hint">
                            {{
                                t(
                                    'Groups, rows and monthly payments are set up on the Settings tab. Every change is written to the audit log with your name.',
                                )
                            }}
                        </p>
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
    grid-template-columns: 1fr auto auto;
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
.fin-entry-actions {
    display: flex;
    grid-column: 3;
    grid-row: 1 / span 2;
    align-self: center;
    gap: 4px;
}
.fin-entry-actions .fin-button {
    padding: 6px;
}
.fin-entry-form {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
    border-top: 1px solid var(--border);
    padding-top: 12px;
}
.fin-entry-form h3,
.fin-entry-note,
.fin-entry-buttons {
    grid-column: 1 / -1;
}
.fin-entry-form h3 {
    font-weight: 700;
}
/* The side sheet is drawn outside the finance page, so it uses the app colours. */
.fin-entry-form label {
    display: grid;
    gap: 4px;
    color: var(--muted-foreground);
    font-size: 12px;
}
.fin-entry-form input,
.fin-entry-form select {
    height: 36px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: var(--background);
    padding: 0 10px;
    color: var(--foreground);
    font-size: 14px;
}
.fin-cell-detail .fin-button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 6px 12px;
    font-size: 14px;
    font-weight: 600;
}
.fin-cell-detail .fin-button:disabled {
    opacity: 0.5;
}
.fin-cell-detail .fin-button svg {
    width: 16px;
    height: 16px;
}
.fin-entry-buttons {
    display: flex;
    gap: 8px;
}
.fin-error p {
    margin: 0;
}
.fin-cell-hint {
    color: var(--muted-foreground);
    font-size: 12px;
}
</style>
