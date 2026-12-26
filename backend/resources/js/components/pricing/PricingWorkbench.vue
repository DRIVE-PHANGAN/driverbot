<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { Maximize2, Minimize2 } from '@lucide/vue';
import PricingSeasonMonths from '@/components/pricing/PricingSeasonMonths.vue';
import PricingCalendar from '@/components/pricing/PricingCalendar.vue';
import ColorSchemeManager from '@/components/ColorSchemeManager.vue';
import {
    readDisplayPreference,
    saveDisplayPreference,
} from '@/lib/displayPreferences';
import PanelMoveButtons from '@/components/pricing/PanelMoveButtons.vue';
import AdminSelect from '@/components/AdminSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useAdminCapabilities } from '@/composables/useAdminCapabilities';
import { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/bookings';
import {
    linkedPricing,
    pricingRequest,
    pricingSeasons,
    pricingTiers,
    pricingTierLabels,
    pricingSeasonLabels,
} from '@/lib/pricingTools';
import { clonePricingSettings } from '@/lib/pricingTools';
import type {
    PricingFleetVehicle,
    PricingPreset,
    PricingCalendarState,
} from '@/types';

const props = defineProps<{
    presets: PricingPreset[];
    seasonCalendar?: Array<'high' | 'middle' | 'low'>;
    calendarState?: PricingCalendarState;
}>();
const emit = defineEmits<{
    saved: [presets: PricingPreset[]];
    calendarSaved: [calendar: PricingCalendarState];
    edit: [preset: PricingPreset];
    copy: [preset: PricingPreset];
    removed: [id: number];
}>();
const { t, locale } = useLocale();
const { canDeleteRecords } = useAdminCapabilities();
const activeId = ref<number | null>(props.presets[0]?.id ?? null);
const selected = computed(() =>
    props.presets.find((p) => p.id === activeId.value),
);
const fleet = ref<PricingFleetVehicle[]>([]);
const error = ref('');
const status = ref('');
const busy = ref(false);
const pending = ref<null | (() => Promise<void>)>(null);
const confirmation = ref('');
const confirmOpen = ref(false);
const editing = ref(false);
const edited = ref<Record<number, PricingPreset>>({});
const start = ref('');
const end = ref('');
const days = ref(10);
const season = ref<'high' | 'middle' | 'low'>('high');
const quoteMode = ref<'calendar' | 'days'>('calendar');
const matrix = ref<Record<string, number[]> | null>(null);
type Quote = {
    total: number;
    days: number;
    season: string | null;
    season_days: Record<string, number>;
    completed_months: number;
    remainder_days: number;
    monthly_rate: number | null;
    remainder_total: number;
    mode: string;
    manual_total: boolean;
    tied_seasons: string[];
    blocks?: Array<{
        start_date: string;
        end_date: string;
        months: number;
        days: number;
        season: keyof typeof pricingSeasonLabels;
        subtotal: number;
        tied_seasons: string[];
    }>;
};
const quote = ref<Quote | null>(null);
const selectedVehicles = ref<number[]>([]);
const fleetTarget = ref<number | null>(null);
const rowTargets = ref<Record<number, number | null>>({});
const fleetSearch = ref('');
const filteredFleet = computed(() =>
    fleet.value.filter((v) =>
        `${v.external_code} ${v.name} ${v.inventory_code ?? ''}`
            .toLocaleLowerCase()
            .includes(fleetSearch.value.toLocaleLowerCase()),
    ),
);
type ImportPreview = {
    token: string;
    presets: { name: string }[];
    assignments: Record<string, string>;
    existing_presets: {
        id: number;
        name: string;
        version: number;
        linked_count: number;
    }[];
    vehicles: { id: number; name: string; external_code: string }[];
};
const importPreview = ref<ImportPreview | null>(null);
const mapping = ref<Record<string, number | null>>({});
const presetTargets = ref<Record<string, number | null>>({});
const fileInput = ref<HTMLInputElement | null>(null);
type PriceHover = { table: string; row: string; column: string };
const hovered = ref<PriceHover | null>(null);
// Crosshair highlight: the row, the column and the cell under the pointer.
function priceCellHover(table: string, row: string, column: string) {
    const current = hovered.value;
    const sameTable = current?.table === table;
    const sameColumn = sameTable && current?.column === column;

    return {
        'price-hover-column': sameColumn,
        'price-hover': sameColumn && current?.row === row,
    };
}
function priceRowHover(table: string, row: string) {
    return hovered.value?.table === table && hovered.value.row === row;
}
// Section order is a personal layout preference saved in the administrator's account.
const PANEL_ORDER_KEY = 'pricing_panel_order';
const defaultPanelOrder = [
    'colors',
    'presets',
    'calculator',
    'calendar',
    'fleet',
    'sheet',
] as const;
type PanelId = (typeof defaultPanelOrder)[number];
const panelOrder = ref<PanelId[]>([...defaultPanelOrder]);
function loadPanelOrder(): void {
    const saved = readDisplayPreference(PANEL_ORDER_KEY);

    // Accept only a complete permutation, so a renamed section never disappears.
    if (
        Array.isArray(saved) &&
        saved.length === defaultPanelOrder.length &&
        defaultPanelOrder.every((id) => saved.includes(id))
    ) {
        panelOrder.value = saved as PanelId[];
    }
}
function panelStyle(id: PanelId) {
    return { order: panelOrder.value.indexOf(id) + 1 };
}
function canMovePanel(id: PanelId, delta: -1 | 1): boolean {
    const target = panelOrder.value.indexOf(id) + delta;

    return target >= 0 && target < panelOrder.value.length;
}
function movePanel(id: PanelId, delta: -1 | 1): void {
    if (!canMovePanel(id, delta)) {
        return;
    }

    const next = [...panelOrder.value];
    const index = next.indexOf(id);
    [next[index], next[index + delta]] = [next[index + delta], next[index]];
    panelOrder.value = next;

    saveDisplayPreference(PANEL_ORDER_KEY, next);
}
// Table colours are a personal display preference saved in the administrator's account.
const TABLE_COLORS_KEY = 'pricing_table_colors';
const defaultTableColors = {
    highlight: '#ffd27a',
    seasonHigh: '#c44b53',
    seasonMiddle: '#c29e41',
    seasonLow: '#4ea063',
    // An empty colour follows the admin theme.
    background: '',
    text: '',
    muted: '',
    lines: '',
    divider: '',
    row: 22,
    column: 12,
    cell: 45,
    season: 30,
    dividerWidth: 3,
};
type TableColors = typeof defaultTableColors;
const fixedColorKeys = [
    'highlight',
    'seasonHigh',
    'seasonMiddle',
    'seasonLow',
] as const;
const themeColorKeys = [
    'background',
    'text',
    'muted',
    'lines',
    'divider',
] as const;
type ThemeColorKey = (typeof themeColorKeys)[number];
const numericColorKeys = [
    'row',
    'column',
    'cell',
    'season',
    'dividerWidth',
] as const;
const themeColorSources: Record<ThemeColorKey, string> = {
    background: '--card',
    text: '--foreground',
    muted: '--muted-foreground',
    lines: '--border',
    divider: '--foreground',
};
const colorControls = [
    { key: 'background', label: 'Background' },
    { key: 'text', label: 'Text' },
    { key: 'muted', label: 'Secondary text' },
    { key: 'lines', label: 'Grid lines' },
    { key: 'divider', label: 'Season divider' },
    { key: 'seasonHigh', label: 'High season' },
    { key: 'seasonMiddle', label: 'Middle season' },
    { key: 'seasonLow', label: 'Low season' },
    { key: 'highlight', label: 'Highlight colour' },
] as const;
const strengthControls = [
    { key: 'row', label: 'Row highlight', max: 60, unit: '%' },
    { key: 'column', label: 'Column highlight', max: 60, unit: '%' },
    { key: 'cell', label: 'Cell highlight', max: 90, unit: '%' },
    { key: 'season', label: 'Season brightness', max: 70, unit: '%' },
    { key: 'dividerWidth', label: 'Season divider width', max: 8, unit: 'px' },
] as const;
const tableColors = ref<TableColors>({ ...defaultTableColors });
// What the colour pickers show while a colour still follows the theme.
const themeColors = ref<Record<ThemeColorKey, string>>({
    background: '#000000',
    text: '#ffffff',
    muted: '#999999',
    lines: '#444444',
    divider: '#ffffff',
});
const tableColorStyle = computed(() => {
    const colors = tableColors.value;
    const style: Record<string, string> = {
        '--price-highlight': colors.highlight,
        '--price-season-high': colors.seasonHigh,
        '--price-season-middle': colors.seasonMiddle,
        '--price-season-low': colors.seasonLow,
        '--price-row-strength': `${colors.row}%`,
        '--price-column-strength': `${colors.column}%`,
        '--price-cell-strength': `${colors.cell}%`,
        '--price-season-strength': `${colors.season}%`,
        '--price-divider-width': `${colors.dividerWidth}px`,
    };

    for (const key of themeColorKeys) {
        if (colors[key] !== '') {
            style[`--price-table-${key}`] = colors[key];
        }
    }

    return style;
});
function readThemeColors(): void {
    try {
        const context = document.createElement('canvas').getContext('2d', {
            willReadFrequently: true,
        });
        const computedStyle = window.getComputedStyle(document.documentElement);

        if (!context) {
            return;
        }

        for (const key of themeColorKeys) {
            const value = computedStyle
                .getPropertyValue(themeColorSources[key])
                .trim();

            if (value === '') {
                continue;
            }

            context.clearRect(0, 0, 1, 1);
            context.fillStyle = value;
            context.fillRect(0, 0, 1, 1);
            const [red, green, blue] = context.getImageData(0, 0, 1, 1).data;

            themeColors.value[key] =
                '#' +
                [red, green, blue]
                    .map((part) => part.toString(16).padStart(2, '0'))
                    .join('');
        }
    } catch {
        // The pickers keep their neutral starting colours.
    }
}
function shownTableColor(key: (typeof colorControls)[number]['key']): string {
    const value = tableColors.value[key];

    if (value !== '') {
        return value;
    }

    return themeColors.value[key as ThemeColorKey];
}
function setTableColor(
    key: (typeof colorControls)[number]['key'],
    event: Event,
): void {
    tableColors.value[key] = (event.target as HTMLInputElement).value;
}
// Saved values are checked one by one before use.
function applyTableColors(saved: unknown): void {
    if (saved === null || typeof saved !== 'object') {
        return;
    }

    const source = saved as Record<string, unknown>;
    const next = { ...defaultTableColors };

    const isHex = (value: unknown): value is string =>
        typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value);

    for (const key of fixedColorKeys) {
        if (isHex(source[key])) {
            next[key] = source[key];
        }
    }

    for (const key of themeColorKeys) {
        if (isHex(source[key])) {
            next[key] = source[key];
        }
    }

    for (const key of numericColorKeys) {
        const value = source[key];

        if (typeof value === 'number' && value >= 0 && value <= 100) {
            next[key] = Math.round(value);
        }
    }

    tableColors.value = next;
}
function loadTableColors(): void {
    applyTableColors(readDisplayPreference(TABLE_COLORS_KEY));
}
function seasonEdge(tierIndex: number): Record<string, boolean> {
    return {
        'season-start': tierIndex === 0,
        'season-end': tierIndex === pricingTiers.length - 1,
    };
}
function resetTableColors(): void {
    tableColors.value = { ...defaultTableColors };
}
watch(tableColors, (value) => saveDisplayPreference(TABLE_COLORS_KEY, value), {
    deep: true,
});
let calculationGeneration = 0;
let workbenchDisposed = false;
const draggedPreset = ref<number | null>(null);
const seasonOptions = computed(() =>
    pricingSeasons.map((s) => ({ value: s, label: t(pricingSeasonLabels[s]) })),
);

