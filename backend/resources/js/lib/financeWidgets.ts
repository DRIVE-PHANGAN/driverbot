// Shapes and small helpers shared by the finance overview widgets.
import type { FinanceLocale } from '@/lib/finance';

export type FinanceTotals = {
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

export type FinanceMonth = {
    month: number;
    revenue: number;
    season: string | null;
};

export type FinancePeriod = { from: string; to: string; days: number };

/** Month name in the admin language: "янв", "Jan" or "январь". */
export function financeMonthName(
    month: number,
    locale: FinanceLocale,
    style: 'short' | 'long' = 'short',
): string {
    return new Intl.DateTimeFormat(locale === 'ru' ? 'ru-RU' : 'en-US', {
        month: style,
        timeZone: 'UTC',
    })
        .format(new Date(Date.UTC(2026, month - 1, 1)))
        .replace('.', '');
}

/** Short axis label: 120k / 120 тыс. */
export function financeCompact(value: number, locale: FinanceLocale): string {
    return new Intl.NumberFormat(locale === 'ru' ? 'ru-RU' : 'en-US', {
        notation: 'compact',
        maximumFractionDigits: 1,
    }).format(value);
}

/**
 * The month the period ends in, when it belongs to the shown year; otherwise December.
 * Widgets compare this month with the one before it.
 */
export function financeLatestMonth(
    period: FinancePeriod,
    year: number,
): number {
    const [toYear, toMonth] = period.to.split('-').map(Number);

    if (toYear === year) {
        return toMonth;
    }

    return toYear > year ? 12 : 1;
}

/** Change in percent, or null when there is nothing to compare with. */
export function financeChange(
    current: number,
    previous: number,
): number | null {
    if (previous <= 0) {
        return null;
    }

    return ((current - previous) / previous) * 100;
}
