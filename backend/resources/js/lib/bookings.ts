import type { BookingSource, BookingStatus } from '@/types';
import { getActiveLocale } from '@/composables/useLocale';

export const bookingStatusLabels: Record<BookingStatus, string> = {
    process: 'Draft',
    pending: 'Pending',
    approved: 'Approved',
    active: 'Active rental',
    completed: 'Completed',
    cancelled: 'Cancelled',
    cancelled_by_client: 'Client cancelled',
    cancelled_unavailable: 'Unavailable on requested dates',
    expired: 'Expired',
    no_show: 'No-show',
};

export const bookingStatusClasses: Record<BookingStatus, string> = {
    process:
        'border-zinc-200 bg-zinc-50 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300',
    pending:
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200',
    approved:
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    active: 'border-cyan-200 bg-cyan-50 text-cyan-800 dark:border-cyan-900 dark:bg-cyan-950 dark:text-cyan-200',
    completed:
        'border-zinc-200 bg-zinc-100 text-zinc-700 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300',
    cancelled:
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-200',
    cancelled_unavailable:
        'border-orange-400 bg-orange-50 text-orange-900 dark:bg-orange-950 dark:text-orange-200',
    cancelled_by_client:
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-200',
    expired:
        'border-zinc-200 bg-zinc-50 text-zinc-500 dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400',
    no_show:
        'border-red-300 bg-red-100 text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
};

export const bookingSourceLabels: Record<BookingSource, string> = {
    telegram: 'Telegram bot',
    admin_phone: 'Phone',
    admin_whatsapp: 'WhatsApp',
    admin_instagram: 'Instagram',
    admin_manual: 'Manual',
    website: 'Website',
};

export function formatMoney(value: number | string, currency = 'THB'): string {
    return new Intl.NumberFormat(
        getActiveLocale() === 'ru' ? 'ru-RU' : 'en-US',
        {
            style: 'currency',
            currency,
            maximumFractionDigits: 0,
        },
    ).format(Number(value));
}

export function formatDate(value: string): string {
    return new Intl.DateTimeFormat(
        getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
        {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            timeZone: 'UTC',
        },
    ).format(new Date(`${value}T00:00:00Z`));
}

export function formatDateTime(
    value: string | null,
    timeZone = 'Asia/Bangkok',
    showRecordedSeconds = false,
): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    return new Intl.DateTimeFormat(
        getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
        {
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second:
                showRecordedSeconds && date.getUTCSeconds() !== 0
                    ? '2-digit'
                    : undefined,
            timeZone,
        },
    ).format(date);
}

export function shortBookingId(value: string): string {
    return value.replaceAll('-', '').slice(-12).toUpperCase();
}

/** Whole days from `today` to `date` (both Y-m-d); negative for past days. */
export function daysFromToday(date: string, today: string): number {
    const from = Date.parse(`${today}T00:00:00Z`);
    const to = Date.parse(`${date}T00:00:00Z`);

    return Math.round((to - from) / 86_400_000);
}

/** Weekday and date, e.g. "Mon, 28 Dec". */
export function formatWeekdayDate(value: string): string {
    return new Intl.DateTimeFormat(
        getActiveLocale() === 'ru' ? 'ru-RU' : 'en-GB',
        { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' },
    ).format(new Date(`${value}T00:00:00Z`));
}

/**
 * English key for a day relative to today ("Today", "Tomorrow", "Yesterday"), or null for other days.
 * Translate the result with t().
 */
export function relativeDayKey(date: string, today: string): string | null {
    const days = daysFromToday(date, today);

    return days === 0
        ? 'Today'
        : days === 1
          ? 'Tomorrow'
          : days === -1
            ? 'Yesterday'
            : null;
}