const pricesDialog = ref<HTMLDialogElement | null>(null);
const pricesFullscreen = ref(false);
const pricesPanel = ref<HTMLDetailsElement | null>(null);
let returnFocus: HTMLElement | null = null;
let previousOverflow: string | undefined;
async function openPricesFullscreen(): Promise<void> {
    if (!pricesDialog.value || pricesFullscreen.value) {
        return;
    }

    returnFocus =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    previousOverflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';
    pricesDialog.value.showModal();
    pricesFullscreen.value = true;
    await nextTick();

    if (pricesPanel.value) {
        pricesPanel.value.open = true;
    }

    pricesDialog.value
        .querySelector<HTMLElement>('[data-prices-fullscreen-toggle]')
        ?.focus();
}
async function closePricesFullscreen(restoreFocus = true): Promise<void> {
    pricesDialog.value?.close();
    pricesFullscreen.value = false;

    if (previousOverflow !== undefined) {
        document.documentElement.style.overflow = previousOverflow;
    }

    previousOverflow = undefined;
    await nextTick();

    if (restoreFocus) {
        returnFocus?.focus({ preventScroll: true });
    }
}
onBeforeUnmount(() => {
    workbenchDisposed = true;
    calculationGeneration++;

    if (previousOverflow !== undefined) {
        document.documentElement.style.overflow = previousOverflow;
    }
});
async function calendarSaved(
    presets: PricingPreset[],
    calendar: Array<'high' | 'middle' | 'low'>,
    state: PricingCalendarState,
): Promise<void> {
    emit('saved', presets);
    emit('calendarSaved', state);
    await nextTick();
    await run(async () => {
        await loadFleet();
        await calculate();
    });
}

async function editPreset(
    mode: 'edit' | 'copy',
    preset: PricingPreset,
): Promise<void> {
    if (pricesFullscreen.value) {
        await closePricesFullscreen(false);
    }

    if (mode === 'edit') {
        emit('edit', preset);
    } else {
        emit('copy', preset);
    }
}

