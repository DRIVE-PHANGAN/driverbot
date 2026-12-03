import type { TimelineOccupancy, TimelineOccupancyStatus } from '@/types';

export const timelineStatusLabels: Record<TimelineOccupancyStatus, string> = {
    pending: 'Pending',
    approved: 'Approved',
    active: 'Active rental',
    completed: 'Completed history',
    maintenance: 'Maintenance',
};

export const timelineStatusClasses: Record<TimelineOccupancyStatus, string> = {
    pending:
        'border-amber-400 bg-amber-100 text-amber-950 hover:bg-amber-200 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100',
    approved:
        'border-emerald-400 bg-emerald-100 text-emerald-950 hover:bg-emerald-200 dark:border-emerald-700 dark:bg-emerald-950 dark:text-emerald-100',
    active: 'border-blue-700 bg-blue-600 text-white shadow-sm hover:bg-blue-700 dark:border-blue-400 dark:bg-blue-700 dark:text-white dark:hover:bg-blue-600',
    completed:
        'border-dashed border-slate-400 bg-slate-100 text-slate-800 hover:bg-slate-200 dark:border-slate-500 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700',
    maintenance:
        'border-rose-400 bg-rose-100 text-rose-950 dark:border-rose-700 dark:bg-rose-950 dark:text-rose-100',
};

export function isTimelineColor(value: string): boolean {
    return value.length === 7 && /^#[0-9a-f]{6}$/i.test(value);
}

export function timelineColorStyle(color?: string) {
    if (!color || !isTimelineColor(color)) {
        return undefined;
    }

    const linear = [1, 3, 5].map((offset) => {
        const value =
            Number.parseInt(color.slice(offset, offset + 2), 16) / 255;

        return value <= 0.04045
            ? value / 12.92
            : ((value + 0.055) / 1.055) ** 2.4;
    });
    const [red, green, blue] = linear;
    const luminance = red * 0.2126 + green * 0.7152 + blue * 0.0722;
    const blackContrast = (luminance + 0.05) / 0.05;
    const whiteContrast = 1.05 / (luminance + 0.05);
    const foreground = blackContrast >= whiteContrast ? '#000000' : '#FFFFFF';

    return {
        backgroundColor: color,
        color: foreground,
        borderColor: foreground,
    };
}

type Translate = (message: string) => string;

export function timelineHasHistoryAt(
    entries: readonly Pick<
        TimelineOccupancy,
        'status' | 'start_index' | 'span_days'
    >[],
    index: number,
): boolean {
    return entries.some(
        (entry) =>
            entry.status === 'completed' &&
            index >= entry.start_index &&
            index < entry.start_index + entry.span_days,
    );
}

export function timelineEntryLabel(
    entry: Pick<TimelineOccupancy, 'status' | 'label'>,
    t: Translate,
): string {
    return entry.status === 'completed'
        ? `${t('Completed')} · ${entry.label}`
        : entry.label;
}

export function timelineEntryTitle(
    entry: TimelineOccupancy,
    t: Translate,
    formatRange: (start: string, end: string) => string,
    formatDateTime: (date: string) => string,
): string {
    const parts = [
        entry.label,
        t(timelineStatusLabels[entry.status]),
        formatRange(entry.starts_on, entry.ends_on),
    ];

    if (entry.status === 'completed') {
        parts.push(t('History only. New rentals can use free dates.'));

        if (entry.completed_at) {
            parts.push(
                `${t('Completed at')}: ${formatDateTime(entry.completed_at)}`,
            );
        }

        if (!entry.ends_at) {
            parts.push(
                t(
                    'Exact rental times are incomplete. Booking dates are shown.',
                ),
            );
        } else if (!entry.return_time_recorded) {
            parts.push(t('Shown period is the planned rental.'));
        }

        if (entry.scheduled_starts_on && entry.scheduled_ends_on) {
            parts.push(
                `${t('Planned rental')}: ${formatRange(entry.scheduled_starts_on, entry.scheduled_ends_on)}`,
            );
        }
    }

    return parts.join(' · ');
}
