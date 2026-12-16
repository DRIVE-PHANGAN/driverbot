<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useLocale } from '@/composables/useLocale';
import {
    financeCell,
    financePlain,
    moveInGrid,
    parseTypedAmount,
} from '@/lib/finance';
import type { GridPosition } from '@/lib/finance';

/** A group of columns under one coloured header, e.g. a month or a year. */
export type FinanceGridGroup = {
    key: string;
    label: string;
    band?: string | null;
};
/** The columns repeated inside every group, e.g. income and service. */
export type FinanceGridColumn = {
    key: string;
    label: string;
    tone?: 'income' | 'expense';
};
export type FinanceGridRow = {
    id: number | string;
    label: string;
    sublabel?: string;
    icon?: string | null;
    muted?: boolean;
    /** Colour of the name cell, like the coloured names in the owner's workbook. */
    color?: string | null;
};
export type FinanceGridTotal = {
    key: string;
    label: string;
    tone: 'income' | 'expense' | 'net';
};
export type FinanceGridSelection = {
    row: number;
    group: number;
    column: number;
    /** Digits typed on a cell that cannot be edited in place, to start the "Add" form with. */
    typed?: string;
};

const props = defineProps<{
    title: string;
    groups: FinanceGridGroup[];
    columns: FinanceGridColumn[];
    rows: FinanceGridRow[];
    /** Amount in a cell; zero renders as an empty cell. */
    value: (row: number, group: number, column: number) => number;
    /** How many entries make up a cell; more than one shows a small badge. */
    count?: (row: number, group: number, column: number) => number;
    /** Whether a number typed on the cell can be saved right in the cell. */
    editable?: (row: number, group: number, column: number) => boolean;
    /** Whether the cell has a note; shows a small corner mark like an Excel comment. */
    marked?: (row: number, group: number, column: number) => boolean;
    totals: FinanceGridTotal[];
    rowTotal: (row: number, total: string) => number;
    footer: {
        label: string;
        value: (group: number, column: number) => number;
        total: (total: string) => number;
        net?: { label: string; value: (group: number) => number };
    };
}>();

const emit = defineEmits<{
    select: [selection: FinanceGridSelection];
    edit: [selection: FinanceGridSelection, amount: number];
}>();

const { t, locale } = useLocale();
const table = ref<HTMLTableElement | null>(null);
const active = ref<GridPosition>({ row: 0, col: 0 });
const colCount = computed(() => props.groups.length * props.columns.length);

const cell = (value: number): string => financeCell(value, locale.value);
const plain = (value: number): string => financePlain(value, locale.value);

function split(col: number): { group: number; column: number } {
    return {
        group: Math.floor(col / props.columns.length),
        column: col % props.columns.length,
    };
}

function choose(row: number, col: number): void {
    active.value = { row, col };
    emit('select', { row, ...split(col) });
}

// ---- Typing a number into a cell, like a spreadsheet
const editing = ref<(GridPosition & { text: string }) | null>(null);

async function focusCell(position: GridPosition): Promise<void> {
    active.value = position;
    await nextTick();
    table.value
        ?.querySelector<HTMLButtonElement>(
            `[data-cell="${position.row}-${position.col}"]`,
        )
        ?.focus();
}

async function startEditing(
    row: number,
    col: number,
    text: string,
): Promise<void> {
    editing.value = { row, col, text };
    await nextTick();
    const input =
        table.value?.querySelector<HTMLInputElement>('[data-cell-input]');
    input?.focus();
    input?.setSelectionRange(text.length, text.length);
}

/** Saves the typed number (if it is one) and leaves the cell; the edit ends only once. */
function finishEditing(save: boolean): GridPosition | null {
    const current = editing.value;

    if (current === null) {
        return null;
    }

    editing.value = null;
    const amount = save ? parseTypedAmount(current.text) : null;

    if (amount !== null) {
        emit('edit', { row: current.row, ...split(current.col) }, amount);
    }

    return { row: current.row, col: current.col };
}

async function onEditKeydown(event: KeyboardEvent): Promise<void> {
    event.stopPropagation();
    const size = { rows: props.rows.length, cols: colCount.value };

    if (event.key === 'Escape') {
        event.preventDefault();
        const from = finishEditing(false);

        if (from) {
            await focusCell(from);
        }

        return;
    }

    if (event.key === 'Enter' || event.key === 'Tab') {
        event.preventDefault();
        const from = finishEditing(true);

        if (from) {
            const key =
                event.key === 'Enter'
                    ? 'ArrowDown'
                    : event.shiftKey
                      ? 'ArrowLeft'
                      : 'ArrowRight';
            await focusCell(moveInGrid(key, from, size) ?? from);
        }
    }
}