function format(value: number | null | undefined): string {
    return value == null
        ? '—'
        : new Intl.NumberFormat(
              locale.value === 'ru' ? 'ru-RU' : 'en-US',
          ).format(value);
}
function shown(preset: PricingPreset): PricingPreset {
    return edited.value[preset.id] ?? preset;
}
function beginEdit(
    preset: PricingPreset,
    s: (typeof pricingSeasons)[number],
    tier: (typeof pricingTiers)[number],
    event: Event,
): void {
    const draft =
        edited.value[preset.id] ??
        (JSON.parse(JSON.stringify(preset)) as PricingPreset);
    draft.calculation_settings = clonePricingSettings(
        draft.calculation_settings,
    );
    const value = Number((event.target as HTMLInputElement).value);
    draft.prices[s][tier] = value;

    if (draft.calculation_settings) {
        if (s === 'high') {
            draft.prices = linkedPricing(
                draft.prices,
                draft.calculation_settings,
            );
        } else {
            draft.calculation_settings.prefs[
                s === 'middle' ? 'linkMiddle' : 'linkLow'
            ] = false;
        }
    }

    edited.value[preset.id] = draft;
}
function ask(message: string, action: () => Promise<void>): void {
    if (pricesFullscreen.value) {
        void closePricesFullscreen(false);
    }

    confirmation.value = message;
    pending.value = action;
    confirmOpen.value = true;
}
async function run(action: () => Promise<void>): Promise<void> {
    if (workbenchDisposed) {
        return;
    }

    busy.value = true;
    error.value = '';
    status.value = '';

    try {
        await action();
    } catch (e) {
        if (workbenchDisposed) {
            return;
        }

        error.value =
            e instanceof Error
                ? e.message
                : t('Could not complete pricing operation.');
    } finally {
        if (!workbenchDisposed) {
            busy.value = false;
        }
    }
}
async function confirm(): Promise<void> {
    confirmOpen.value = false;
    const action = pending.value;
    pending.value = null;

    if (action) {
        await run(action);
    }
}
async function loadFleet(): Promise<void> {
    if (workbenchDisposed) {
        return;
    }

    const result = await pricingRequest('/pricing-presets/fleet');

    if (workbenchDisposed) {
        return;
    }

    fleet.value = result.data as PricingFleetVehicle[];
    fleet.value.forEach((v) => {
        rowTargets.value[v.id] = v.pricing_preset_id;
    });
}
async function calculate(): Promise<void> {
    const generation = ++calculationGeneration;

    if (workbenchDisposed) {
        return;
    }

    const preset = selected.value;

    if (!preset?.calculation_settings || !props.calendarState?.active) {
        matrix.value = null;
        quote.value = null;

        return;
    }

    const query =
        quoteMode.value === 'calendar' && start.value && end.value
            ? new URLSearchParams({
                  starts_on: start.value,
                  ends_on: end.value,
              })
            : new URLSearchParams({
                  days: String(days.value),
                  season: season.value,
              });
    let result: Record<string, unknown>;

    try {
        result = await pricingRequest(
            `/pricing-presets/${preset.id}/calculate?${query}`,
        );
    } catch (error) {
        if (workbenchDisposed || generation !== calculationGeneration) {
            return;
        }

        throw error;
    }

    if (
        workbenchDisposed ||
        generation !== calculationGeneration ||
        selected.value?.id !== preset.id ||
        selected.value?.version !== preset.version
    ) {
        return;
    }

    if (Number(result.version) !== preset.version) {
        throw new Error(
            t('This preset changed. Refresh the page before calculating.'),
        );
    }

    matrix.value = result.matrix as Record<string, number[]>;
    // A preliminary request to fetch the matrix is not a calendar quote.
    quote.value =
        quoteMode.value === 'calendar' && (!start.value || !end.value)
            ? null
            : (result.data as Quote);
}
function reorder(from: number, to: number): void {
    if (
        editing.value ||
        busy.value ||
        from === to ||
        to < 0 ||
        to >= props.presets.length
    ) {
        return;
    }

    const reordered = [...props.presets];
    const [moved] = reordered.splice(from, 1);
    reordered.splice(to, 0, moved);
    void run(async () => {
        const result = await pricingRequest(
            '/pricing-presets/reorder',
            'POST',
            {
                confirmed: true,
                calendar_revision: props.calendarState?.revision,
                presets: reordered.map((p) => ({
                    id: p.id,
                    version: p.version,
                })),
            },
        );

        if (!workbenchDisposed) {
            emit('saved', result.data as PricingPreset[]);
            // Update the parent props and versions before accepting another move.
            await nextTick();
        }
    });
}
function removePreset(preset: PricingPreset): void {
    ask(t('Delete unused preset :name?', { name: preset.name }), async () => {
        await pricingRequest(`/pricing-presets/${preset.id}`, 'DELETE', {
            confirmed: true,
            calendar_revision: props.calendarState?.revision,
            version: preset.version,
        });
        emit('removed', preset.id);
    });
}
function saveTable(): void {
    const drafts = Object.values(edited.value);
    ask(
        t(
            'Save :count edited presets and update their linked vehicles for future quotes?',
            { count: drafts.length },
        ),
        async () => {
            const result = await pricingRequest(
                '/pricing-presets/bulk',
                'PATCH',
                {
                    confirmed: true,
                    calendar_revision: props.calendarState?.revision,
                    presets: drafts.map((p) => ({
                        id: p.id,
                        version: p.version,
                        expected_linked_vehicles_count: p.linked_vehicles_count,
                        prices: p.prices,
                        calculation_settings: p.calculation_settings ?? null,
                    })),
                },
            );
            emit('saved', result.data as PricingPreset[]);
            edited.value = {};
            editing.value = false;
            await loadFleet();
            status.value = t('Pricing presets saved.');
        },
    );
}
function assign(
    vehicles: PricingFleetVehicle[],
    targetId: number | null,
): void {
    const target = props.presets.find((p) => p.id === targetId);

    if (!target || !vehicles.length) {
        return;
    }

    ask(
        t('Assign :preset to :count vehicles for future quotes?', {
            preset: target.name,
            count: vehicles.length,
        }),
        async () => {
            await pricingRequest('/pricing-presets/assignments', 'POST', {
                confirmed: true,
                calendar_revision: props.calendarState?.revision,
                preset_id: target.id,
                preset_version: target.version,
                vehicles: vehicles.map((v) => ({
                    id: v.id,
                    expected_preset_id: v.pricing_preset_id,
                    expected_revision: v.pricing_revision,
                })),
            });
            await loadFleet();
            selectedVehicles.value = [];
            const response = await pricingRequest('/pricing-presets');
            emit('saved', response.data as PricingPreset[]);
            status.value = t('Fleet assignments saved.');
        },
    );
}
async function readFile(event: Event): Promise<void> {
    if (pricesFullscreen.value) {
        await closePricesFullscreen(false);
    }

    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];

    if (!file) {
        return;
    }

    await run(async () => {
        if (file.size > 2000000) {
            throw new Error(t('Settings file must not exceed 2 MB.'));
        }

        const result = await pricingRequest(
            '/pricing-presets/import-preview',
            'POST',
            {
                payload: JSON.parse(await file.text()),
                calendar_revision: props.calendarState?.revision,
            },
        );
        importPreview.value = result as unknown as ImportPreview;
        mapping.value = Object.fromEntries(
            Object.keys(importPreview.value.assignments).map((id) => [
                id,
                null,
            ]),
        );
        presetTargets.value = Object.fromEntries(
            importPreview.value.presets.map((p) => [p.name, null]),
        );
    });
    input.value = '';
}
function commitImport(): void {
    const preview = importPreview.value;

    if (!preview) {
        return;
    }

    ask(
        t(
            'Import :count presets with the mappings below? Existing bookings will not change.',
            { count: preview.presets.length },
        ),
        async () => {
            const result = await pricingRequest(
                '/pricing-presets/import-commit',
                'POST',
                {
                    token: preview.token,
                    confirmed: true,
                    calendar_revision: props.calendarState?.revision,
                    preset_targets: presetTargets.value,
                    mapping: mapping.value,
                },
            );
            importPreview.value = null;
            await loadFleet();
            const response = await pricingRequest('/pricing-presets');
            emit('saved', response.data as PricingPreset[]);
            status.value = t(
                'Import complete. Assigned: :assigned. Skipped: :skipped.',
                {
                    assigned: Number(result.assigned),
                    skipped: Number(result.skipped),
                },
            );
        },
    );
}
function csv(): void {
    if (!matrix.value || !selected.value) {
        return;
    }

    const rows = [
        ['Season', 'Days', 'Total THB', 'THB/day'],
        ...pricingSeasons.flatMap((s) =>
            matrix.value![s].map((v, i) => [
                s,
                String(i + 1),
                String(v),
                (v / (i + 1)).toFixed(2),
            ]),
        ),
    ];
    const url = URL.createObjectURL(
        new Blob(['\uFEFF' + rows.map((r) => r.join(';')).join('\r\n')], {
            type: 'text/csv;charset=utf-8',
        }),
    );
    const link = document.createElement('a');
    link.href = url;
    link.download = `preset-${selected.value.id}-daily-prices.csv`;
    link.click();
    URL.revokeObjectURL(url);
}
watch(
    () => props.presets,
    () => {
        if (!props.presets.some((p) => p.id === activeId.value)) {
            activeId.value = props.presets[0]?.id ?? null;
        }
    },
    { deep: true },
);
watch(
    () => [selected.value, props.calendarState?.revision],
    () => {
        quote.value = null;
        matrix.value = null;
        void run(calculate);
    },
    { deep: true },
);
watch([start, end, days, season, quoteMode], () => {
    quote.value = null;
    calculationGeneration++;
});
onMounted(() => {
    readThemeColors();
    loadTableColors();
    loadPanelOrder();
    void run(async () => {
        await loadFleet();
        await calculate();
    });
});
</script>

