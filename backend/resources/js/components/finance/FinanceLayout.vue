<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import ColorSchemeManager from '@/components/ColorSchemeManager.vue';
import { useLocale } from '@/composables/useLocale';
import {
    readDisplayPreference,
    saveDisplayPreference,
} from '@/lib/displayPreferences';

defineProps<{ title: string }>();

const { t } = useLocale();
const page = usePage();

// Every finance screen is a tab of the same private area.
const tabs = [
    { href: '/finance', label: 'Overview', match: /^\/finance(?:\?|$)/ },
    { href: '/finance/year', label: 'Year sheet', match: /^\/finance\/year/ },
    {
        href: '/finance/settings',
        label: 'Settings',
        match: /^\/finance\/settings/,
    },
] as const;
const currentUrl = computed(() => page.url);

// ---- Colours: a personal display preference saved in the administrator's account.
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
    <div ref="root" class="finance-page" :style="paletteStyle">
        <header class="fin-header">
            <div>
                <p class="fin-eyebrow">{{ t('Private owner area') }}</p>
                <h1>{{ title }}</h1>
            </div>
            <slot name="actions" />
        </header>

        <nav class="fin-tabs" :aria-label="t('Finance')" data-finance-tabs>
            <Link
                v-for="tab in tabs"
                :key="tab.href"
                :href="tab.href"
                :aria-current="tab.match.test(currentUrl) ? 'page' : undefined"
                preserve-scroll
            >
                {{ t(tab.label) }}
            </Link>
        </nav>

        <slot />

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

/* Building blocks shared by every finance tab. */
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
.finance-page .fin-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 14px;
}
.finance-page .fin-header h1 {
    font-size: 24px;
    font-weight: 700;
}
.finance-page .fin-eyebrow {
    color: var(--fin-muted);
    font-size: 12px;
    letter-spacing: 0.06em;
    text-transform: uppercase;
}
.finance-page .fin-tabs {
    display: flex;
    gap: 6px;
    overflow-x: auto;
    border-bottom: 1px solid var(--fin-line);
    padding-bottom: 8px;
}
.finance-page .fin-tabs a {
    flex: none;
    border: 1px solid transparent;
    border-radius: 999px;
    padding: 6px 14px;
    color: var(--fin-muted);
    font-size: 14px;
    font-weight: 600;
}
.finance-page .fin-tabs a:hover {
    color: var(--fin-text);
}
.finance-page .fin-tabs a[aria-current='page'] {
    border-color: var(--fin-line);
    background: var(--fin-card);
    color: var(--fin-text);
}
.finance-page .fin-filters {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 8px;
}
.finance-page .fin-filters label {
    display: grid;
    gap: 4px;
    color: var(--fin-muted);
    font-size: 12px;
}
.finance-page .fin-button {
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
.finance-page .fin-button:hover:not(:disabled) {
    border-color: var(--fin-accent);
}
.finance-page .fin-button:disabled {
    opacity: 0.6;
}
.finance-page .fin-button svg {
    width: 15px;
    height: 15px;
}
.finance-page .fin-card {
    min-width: 0;
    border: 1px solid var(--fin-line);
    border-radius: 14px;
    background: var(--fin-card);
    padding: 16px;
}
.finance-page .fin-card h2 {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    font-size: 15px;
    font-weight: 700;
}
.finance-page .fin-card h2 small {
    color: var(--fin-muted);
    font-size: 12px;
    font-weight: 400;
}
.finance-page .fin-note {
    margin-top: 10px;
    color: var(--fin-muted);
    font-size: 12px;
}
.finance-page .fin-schemes {
    --scheme-line: var(--fin-line);
    --scheme-muted: var(--fin-muted);
    --scheme-field: var(--fin-card);
}
.finance-page .fin-palette > summary {
    cursor: pointer;
    font-size: 14px;
    font-weight: 700;
}
.finance-page .fin-palette-grid {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 14px 18px;
    margin-top: 12px;
}
.finance-page .fin-palette-grid label {
    display: grid;
    gap: 6px;
    color: var(--fin-muted);
    font-size: 12px;
}
.finance-page .fin-palette-grid input {
    width: 56px;
    height: 32px;
    border: 1px solid var(--fin-line);
    border-radius: 6px;
    background: transparent;
    padding: 0;
    cursor: pointer;
}
.finance-page .fin-bar {
    display: block;
    height: 9px;
    overflow: hidden;
    border-radius: 999px;
    background: var(--fin-line);
}
.finance-page .fin-bar i {
    display: block;
    height: 100%;
    border-radius: 999px;
}
.finance-page .fin-income {
    color: var(--fin-income);
}
.finance-page .fin-expense {
    color: var(--fin-expense);
}
.finance-page .fin-bg-income {
    background: var(--fin-income);
}
.finance-page .fin-bg-accent {
    background: var(--fin-accent);
}
.finance-page .fin-bg-warm {
    background: var(--fin-warm);
}
.finance-page [data-season='high'] {
    background: var(--fin-accent);
}
.finance-page [data-season='middle'] {
    background: var(--fin-warm);
}
.finance-page [data-season='low'] {
    background: var(--fin-income);
}
.finance-page [data-season='none'] {
    background: var(--fin-muted);
}
.finance-page .fin-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    margin-top: 10px;
    color: var(--fin-muted);
    font-size: 12px;
}
.finance-page .fin-legend span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.finance-page .fin-legend i {
    width: 10px;
    height: 10px;
    border-radius: 3px;
}
.finance-page .fin-form {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
}
.finance-page .fin-form label {
    display: grid;
    gap: 4px;
    color: var(--fin-muted);
    font-size: 12px;
}
.finance-page .fin-grow {
    min-width: 200px;
    flex: 1;
}
.finance-page .fin-form input {
    height: 36px;
    border: 1px solid var(--fin-line);
    border-radius: 8px;
    background: var(--fin-card);
    padding: 0 10px;
    color: var(--fin-text);
    font-size: 14px;
}
.finance-page .fin-form input:focus {
    border-color: var(--fin-accent);
    outline: none;
}
.finance-page .fin-error {
    color: var(--fin-expense);
    font-size: 13px;
}
@media (max-width: 767px) {
    .finance-page {
        padding: 12px;
    }
}
</style>
