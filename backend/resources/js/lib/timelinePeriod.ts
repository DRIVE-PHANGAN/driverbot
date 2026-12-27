export const timelineQuickRangeDays = [30, 45, 60, 90, 180] as const;

// Quick ranges open one week before today, so the latest pickups stay in view.
export const timelineDaysBeforeToday = 7;

// 30 and 60 days show whole calendar months from the 1st: the current month,
// or the current and the next one. The period arrows then move by months.
const timelineMonthRanges: Partial<Record<number, number>> = { 30: 1, 60: 2 };

export type TimelineQuickRangeDays = (typeof timelineQuickRangeDays)[number];

export type TimelinePeriodDirection = -1 | 1;

export function timelineRangeFromToday(
    today: string,
    days: TimelineQuickRangeDays,
): { startsOn: string; endsOn: string } | null {
    const start = parseIsoDate(today);

    if (!start) {
        return null;
    }

    const months = timelineMonthRanges[days];

    if (months !== undefined) {
        const first = new Date(
            Date.UTC(start.getUTCFullYear(), start.getUTCMonth(), 1),
        );

        return {
            startsOn: toIsoDate(first),
            endsOn: toIsoDate(
                new Date(
                    Date.UTC(
                        first.getUTCFullYear(),
                        first.getUTCMonth() + months,
                        0,
                    ),
                ),
            ),
        };
    }

    start.setUTCDate(start.getUTCDate() - timelineDaysBeforeToday);
    const end = new Date(start);
    end.setUTCDate(end.getUTCDate() + days - 1);

    return {
        startsOn: toIsoDate(start),
        endsOn: toIsoDate(end),
    };
}

export function shiftTimelineRange(
    startsOn: string,
    endsOn: string,
    direction: TimelinePeriodDirection,
): { startsOn: string; endsOn: string } | null {
    const start = parseIsoDate(startsOn);
    const end = parseIsoDate(endsOn);

    if (!start || !end || end < start) {
        return null;
    }

    const monthSpan = fullMonthSpan(start, end);

    if (monthSpan !== null) {
        const nextStart = new Date(
            Date.UTC(
                start.getUTCFullYear(),
                start.getUTCMonth() + monthSpan * direction,
                1,
            ),
        );

        return {
            startsOn: toIsoDate(nextStart),
            endsOn: toIsoDate(
                new Date(
                    Date.UTC(
                        nextStart.getUTCFullYear(),
                        nextStart.getUTCMonth() + monthSpan,
                        0,
                    ),
                ),
            ),
        };
    }

    const days = inclusiveDays(start, end);
    start.setUTCDate(start.getUTCDate() + days * direction);
    end.setUTCDate(end.getUTCDate() + days * direction);

    return {
        startsOn: toIsoDate(start),
        endsOn: toIsoDate(end),
    };
}

function parseIsoDate(value: string): Date | null {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return null;
    }

    const [year, month, day] = value.split('-').map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));

    return toIsoDate(date) === value ? date : null;
}

function toIsoDate(value: Date): string {
    return value.toISOString().slice(0, 10);
}

function inclusiveDays(start: Date, end: Date): number {
    return Math.floor((end.getTime() - start.getTime()) / 86_400_000) + 1;
}

function fullMonthSpan(start: Date, end: Date): number | null {
    const lastDay = new Date(
        Date.UTC(end.getUTCFullYear(), end.getUTCMonth() + 1, 0),
    );

    if (start.getUTCDate() !== 1 || end.getUTCDate() !== lastDay.getUTCDate()) {
        return null;
    }

    const months =
        (end.getUTCFullYear() - start.getUTCFullYear()) * 12 +
        end.getUTCMonth() -
        start.getUTCMonth() +
        1;

    return months > 0 ? months : null;
}