<template>
    <div
        class="pricing-workbench mt-6 flex flex-col gap-5"
        :style="tableColorStyle"
    >
        <p
            v-if="error"
            role="alert"
            class="rounded-lg border border-destructive p-3 text-sm text-destructive"
        >
            {{ error }}
            {{
                t(
                    'Your draft is retained. Refresh the page or preview after a conflict before trying again.',
                )
            }}
        </p>
        <p v-if="status" role="status" class="rounded-lg border p-3 text-sm">
            {{ status }}
        </p>
        <details
            class="pricing-panel table-colors-panel"
            data-table-colors
            data-panel="colors"
            :style="panelStyle('colors')"
        >
            <summary>
                {{ t('Table colours') }}
                <PanelMoveButtons
                    :can-up="canMovePanel('colors', -1)"
                    :can-down="canMovePanel('colors', 1)"
                    @up="movePanel('colors', -1)"
                    @down="movePanel('colors', 1)"
                />
            </summary>
            <p class="mt-2 text-sm text-muted-foreground">
                {{ t('Applies to both price tables. Saved in your account.') }}
            </p>
            <div class="table-colors-grid">
                <label v-for="control in colorControls" :key="control.key">
                    <span>{{ t(control.label) }}</span>
                    <input
                        type="color"
                        :value="shownTableColor(control.key)"
                        :data-table-color="control.key"
                        @input="setTableColor(control.key, $event)"
                    />
                </label>
            </div>
            <div class="table-colors-grid">
                <label v-for="control in strengthControls" :key="control.key">
                    <span
                        >{{ t(control.label) }}
                        <output
                            >{{ tableColors[control.key]
                            }}{{ control.unit }}</output
                        ></span
                    >
                    <input
                        v-model.number="tableColors[control.key]"
                        type="range"
                        min="0"
                        :max="control.max"
                        step="1"
                        :data-table-color="control.key"
                    />
                </label>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="resetTableColors"
                    >{{ t('Reset colours') }}</Button
                >
            </div>
            <ColorSchemeManager
                storage-key="pricing_table_color_schemes"
                :values="tableColors"
                @apply="applyTableColors"
            />
        </details>
        <dialog
            ref="pricesDialog"
            class="prices-fullscreen-dialog"
            aria-labelledby="prices-panel-title"
            @cancel.prevent="closePricesFullscreen()"
        />
        <Teleport :to="pricesDialog ?? 'body'" :disabled="!pricesFullscreen">
            <details
                ref="pricesPanel"
                class="pricing-panel prices-panel"
                data-panel="presets"
                :style="panelStyle('presets')"
                open
            >
                <summary id="prices-panel-title">
                    {{ t('Bike group price presets') }}
                    <PanelMoveButtons
                        v-if="!pricesFullscreen"
                        class="beside-fullscreen"
                        :can-up="canMovePanel('presets', -1)"
                        :can-down="canMovePanel('presets', 1)"
                        @up="movePanel('presets', -1)"
                        @down="movePanel('presets', 1)"
                    /><button
                        type="button"
                        class="fullscreen-toggle"
                        data-prices-fullscreen-toggle
                        :aria-label="
                            pricesFullscreen
                                ? t('Exit full screen')
                                : t('Full screen')
                        "
                        :aria-pressed="pricesFullscreen"
                        @click.prevent.stop="
                            pricesFullscreen
                                ? closePricesFullscreen()
                                : openPricesFullscreen()
                        "
                    >
                        <Minimize2
                            v-if="pricesFullscreen"
                            class="size-4"
                        /><Maximize2 v-else class="size-4" />
                    </button>
                </summary>
                <div
                    class="flex flex-wrap items-center justify-between gap-3 py-4"
                >
                    <label class="text-sm"
                        ><input
                            v-model="editing"
                            type="checkbox"
                            :disabled="busy"
                        />
                        {{ t('Edit prices directly in the table') }}</label
                    >
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="editing"
                            type="button"
                            :disabled="busy || !Object.keys(edited).length"
                            @click="saveTable"
                            >{{ t('Save changes') }}</Button
                        ><Button
                            v-if="Object.keys(edited).length"
                            variant="outline"
                            :disabled="busy"
                            @click="
                                edited = {};
                                editing = false;
                            "
                            >{{ t('Discard table edits') }}</Button
                        ><a
                            class="pricing-link"
                            href="/pricing-presets/export"
                            >{{ t('Export settings to JSON') }}</a
                        ><Button
                            type="button"
                            variant="outline"
                            :disabled="busy"
                            @click="fileInput?.click()"
                            >{{ t('Import settings from JSON') }}</Button
                        ><input
                            ref="fileInput"
                            type="file"
                            accept=".json,application/json"
                            hidden
                            @change="readFile"
                        />
                    </div>
                </div>
                <p class="mb-3 text-sm text-muted-foreground">
                    {{
                        t(
                            'Select a model to see its daily matrix and rental quote. Hover a package price to see its daily rate.',
                        )
                    }}
                </p>
                <div
                    class="pricing-scroll"
                    data-preset-pricing-scroll
                    tabindex="0"
                    role="region"
                    :aria-label="t('Bike group price presets')"
                >
                    <table
                        class="preset-price-table"
                        :class="{ 'preset-prices-editing': editing }"
                        data-preset-price-table
                        @pointerleave="hovered = null"
                    >
                        <colgroup>
                            <col class="preset-index-column" />
                            <col class="preset-model-column" />
                            <col
                                v-for="column in 15"
                                :key="column"
                                class="preset-price-column"
                            />
                            <col class="preset-actions-column" />
                        </colgroup>
                        <thead>
                            <tr>
                                <th rowspan="2">№</th>
                                <th rowspan="2">{{ t('Bike model') }}</th>
                                <th
                                    v-for="s in pricingSeasons"
                                    :key="s"
                                    colspan="5"
                                    :class="`season-${s} season-start season-end`"
                                    :data-price-season="s"
                                >
                                    {{ t(pricingSeasonLabels[s]) }}
                                </th>
                                <th rowspan="2" data-price-actions>
                                    {{ t('Actions') }}
                                </th>
                            </tr>
                            <tr>
                                <template v-for="s in pricingSeasons" :key="s"
                                    ><th
                                        v-for="(
                                            tier, tierIndex
                                        ) in pricingTiers"
                                        :key="tier"
                                        :class="[
                                            `season-${s}`,
                                            seasonEdge(tierIndex),
                                        ]"
                                    >
                                        {{ t(pricingTierLabels[tier]) }}
                                    </th></template
                                >
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="(preset, index) in presets"
                                :key="preset.id"
                                :draggable="!editing && !busy"
                                @dragstart="draggedPreset = index"
                                @dragover.prevent
                                @drop.prevent="
                                    draggedPreset !== null &&
                                        reorder(draggedPreset, index);
                                    draggedPreset = null;
                                "
                                :class="{
                                    'selected-price-row':
                                        preset.id === activeId,
                                    'price-hover-row': priceRowHover(
                                        'presets',
                                        String(preset.id),
                                    ),
                                }"
                            >
                                <td>{{ index + 1 }}</td>
                                <th>
                                    <button
                                        type="button"
                                        @click="activeId = preset.id"
                                    >
                                        {{ preset.name }}</button
                                    ><small>{{
                                        preset.calculation_settings
                                            ? t('Calculator rules')
                                            : t('Legacy calculation')
                                    }}</small>
                                </th>
                                <template v-for="s in pricingSeasons" :key="s"
                                    ><td
                                        v-for="(
                                            tier, tierIndex
                                        ) in pricingTiers"
                                        :key="tier"
                                        :class="[
                                            `season-${s}`,
                                            seasonEdge(tierIndex),
                                            priceCellHover(
                                                'presets',
                                                String(preset.id),
                                                `${s}:${tier}`,
                                            ),
                                        ]"
                                        :title="`${format(Math.round(shown(preset).prices[s][tier] / [1, 7, 14, 21, 30][tierIndex]))} THB/${t('day')}`"
                                        @pointerover="
                                            hovered = {
                                                table: 'presets',
                                                row: String(preset.id),
                                                column: `${s}:${tier}`,
                                            }
                                        "
                                    >
                                        <Input
                                            v-if="editing"
                                            class="price-input"
                                            type="number"
                                            min="1"
                                            max="100000000"
                                            step="1"
                                            inputmode="numeric"
                                            :model-value="
                                                shown(preset).prices[s][tier]
                                            "
                                            :disabled="busy"
                                            :aria-label="`${preset.name} ${t(pricingSeasonLabels[s])} ${t(pricingTierLabels[tier])}`"
                                            @input="
                                                beginEdit(
                                                    preset,
                                                    s,
                                                    tier,
                                                    $event,
                                                )
                                            "
                                        /><span v-else>{{
                                            format(preset.prices[s][tier])
                                        }}</span>
                                    </td></template
                                >
                                <td>
                                    <div class="preset-actions">
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                busy || editing || index === 0
                                            "
                                            :aria-label="`${t('Move up')} ${preset.name}`"
                                            @click="reorder(index, index - 1)"
                                            >↑</Button
                                        ><Button
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                busy ||
                                                editing ||
                                                index === presets.length - 1
                                            "
                                            :aria-label="`${t('Move down')} ${preset.name}`"
                                            @click="reorder(index, index + 1)"
                                            >↓</Button
                                        >
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            @click="editPreset('edit', preset)"
                                            >{{ t('Edit') }}</Button
                                        ><Button
                                            variant="outline"
                                            size="sm"
                                            @click="editPreset('copy', preset)"
                                            >{{ t('Copy') }}</Button
                                        >
                                        <Button
                                            v-if="canDeleteRecords"
                                            variant="outline"
                                            size="sm"
                                            :disabled="
                                                busy ||
                                                editing ||
                                                preset.linked_vehicles_count > 0
                                            "
                                            @click="removePreset(preset)"
                                            >{{ t('Delete') }}</Button
                                        >
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
        </Teleport>

        <section v-if="importPreview" class="pricing-panel space-y-4">
            <h2 class="font-semibold">
                {{ t('Import preview and explicit mapping') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'No changes have been saved. Source IDs are labels from the file. Choose real vehicles explicitly or leave them skipped. No vehicles are created.',
                    )
                }}
            </p>
            <div class="grid gap-3 lg:grid-cols-2">
                <label
                    v-for="preset in importPreview.presets"
                    :key="preset.name"
                    class="text-sm"
                    >{{ preset.name
                    }}<AdminSelect
                        v-model="presetTargets[preset.name]"
                        :options="[
                            { value: null, label: t('Create new preset') },
                            ...importPreview.existing_presets.map((p) => ({
                                value: p.id,
                                label: `#${p.id} ${p.name} · v${p.version} · ${p.linked_count} ${t('linked vehicles')}`,
                            })),
                        ]"
                /></label>
            </div>
            <div class="grid gap-3 lg:grid-cols-2">
                <label
                    v-for="(group, id) in importPreview.assignments"
                    :key="id"
                    class="text-sm"
                    >{{ id }} · {{ group
                    }}<AdminSelect
                        v-model="mapping[id]"
                        :options="[
                            { value: null, label: t('Skip this vehicle') },
                            ...importPreview.vehicles.map((v) => ({
                                value: v.id,
                                label: `#${v.id} ${v.external_code} · ${v.name}`,
                            })),
                        ]"
                /></label>
            </div>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Preview expires in 20 minutes. Existing preset targets keep their vehicle-type restriction and update all linked vehicles. Review every target before confirming.',
                    )
                }}
            </p>
            <div class="flex gap-2">
                <Button :disabled="busy" @click="commitImport">{{
                    t('Confirm import')
                }}</Button
                ><Button
                    variant="outline"
                    :disabled="busy"
                    @click="importPreview = null"
                    >{{ t('Cancel') }}</Button
                >
            </div>
        </section>

        <details
            class="pricing-panel"
            data-panel="calculator"
            :style="panelStyle('calculator')"
            open
        >
            <summary>
                <PanelMoveButtons
                    :can-up="canMovePanel('calculator', -1)"
                    :can-down="canMovePanel('calculator', 1)"
                    @up="movePanel('calculator', -1)"
                    @down="movePanel('calculator', 1)"
                />
                {{ t('Daily prices and rental period calculator') }}
            </summary>
            <div class="my-4 max-w-md">
                <AdminSelect
                    v-model="activeId"
                    :options="
                        presets.map((p) => ({ value: p.id, label: p.name }))
                    "
                    :aria-label="t('Price preset')"
                />
                <div v-if="selected" class="mt-3 flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="emit('edit', selected)"
                        >{{ t('Edit pricing preset') }}</Button
                    ><Button
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="emit('copy', selected)"
                        >{{ t('Copy') }}</Button
                    >
                </div>
            </div>
            <p
                v-if="selected && !selected.calculation_settings"
                class="rounded border p-3 text-sm"
            >
                {{
                    t(
                        'This preset uses legacy calculation. Enable calculator rules in Edit to use the matrix and preview. Existing vehicles are not switched automatically.',
                    )
                }}
            </p>
            <template v-if="selected?.calculation_settings">
                <p class="mb-3 text-sm text-muted-foreground">
                    {{
                        t(
                            'Monthly package applies from day :day, except exact base-package anchors. Calendar months are calculated separately.',
                            {
                                day: selected.calculation_settings.rules.monthly
                                    ? selected.calculation_settings.rules
                                          .monthlyStart
                                    : 30,
                            },
                        )
                    }}
                </p>
                <h3 class="mb-3 font-semibold">
                    {{ t('Daily prices — all seasons') }} · {{ selected.name }}
                </h3>
                <div v-if="matrix" class="pricing-scroll">
                    <table class="daily-price-table">
                        <thead>
                            <tr>
                                <th>{{ t('Season / metric') }}</th>
                                <th
                                    v-for="day in 31"
                                    :key="day"
                                    :class="{
                                        milestone: [
                                            1, 7, 14, 21, 30, 31,
                                        ].includes(day),
                                    }"
                                >
                                    {{ day }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="s in pricingSeasons" :key="s"
                                ><tr
                                    :class="`season-${s}`"
                                    class="season-first-row"
                                >
                                    <th>{{ t(pricingSeasonLabels[s]) }}</th>
                                    <td
                                        v-for="(amount, index) in matrix[s]"
                                        :key="index"
                                        :title="`${format(Math.round(amount / (index + 1)))} THB/${t('day')}`"
                                    >
                                        {{ format(amount) }}
                                    </td>
                                </tr>
                                <tr :class="`season-${s}`" class="average-row">
                                    <th>{{ t('Per day') }}</th>
                                    <td
                                        v-for="(amount, index) in matrix[s]"
                                        :key="index"
                                    >
                                        {{
                                            format(
                                                Math.round(
                                                    amount / (index + 1),
                                                ),
                                            )
                                        }}
                                    </td>
                                </tr></template
                            >
                        </tbody>
                    </table>
                </div>
                <Button
                    class="mt-3"
                    variant="outline"
                    :disabled="!matrix"
                    @click="csv"
                    >{{ t('Download CSV') }}</Button
                >
                <div
                    class="mt-6 grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-4"
                >
                    <label class="text-sm"
                        >{{ t('Calculation mode')
                        }}<AdminSelect
                            v-model="quoteMode"
                            :options="[
                                {
                                    value: 'calendar',
                                    label: t('Calendar dates'),
                                },
                                {
                                    value: 'days',
                                    label: t('Preliminary: days only'),
                                },
                            ]"
                            @update:model-value="quote = null"
                    /></label>
                    <div v-if="quoteMode === 'calendar'" class="sm:col-span-2">
                        <p class="mb-1 text-sm">{{ t('Rental period') }}</p>
                        <PricingCalendar
                            v-model:start="start"
                            v-model:end="end"
                            :season-calendar="
                                selected.calculation_settings.prefs
                                    .seasonCalendar
                            "
                        />
                    </div>
                    <template v-else
                        ><label class="text-sm"
                            >{{ t('Number of days')
                            }}<Input
                                v-model.number="days"
                                type="number"
                                min="1"
                                max="365" /></label
                        ><label class="text-sm"
                            >{{ t('Season')
                            }}<AdminSelect
                                v-model="season"
                                :options="seasonOptions" /></label
                    ></template>
                    <Button
                        :disabled="
                            busy ||
                            (quoteMode === 'calendar' && (!start || !end))
                        "
                        @click="run(calculate)"
                        >{{ t('Calculate') }}</Button
                    >
                </div>
                <p class="mt-3 text-sm text-muted-foreground">
                    {{
                        quoteMode === 'calendar'
                            ? t(
                                  'Each rental month starts on the pickup day of the month, or the last day of a shorter month. Each month and the remaining days use their majority season. A tie uses the cheaper monthly price. The return day is excluded.',
                              )
                            : t(
                                  'Preliminary only: uses 31-day blocks. Enter calendar dates for an actual booking; the total can differ.',
                              )
                    }}
                </p>
                <div
                    v-if="quote"
                    class="mt-4 rounded-lg border p-4"
                    role="status"
                >
                    <p class="text-2xl font-semibold">
                        {{ format(quote.total) }} THB
                        <small class="text-sm font-normal"
                            >· {{ quote.days }} {{ t('days') }}</small
                        >
                    </p>
                    <p class="mt-2 text-sm">
                        {{ t('Average') }}
                        {{ format(Math.round(quote.total / quote.days)) }}
                        THB/{{ t('day') }}
                        <span v-if="quote.season">
                            ·
                            {{
                                t(
                                    pricingSeasonLabels[
                                        quote.season as keyof typeof pricingSeasonLabels
                                    ],
                                )
                            }}
                        </span>
                    </p>
                    <p v-if="!quote.blocks" class="mt-2 text-sm">
                        {{ quote.completed_months }}
                        {{ t('31-day periods') }} ×
                        {{ format(quote.monthly_rate) }} THB +
                        {{ quote.remainder_days }} {{ t('days') }}:
                        {{ format(quote.remainder_total) }} THB
                        <span v-if="quote.manual_total"
                            >· {{ t('Manual total override') }}</span
                        >
                    </p>
                    <div v-if="quote.blocks" class="mt-2 space-y-2 text-sm">
                        <p
                            v-for="(block, index) in quote.blocks"
                            :key="index"
                            :data-pricing-block="index"
                        >
                            <span v-if="quote.manual_total"
                                >{{
                                    t('Automatic calculation before override')
                                }}
                                ·
                            </span>
                            {{ formatDate(block.start_date) }} –
                            {{ formatDate(block.end_date) }} ·
                            {{
                                block.months === 1
                                    ? t('1 month')
                                    : t('Additional days')
                            }}
                            · {{ block.days }} {{ t('days') }} ·
                            {{ t(pricingSeasonLabels[block.season]) }}:
                            {{ format(block.subtotal) }} THB
                            <span v-if="block.tied_seasons.length > 1">
                                ·
                                {{
                                    t('Tie: cheaper monthly package selected')
                                }}</span
                            >
                        </p>
                        <p v-if="quote.manual_total">
                            {{ t('Manual total override') }}:
                            {{ format(quote.total) }} THB
                        </p>
                    </div>
                    <p
                        v-if="quote.mode === 'calendar' && !quote.blocks"
                        class="mt-2 text-sm"
                    >
                        {{
                            pricingSeasons
                                .map(
                                    (s) =>
                                        `${t(pricingSeasonLabels[s])}: ${quote!.season_days[s]}`,
                                )
                                .join(' · ')
                        }}<span v-if="quote.tied_seasons.length > 1">
                            ·
                            {{
                                t('Tie: cheaper monthly package selected')
                            }}</span
                        >
                    </p>
                </div>
            </template>
        </details>

        <details
            class="pricing-panel"
            data-panel="calendar"
            :style="panelStyle('calendar')"
            open
        >
            <summary>
                {{ t('Season calendar: months and seasons') }}
                <PanelMoveButtons
                    :can-up="canMovePanel('calendar', -1)"
                    :can-down="canMovePanel('calendar', 1)"
                    @up="movePanel('calendar', -1)"
                    @down="movePanel('calendar', 1)"
                />
            </summary>
            <PricingSeasonMonths
                :calendar="seasonCalendar"
                :state="calendarState"
                :disabled="busy || editing"
                @saved="calendarSaved"
            />
            <p v-if="editing" class="py-2 text-sm text-muted-foreground">
                {{
                    t('Finish or discard table edits before changing seasons.')
                }}
            </p>
        </details>
        <details
            class="pricing-panel"
            data-panel="fleet"
            :style="panelStyle('fleet')"
            open
        >
            <summary>
                {{ t('Current fleet and preset assignments') }}
                <PanelMoveButtons
                    :can-up="canMovePanel('fleet', -1)"
                    :can-down="canMovePanel('fleet', 1)"
                    @up="movePanel('fleet', -1)"
                    @down="movePanel('fleet', 1)"
                />
            </summary>
            <p class="my-3 text-sm text-muted-foreground">
                {{
                    t(
                        'Real fleet records only. Legacy vehicles keep their existing calculation until an explicit calculator preset assignment. Existing bookings are not recalculated.',
                    )
                }}
            </p>
            <div class="mb-4 grid gap-3 sm:grid-cols-3">
                <Input
                    v-model="fleetSearch"
                    :placeholder="t('Search fleet')"
                    :aria-label="t('Search fleet')"
                /><AdminSelect
                    v-model="fleetTarget"
                    :options="[
                        {
                            value: null,
                            label: t('Choose preset for selected vehicles'),
                        },
                        ...presets.map((p) => ({ value: p.id, label: p.name })),
                    ]"
                /><Button
                    :disabled="busy || !fleetTarget || !selectedVehicles.length"
                    @click="
                        assign(
                            fleet.filter((v) =>
                                selectedVehicles.includes(v.id),
                            ),
                            fleetTarget,
                        )
                    "
                    >{{ t('Assign to selected vehicles') }} ({{
                        selectedVehicles.length
                    }})</Button
                >
            </div>
            <div class="pricing-scroll">
                <table class="fleet-assignment-table">
                    <thead>
                        <tr>
                            <th>{{ t('Select') }}</th>
                            <th>{{ t('Code') }}</th>
                            <th>{{ t('Model / description') }}</th>
                            <th>{{ t('Category') }}</th>
                            <th>{{ t('Visibility') }}</th>
                            <th>{{ t('Calculation mode') }}</th>
                            <th>{{ t('Price preset') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="vehicle in filteredFleet" :key="vehicle.id">
                            <td>
                                <input
                                    v-model="selectedVehicles"
                                    :value="vehicle.id"
                                    type="checkbox"
                                    :aria-label="`${t('Select')} ${vehicle.name}`"
                                />
                            </td>
                            <td>
                                #{{ vehicle.id }} · {{ vehicle.external_code }}
                            </td>
                            <th>
                                {{ vehicle.name
                                }}<small
                                    >{{ vehicle.inventory_code }}
                                    {{ vehicle.year }}</small
                                >
                            </th>
                            <td>{{ vehicle.category }}</td>
                            <td>
                                {{
                                    t(
                                        vehicle.is_visible_for_booking
                                            ? 'Published'
                                            : 'Hidden',
                                    )
                                }}
                            </td>
                            <td>
                                {{
                                    t(
                                        vehicle.algorithm === 'legacy'
                                            ? 'Legacy calculation'
                                            : 'Calculator rules',
                                    )
                                }}
                            </td>
                            <td>
                                <div class="flex min-w-80 items-center gap-2">
                                    <AdminSelect
                                        v-model="rowTargets[vehicle.id]"
                                        :options="[
                                            {
                                                value: null,
                                                label: t('Select a preset'),
                                            },
                                            ...presets
                                                .filter(
                                                    (p) =>
                                                        !p.vehicle_type ||
                                                        p.vehicle_type ===
                                                            vehicle.type,
                                                )
                                                .map((p) => ({
                                                    value: p.id,
                                                    label: p.name,
                                                })),
                                        ]"
                                        :aria-label="`${vehicle.name} ${t('Price preset')}`"
                                    /><Button
                                        size="sm"
                                        variant="outline"
                                        :disabled="
                                            busy || !rowTargets[vehicle.id]
                                        "
                                        @click="
                                            assign(
                                                [vehicle],
                                                rowTargets[vehicle.id],
                                            )
                                        "
                                        >{{ t('Apply') }}</Button
                                    >
                                </div>
                                <small>{{
                                    vehicle.preset_name ??
                                    t('No preset assigned')
                                }}</small>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>

        <details
            class="pricing-panel"
            data-panel="sheet"
            :style="panelStyle('sheet')"
        >
            <summary>
                {{ t('Fleet price sheet') }}
                <PanelMoveButtons
                    :can-up="canMovePanel('sheet', -1)"
                    :can-down="canMovePanel('sheet', 1)"
                    @up="movePanel('sheet', -1)"
                    @down="movePanel('sheet', 1)"
                />
            </summary>
            <p class="my-3 text-sm text-muted-foreground">
                {{
                    t(
                        'Package totals from the real fleet. Hover a price for its daily rate. Inactive or missing prices are shown as a dash.',
                    )
                }}
            </p>
            <div class="pricing-scroll">
                <table
                    class="preset-price-table fleet-package-price-table"
                    @pointerleave="hovered = null"
                >
                    <colgroup>
                        <col class="preset-index-column" />
                        <col class="preset-model-column" />
                        <col
                            v-for="column in 15"
                            :key="column"
                            class="preset-price-column"
                        />
                    </colgroup>
                    <thead>
                        <tr>
                            <th rowspan="2">№</th>
                            <th rowspan="2">{{ t('Bike model') }}</th>
                            <th
                                v-for="s in pricingSeasons"
                                :key="s"
                                colspan="5"
                                :class="`season-${s} season-start season-end`"
                            >
                                {{ t(pricingSeasonLabels[s]) }}
                            </th>
                        </tr>
                        <tr>
                            <template v-for="s in pricingSeasons" :key="s"
                                ><th
                                    v-for="(tier, tierIndex) in pricingTiers"
                                    :key="tier"
                                    :class="[
                                        `season-${s}`,
                                        seasonEdge(tierIndex),
                                    ]"
                                >
                                    {{ t(pricingTierLabels[tier]) }}
                                </th></template
                            >
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(vehicle, index) in filteredFleet"
                            :key="vehicle.id"
                            :class="{
                                'price-hover-row': priceRowHover(
                                    'fleet',
                                    String(vehicle.id),
                                ),
                            }"
                        >
                            <td>{{ index + 1 }}</td>
                            <th>
                                {{ vehicle.name
                                }}<small
                                    >{{ vehicle.external_code }} ·
                                    {{
                                        vehicle.preset_name ??
                                        t('No preset assigned')
                                    }}</small
                                >
                            </th>
                            <template v-for="s in pricingSeasons" :key="s"
                                ><td
                                    v-for="(tier, i) in pricingTiers"
                                    :key="tier"
                                    :class="[
                                        `season-${s}`,
                                        seasonEdge(i),
                                        priceCellHover(
                                            'fleet',
                                            String(vehicle.id),
                                            `${s}:${tier}`,
                                        ),
                                    ]"
                                    @pointerover="
                                        hovered = {
                                            table: 'fleet',
                                            row: String(vehicle.id),
                                            column: `${s}:${tier}`,
                                        }
                                    "
                                    :title="`${format(vehicle.prices[s][tier].package_total == null ? null : Math.round(vehicle.prices[s][tier].package_total! / [1, 7, 14, 21, 30][i]))} THB/${t('day')}`"
                                >
                                    {{
                                        vehicle.prices[s][tier].is_active
                                            ? format(
                                                  vehicle.prices[s][tier]
                                                      .package_total,
                                              )
                                            : '—'
                                    }}
                                </td></template
                            >
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
        <Dialog v-model:open="confirmOpen"
            ><DialogContent
                class="duration-[350ms] ease-out motion-reduce:animate-none"
                ><DialogHeader
                    ><DialogTitle>{{
                        t('Confirm pricing changes')
                    }}</DialogTitle
                    ><DialogDescription>{{
                        confirmation
                    }}</DialogDescription></DialogHeader
                >
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Existing bookings are not recalculated. Future quotes use the saved calculation rules.',
                        )
                    }}
                </p>
                <DialogFooter
                    ><Button variant="outline" @click="confirmOpen = false">{{
                        t('Cancel')
                    }}</Button
                    ><Button :disabled="busy" @click="confirm">{{
                        t('Confirm')
                    }}</Button></DialogFooter
                ></DialogContent
            ></Dialog
        >
    </div>