// Arrow keys walk the cells like a spreadsheet; Enter and Space open the cell; a digit starts
// typing an amount into the cell (or opens the cell with that amount when it holds several).
async function onKeydown(event: KeyboardEvent): Promise<void> {
    if (
        /^[0-9]$/.test(event.key) &&
        !event.ctrlKey &&
        !event.metaKey &&
        !event.altKey
    ) {
        const { row, col } = active.value;
        const { group, column } = split(col);

        if (row < props.rows.length) {
            event.preventDefault();

            if (props.editable?.(row, group, column)) {
                await startEditing(row, col, event.key);
            } else {
                emit('select', { row, group, column, typed: event.key });
            }
        }

        return;
    }

    const next = moveInGrid(event.key, active.value, {
        rows: props.rows.length,
        cols: colCount.value,
    });

    if (next === null) {
        return;
    }

    event.preventDefault();
    active.value = next;
    await nextTick();
    table.value
        ?.querySelector<HTMLButtonElement>(
            `[data-cell="${next.row}-${next.col}"]`,
        )
        ?.focus();
}

function onFocus(row: number, col: number): void {
    active.value = { row, col };
}

function tone(value: number, kind: FinanceGridTotal['tone']): string {
    if (kind === 'net') {
        return value < 0 ? 'fin-expense' : 'fin-income';
    }

    return kind === 'income' ? 'fin-income' : 'fin-expense';
}
</script>

<template>
    <div class="fin-sheet" data-finance-grid>
        <table ref="table" @keydown="onKeydown">
            <thead>
                <tr>
                    <th class="fin-sheet-corner" rowspan="2" scope="col">
                        {{ title }}
                    </th>
                    <th
                        v-for="(group, g) in groups"
                        :key="group.key"
                        class="fin-sheet-group"
                        :data-tone="(g % 12) + 1"
                        :colspan="columns.length"
                        scope="colgroup"
                    >
                        {{ group.label }}
                    </th>
                    <th
                        v-for="total in totals"
                        :key="total.key"
                        class="fin-sheet-total-head"
                        :data-total="total.tone"
                        rowspan="2"
                        scope="col"
                    >
                        {{ total.label }}
                    </th>
                </tr>
                <tr>
                    <template v-for="(group, g) in groups" :key="group.key">
                        <th
                            v-for="column in columns"
                            :key="column.key"
                            class="fin-sheet-sub"
                            :data-tone="(g % 12) + 1"
                            scope="col"
                        >
                            {{ column.label }}
                        </th>
                    </template>
                </tr>
                <tr class="fin-sheet-bands" aria-hidden="true">
                    <th class="fin-sheet-corner" />
                    <th
                        v-for="group in groups"
                        :key="group.key"
                        :colspan="columns.length"
                        :data-season="group.band ?? 'none'"
                    />
                    <th :colspan="totals.length" />
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="(row, r) in rows"
                    :key="row.id"
                    :class="{ 'fin-sheet-muted': row.muted }"
                    :data-finance-grid-row="row.id"
                >
                    <th
                        class="fin-sheet-name"
                        scope="row"
                        :data-colored="row.color ? 'true' : undefined"
                        :style="
                            row.color ? { '--fin-row': row.color } : undefined
                        "
                    >
                        <img
                            v-if="row.icon"
                            :src="row.icon"
                            alt=""
                            loading="lazy"
                        />
                        <span>
                            {{ row.label }}
                            <small v-if="row.sublabel">{{
                                row.sublabel
                            }}</small>
                        </span>
                    </th>
                    <template v-for="(group, g) in groups" :key="group.key">
                        <td
                            v-for="(column, c) in columns"
                            :key="column.key"
                            class="fin-sheet-cell"
                        >
                            <input
                                v-if="
                                    editing &&
                                    editing.row === r &&
                                    editing.col === g * columns.length + c
                                "
                                v-model="editing.text"
                                data-cell-input
                                inputmode="numeric"
                                autocomplete="off"
                                :aria-label="`${row.label}, ${group.label}, ${column.label}`"
                                @keydown="onEditKeydown"
                                @blur="finishEditing(true)"
                            />
                            <button
                                v-else
                                type="button"
                                :data-cell="`${r}-${g * columns.length + c}`"
                                :tabindex="
                                    active.row === r &&
                                    active.col === g * columns.length + c
                                        ? 0
                                        : -1
                                "
                                :aria-label="`${row.label}, ${group.label}, ${column.label}: ${plain(value(r, g, c))}`"
                                :data-note="
                                    marked && marked(r, g, c)
                                        ? 'true'
                                        : undefined
                                "
                                @focus="onFocus(r, g * columns.length + c)"
                                @click="choose(r, g * columns.length + c)"
                            >
                                <b
                                    v-if="count && count(r, g, c) > 1"
                                    class="fin-sheet-count"
                                    :title="t('Entries in this cell')"
                                    >{{ count(r, g, c) }}</b
                                >{{ cell(value(r, g, c)) }}
                            </button>
                        </td>
                    </template>
                    <td
                        v-for="total in totals"
                        :key="total.key"
                        class="fin-sheet-total"
                        :data-total="total.tone"
                        :class="tone(rowTotal(r, total.key), total.tone)"
                    >
                        {{ plain(rowTotal(r, total.key)) }}
                    </td>
                </tr>
                <tr v-if="!rows.length">
                    <td
                        class="fin-sheet-empty"
                        :colspan="1 + colCount + totals.length"
                    >
                        {{ t('No vehicles of this type.') }}
                    </td>
                </tr>
            </tbody>
            <tfoot v-if="rows.length">
                <tr>
                    <th class="fin-sheet-name" scope="row">
                        {{ footer.label }}
                    </th>
                    <template v-for="(group, g) in groups" :key="group.key">
                        <td
                            v-for="(column, c) in columns"
                            :key="column.key"
                            :class="
                                column.tone === 'expense'
                                    ? 'fin-expense'
                                    : 'fin-income'
                            "
                        >
                            {{ cell(footer.value(g, c)) }}
                        </td>
                    </template>
                    <td
                        v-for="total in totals"
                        :key="total.key"
                        class="fin-sheet-total"
                        :data-total="total.tone"
                        :class="tone(footer.total(total.key), total.tone)"
                    >
                        {{ plain(footer.total(total.key)) }}
                    </td>
                </tr>
                <tr v-if="footer.net" class="fin-sheet-net">
                    <th class="fin-sheet-name" scope="row">
                        {{ footer.net.label }}
                    </th>
                    <td
                        v-for="(group, g) in groups"
                        :key="group.key"
                        :colspan="columns.length"
                        :class="tone(footer.net.value(g), 'net')"
                    >
                        {{ plain(footer.net.value(g)) }}
                    </td>
                    <td :colspan="totals.length" />
                </tr>
            </tfoot>
        </table>
    </div>
