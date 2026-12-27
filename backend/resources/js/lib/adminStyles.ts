// Admin panel design styles. "classic" is the original look and follows the
// Light / Dark / System choice; the other styles are dark designs, so they
// always switch the panel to dark mode while selected.

export const ADMIN_STYLES = [
    'classic',
    'midnight',
    'silver',
    'obsidian',
    // The looks of the finance page (financeThemes.css), across the panel.
    'fin-neon',
    'fin-graphite',
    'fin-silver',
] as const;

export type AdminStyle = (typeof ADMIN_STYLES)[number];

const STORAGE_KEY = 'admin_style';
const COOKIE_KEY = 'admin_style';

export function isAdminStyle(value: unknown): value is AdminStyle {
    return (
        typeof value === 'string' &&
        (ADMIN_STYLES as readonly string[]).includes(value)
    );
}

export function isDarkOnlyStyle(style: AdminStyle): boolean {
    return style !== 'classic';
}

export function readAdminStyle(): AdminStyle {
    if (typeof window === 'undefined') {
        return 'classic';
    }

    const fromDocument = document.documentElement.dataset.adminStyle;
    const stored = localStorage.getItem(STORAGE_KEY);

    if (isAdminStyle(stored)) {
        return stored;
    }

    return isAdminStyle(fromDocument) ? fromDocument : 'classic';
}

export function storeAdminStyle(style: AdminStyle): void {
    if (typeof window === 'undefined') {
        return;
    }

    localStorage.setItem(STORAGE_KEY, style);
    document.cookie = `${COOKIE_KEY}=${style};path=/;max-age=${365 * 24 * 60 * 60};SameSite=Lax`;
}

export function applyAdminStyle(style: AdminStyle): void {
    if (typeof document === 'undefined') {
        return;
    }

    if (style === 'classic') {
        delete document.documentElement.dataset.adminStyle;
    } else {
        document.documentElement.dataset.adminStyle = style;
    }
}