</template>

<style scoped>
.prices-panel > summary {
    position: relative;
    padding-right: 52px;
}
.fullscreen-toggle {
    position: absolute;
    top: 50%;
    right: 0;
    display: grid;
    width: 44px;
    height: 44px;
    place-items: center;
    transform: translateY(-50%);
    border: 1px solid var(--border);
    border-radius: 6px;
    background: var(--card);
}
.fullscreen-toggle:hover {
    background: var(--muted);
}
.prices-fullscreen-dialog {
    position: fixed;
    inset: 0;
    width: calc(100vw - 24px);
    max-width: none;
    height: calc(100dvh - 24px);
    max-height: none;
    margin: auto;
    padding: 16px;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--background);
    color: var(--foreground);
    overflow: auto;
    opacity: 0;
    transition:
        opacity 350ms ease,
        display 350ms allow-discrete,
        overlay 350ms allow-discrete;
}
.prices-fullscreen-dialog[open] {
    opacity: 1;
}
.prices-fullscreen-dialog::backdrop {
    background: #0009;
}
@starting-style {
    .prices-fullscreen-dialog[open] {
        opacity: 0;
    }
}
.prices-fullscreen-dialog .pricing-scroll {
    max-height: calc(100dvh - 230px);
}
.preset-price-table :deep(.price-input) {
    position: relative;
    width: 100%;
    min-width: 0;
    height: 28px;
    padding: 0 3px;
    border-radius: 4px;
    font-size: 12px;
    line-height: 28px;
    text-align: center;
    font-variant-numeric: tabular-nums;
    box-shadow: none;
    appearance: textfield;
}
.preset-price-table :deep(.price-input:focus) {
    z-index: 6;
    width: max(100%, 11ch);
    background: var(--card);
}
.preset-price-table :deep(.price-input::-webkit-outer-spin-button),
.preset-price-table :deep(.price-input::-webkit-inner-spin-button) {
    appearance: none;
    margin: 0;
}
.preset-price-table td:has(.price-input) {
    padding: 4px 2px;
}
@media (prefers-reduced-motion: reduce) {
    .prices-fullscreen-dialog {
        transition: none;
    }
}