</template>

<style scoped>
.fin-sheet {
    /* Month header colours, like the coloured month headers of the owner's workbook. */
    --fin-tone-1: #f97316;
    --fin-tone-2: #fb923c;
    --fin-tone-3: #facc15;
    --fin-tone-4: #a3e635;
    --fin-tone-5: #4ade80;
    --fin-tone-6: #2dd4bf;
    --fin-tone-7: #38bdf8;
    --fin-tone-8: #60a5fa;
    --fin-tone-9: #818cf8;
    --fin-tone-10: #c084fc;
    --fin-tone-11: #e879f9;
    --fin-tone-12: #f472b6;
    max-height: 75vh;
    overflow: auto;
    border: 1px solid var(--fin-line);
    border-radius: 10px;
    background: var(--fin-card);
}
table {
    border-collapse: separate;
    border-spacing: 0;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
}
th,
td {
    border-right: 1px solid var(--fin-line);
    border-bottom: 1px solid var(--fin-line);
    white-space: nowrap;
}
thead th {
    position: sticky;
    z-index: 2;
    color: #1c1209;
    font-weight: 700;
}
thead tr:first-child th {
    top: 0;
    height: 28px;
    padding: 0 8px;
}
thead tr:nth-child(2) th {
    top: 28px;
    height: 22px;
    padding: 0 6px;
    font-size: 11px;
    font-weight: 500;
}
thead tr:nth-child(3) th {
    top: 50px;
    height: 5px;
    padding: 0;
}
.fin-sheet-corner {
    left: 0;
    z-index: 3;
    min-width: 190px;
    background: var(--fin-accent);
    color: #fff;
    font-size: 15px;
}
thead tr:nth-child(3) .fin-sheet-corner {
    background: var(--fin-card);
}
.fin-sheet-total-head {
    min-width: 84px;
    background: var(--fin-card);
    color: var(--fin-text);
}
.fin-sheet-total-head[data-total='income'] {
    background: color-mix(in srgb, var(--fin-income) 22%, var(--fin-card));
}
.fin-sheet-total-head[data-total='expense'] {
    background: color-mix(in srgb, var(--fin-expense) 22%, var(--fin-card));
}
.fin-sheet-bands th:last-child {
    background: var(--fin-card);
}
[data-tone='1'] {
    background: var(--fin-tone-1);
}
[data-tone='2'] {
    background: var(--fin-tone-2);
}
[data-tone='3'] {
    background: var(--fin-tone-3);
}
[data-tone='4'] {
    background: var(--fin-tone-4);
}
[data-tone='5'] {
    background: var(--fin-tone-5);
}
[data-tone='6'] {
    background: var(--fin-tone-6);
}
[data-tone='7'] {
    background: var(--fin-tone-7);
}
[data-tone='8'] {
    background: var(--fin-tone-8);
}
[data-tone='9'] {
    background: var(--fin-tone-9);
}
[data-tone='10'] {
    background: var(--fin-tone-10);
}
[data-tone='11'] {
    background: var(--fin-tone-11);
}
[data-tone='12'] {
    background: var(--fin-tone-12);
}
.fin-sheet-name {
    position: sticky;
    left: 0;
    z-index: 1;
    min-width: 190px;
    max-width: 240px;
    background: var(--fin-card);
    padding: 4px 8px;
    text-align: left;
}
.fin-sheet-name[data-colored] {
    box-shadow: inset 6px 0 0 var(--fin-row);
    background: color-mix(in srgb, var(--fin-row) 22%, var(--fin-card));
    padding-left: 14px;
}
.fin-sheet-name img {
    display: inline-block;
    width: 36px;
    height: 24px;
    margin-right: 8px;
    border-radius: 4px;
    background: #000;
    object-fit: contain;
    vertical-align: middle;
}
.fin-sheet-name span {
    display: inline-block;
    max-width: 180px;
    overflow: hidden;
    text-overflow: ellipsis;
    vertical-align: middle;
    font-weight: 600;
}
.fin-sheet-name small {
    display: block;
    color: var(--fin-muted);
    font-size: 11px;
    font-weight: 400;
}
.fin-sheet-muted .fin-sheet-name,
.fin-sheet-muted .fin-sheet-cell {
    opacity: 0.55;
}
.fin-sheet-cell {
    min-width: 72px;
    padding: 0;
}
.fin-sheet-cell button {
    position: relative;
    display: block;
    width: 100%;
    height: 100%;
    min-height: 34px;
    padding: 4px 8px;
    color: var(--fin-text);
    text-align: right;
}
.fin-sheet-cell button:hover {
    background: color-mix(in srgb, var(--fin-accent) 10%, transparent);
}
.fin-sheet-cell button:focus-visible {
    outline: 2px solid var(--fin-accent);
    outline-offset: -2px;
}
/* A note on an entry: a small red corner, like a comment in Excel. */
.fin-sheet-cell button[data-note]::after {
    position: absolute;
    top: 0;
    right: 0;
    border-top: 7px solid #ef4444;
    border-left: 7px solid transparent;
    content: '';
}
.fin-sheet-cell input {
    display: block;
    width: 100%;
    min-height: 34px;
    border: 0;
    outline: 2px solid var(--fin-accent);
    outline-offset: -2px;
    background: var(--fin-card);
    padding: 4px 8px;
    color: var(--fin-text);
    font: inherit;
    text-align: right;
}
.fin-sheet-count {
    position: absolute;
    top: 2px;
    left: 3px;
    color: var(--fin-muted);
    font-size: 9px;
    font-weight: 600;
}
.fin-sheet-total {
    min-width: 84px;
    padding: 4px 8px;
    font-weight: 700;
    text-align: right;
}
.fin-sheet-total[data-total='income'] {
    background: color-mix(in srgb, var(--fin-income) 10%, var(--fin-card));
}
.fin-sheet-total[data-total='expense'] {
    background: color-mix(in srgb, var(--fin-expense) 10%, var(--fin-card));
}
tfoot td,
tfoot th {
    position: sticky;
    bottom: 0;
    background: var(--fin-card);
    padding: 6px 8px;
    font-weight: 700;
    text-align: right;
}
tfoot tr:first-child td,
tfoot tr:first-child th {
    bottom: 30px;
    border-top: 2px solid var(--fin-text);
}
tfoot tr:only-child td,
tfoot tr:only-child th {
    bottom: 0;
}
tfoot .fin-sheet-name {
    z-index: 2;
    text-align: left;
}
.fin-sheet-net td {
    font-size: 12px;
    text-align: center;
}
.fin-sheet-empty {
    padding: 20px;
    color: var(--fin-muted);
    text-align: center;
}
@media (max-width: 767px) {
    .fin-sheet-corner,
    .fin-sheet-name {
        min-width: 130px;
        max-width: 150px;
    }
    .fin-sheet-name img {
        display: none;
    }
    .fin-sheet-name span {
        max-width: 130px;
    }
}
</style>
