import { usePage } from '@inertiajs/vue3';
import { adminRequest } from '@/lib/adminRequest';

/**
 * Personal display preferences (colours, colour schemes, section order).
 * They live in the administrator's account, so they follow the person to every device.
 * The browser store is only a fallback: for values saved before the account storage
 * existed, and for the moment between a change and the server confirming it.
 */
export type DisplayPreferenceKey =
    | 'pricing_table_colors'
    | 'pricing_table_color_schemes'
    | 'pricing_panel_order'
    | 'booking_panel_order'
    | 'finance_palette'
    | 'finance_palette_schemes';

const SAVE_DELAY_MS = 600;
const timers = new Map<DisplayPreferenceKey, number>();
// What this tab saved last, so a page revisit does not show the older value from the first load.
const saved = new Map<DisplayPreferenceKey, unknown>();

function fromBrowser(key: DisplayPreferenceKey): unknown {
    try {
        return JSON.parse(window.localStorage.getItem(key) ?? 'null');
    } catch {
        return null;
    }
}

export function readDisplayPreference(key: DisplayPreferenceKey): unknown {
    if (saved.has(key)) {
        return saved.get(key);
    }

    const account = (
        usePage().props.displayPreferences as
            Record<string, unknown> | undefined
    )?.[key];

    if (account !== undefined && account !== null) {
        return account;
    }

    const local = fromBrowser(key);

    // Move a value saved in this browser earlier into the account.
    if (local !== null && typeof local === 'object') {
        saveDisplayPreference(key, local);
    }

    return local;
}

export function saveDisplayPreference(
    key: DisplayPreferenceKey,
    value: unknown,
): void {
    const copy: unknown = JSON.parse(JSON.stringify(value));
    saved.set(key, copy);

    try {
        window.localStorage.setItem(key, JSON.stringify(copy));
    } catch {
        // Private mode: the account copy below is still written.
    }

    window.clearTimeout(timers.get(key));
    timers.set(
        key,
        window.setTimeout(() => {
            timers.delete(key);
            void adminRequest(`/display-preferences/${key}`, 'PUT', {
                value: saved.get(key),
            }).catch(() => {
                // Offline or signed out: the browser copy keeps the choice for this device.
            });
        }, SAVE_DELAY_MS),
    );
}
