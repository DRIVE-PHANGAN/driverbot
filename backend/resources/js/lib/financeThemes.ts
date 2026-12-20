/**
 * Built-in looks of the finance area. Each preset is a set of CSS variables
 * (see components/finance/financeThemes.css) applied through data-fin-theme,
 * so a later admin design section can list, copy and fine-tune them.
 *
 * Test stage: the choice is kept in this browser only.
 */
export const FINANCE_THEMES = [
    { key: 'classic', label: 'Default', swatch: '#d9580f' },
    {
        key: 'neon',
        label: 'Blue',
        swatch: 'linear-gradient(135deg, #3b5bff, #8b5cf6)',
    },
    {
        key: 'graphite',
        label: 'Black',
        swatch: 'linear-gradient(135deg, #0b0b0c, #f59e0b)',
    },
    {
        key: 'silver',
        label: 'Silver',
        swatch: 'linear-gradient(135deg, #e5e9f0, #5b8cff)',
    },
] as const;

export type FinanceThemeKey = (typeof FINANCE_THEMES)[number]['key'];

const STORAGE_KEY = 'finance_theme';

export function readFinanceTheme(): FinanceThemeKey {
    try {
        const saved = window.localStorage.getItem(STORAGE_KEY);
        const match = FINANCE_THEMES.find((theme) => theme.key === saved);

        return match ? match.key : 'classic';
    } catch {
        return 'classic';
    }
}

export function saveFinanceTheme(key: FinanceThemeKey): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, key);
    } catch {
        // Private mode: the choice lasts until the page is reloaded.
    }
}