.pricing-panel {
    min-width: 0;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card);
    padding: 16px;
}
.pricing-panel > summary {
    cursor: pointer;
    font-size: 16px;
    font-weight: 650;
    padding: 4px;
}
.pricing-scroll {
    max-width: 100%;
    max-height: 580px;
    overflow: auto;
    background: var(--price-table-background, transparent);
    color: var(--price-table-text, inherit);
    border: 1px solid var(--price-table-lines, var(--border));
    border-radius: 6px;
}
.pricing-scroll table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    white-space: nowrap;
    font-size: 13px;
}
.pricing-scroll td,
.pricing-scroll th {
    padding: 9px;
    border-right: 1px solid var(--price-table-lines, var(--border));
    border-bottom: 1px solid var(--price-table-lines, var(--border));
    text-align: center;
    font-variant-numeric: tabular-nums;
}
.pricing-scroll thead {
    position: sticky;
    top: 0;
    z-index: 5;
    background: var(--price-table-background, var(--card));
}
.preset-price-table {
    --preset-model-width: 168px;
    --preset-price-width: 50px;
    min-width: 1140px;
    table-layout: fixed;
}
.preset-price-table.preset-prices-editing {
    --preset-model-width: 148px;
    --preset-price-width: 64px;
    min-width: 1330px;
}
.fleet-package-price-table {
    min-width: 950px;
}
.preset-index-column {
    width: 32px;
}
.preset-model-column {
    width: var(--preset-model-width);
}
.preset-price-column {
    width: var(--preset-price-width);
}
.preset-actions-column {
    width: 190px;
}
.preset-price-table td,
.preset-price-table th {
    padding: 7px 4px;
    font-size: 12px;
}
.preset-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
}
.preset-actions :deep(button) {
    height: 32px;
    padding-inline: 6px;
    font-size: 12px;
}
.preset-actions :deep(button:nth-child(-n + 2)) {
    width: 24px;
    padding-inline: 0;
}
.preset-price-table thead tr:first-child th:nth-child(2),
.preset-price-table tbody th {
    text-align: left;
    position: sticky;
    left: 32px;
    z-index: 3;
    background: var(--price-table-background, var(--card));
    white-space: normal;
    overflow-wrap: anywhere;
}
.preset-price-table tbody td:first-child,
.preset-price-table thead tr:first-child th:first-child {
    position: sticky;
    left: 0;
    z-index: 4;
    width: 32px;
    background: var(--price-table-background, var(--card));
}
@media (max-width: 639px) {
    .preset-price-table thead tr:first-child th:nth-child(2),
    .preset-price-table tbody th,
    .preset-price-table tbody td:first-child,
    .preset-price-table thead tr:first-child th:first-child {
        position: static;
    }
}
.pricing-scroll tbody th {
    background: var(--price-table-background, var(--card));
    text-align: left;
}
.pricing-scroll small {
    display: block;
    font-weight: 400;
    font-size: 11px;
    color: var(--price-table-muted, var(--muted-foreground));
    margin-top: 4px;
}
.season-high {
    background: color-mix(
        in srgb,
        var(--price-season-high, #c44b53) var(--price-season-strength, 30%),
        var(--price-table-background, var(--card))
    );
}
.season-middle {
    background: color-mix(
        in srgb,
        var(--price-season-middle, #c29e41) var(--price-season-strength, 30%),
        var(--price-table-background, var(--card))
    );
}
.season-low {
    background: color-mix(
        in srgb,
        var(--price-season-low, #4ea063) var(--price-season-strength, 30%),
        var(--price-table-background, var(--card))
    );
}
/* Hard separators between the season blocks. */
.pricing-scroll .season-start {
    border-left: var(--price-divider-width, 3px) solid
        var(--price-table-divider, var(--foreground));
}
.pricing-scroll .season-end {
    border-right: var(--price-divider-width, 3px) solid
        var(--price-table-divider, var(--foreground));
}
.pricing-scroll .season-end + .season-start {
    border-left-width: 0;
}
.pricing-scroll tr.season-first-row > * {
    border-top: var(--price-divider-width, 3px) solid
        var(--price-table-divider, var(--foreground));
}
.beside-fullscreen {
    margin-right: 52px;
}
.table-colors-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    align-items: end;
    gap: 14px 18px;
    margin-top: 14px;
}
.table-colors-grid label {
    display: grid;
    gap: 6px;
    font-size: 13px;
}
.table-colors-grid label span {
    display: flex;
    justify-content: space-between;
    color: var(--muted-foreground);
}
.table-colors-grid input[type='range'] {
    width: 100%;
    accent-color: var(--price-highlight);
}
.table-colors-grid input[type='color'] {
    width: 56px;
    height: 32px;
    padding: 0;
    border: 1px solid var(--border);
    border-radius: 6px;
    background: transparent;
    cursor: pointer;
}
.daily-price-table {
    min-width: 2120px;
}
.daily-price-table th:first-child {
    position: sticky;
    left: 0;
    z-index: 3;
    min-width: 155px;
}
.daily-price-table .average-row {
    font-size: 11px;
    color: var(--price-table-muted, var(--muted-foreground));
}
.milestone {
    font-weight: 700;
    box-shadow: inset 1px 0 var(--muted-foreground);
}
.selected-price-row {
    outline: 2px solid #c29e41;
    outline-offset: -2px;
}
/* A tint laid over the cell keeps working on any season colour and in both themes. */
.pricing-scroll tbody tr.price-hover-row > * {
    box-shadow:
        inset 0 1px 0 var(--price-highlight),
        inset 0 -1px 0 var(--price-highlight),
        inset 0 0 0 999px
            color-mix(
                in srgb,
                var(--price-highlight) var(--price-row-strength),
                transparent
            );
}
.pricing-scroll .price-hover-column {
    box-shadow:
        inset 1px 0 0 var(--price-highlight),
        inset -1px 0 0 var(--price-highlight),
        inset 0 0 0 999px
            color-mix(
                in srgb,
                var(--price-highlight) var(--price-column-strength),
                transparent
            );
}
.pricing-scroll tbody tr.price-hover-row > .price-hover,
.pricing-scroll .price-hover {
    outline: 2px solid var(--price-highlight);
    outline-offset: -2px;
    box-shadow: inset 0 0 0 999px
        color-mix(
            in srgb,
            var(--price-highlight) var(--price-cell-strength),
            transparent
        );
}
.pricing-link {
    display: inline-flex;
    align-items: center;
    border: 1px solid var(--border);
    border-radius: 6px;
    padding: 8px 12px;
    font-size: 14px;
    font-weight: 500;
}
.pricing-workbench :deep(button),
.pricing-workbench :deep(input),
.pricing-workbench td,
.pricing-link {
    transition:
        background-color 350ms ease,
        border-color 350ms ease,
        color 350ms ease,
        box-shadow 350ms ease,
        filter 350ms ease;
}
.fleet-assignment-table {
    min-width: 1200px;
}
@supports (interpolate-size: allow-keywords) {
    .pricing-panel {
        interpolate-size: allow-keywords;
    }
    .pricing-panel::details-content {
        block-size: 0;
        opacity: 0;
        overflow: clip;
        transition:
            block-size 350ms ease,
            opacity 350ms ease,
            content-visibility 350ms allow-discrete;
    }
    .pricing-panel[open]::details-content {
        block-size: auto;
        opacity: 1;
        overflow: visible;
    }
}
@media (prefers-reduced-motion: reduce) {
    .pricing-panel::details-content {
        transition: none;
    }
    .pricing-workbench :deep(*),
    .pricing-workbench td,
    .pricing-link {
        transition: none !important;
        animation: none !important;
    }
}
</style>
