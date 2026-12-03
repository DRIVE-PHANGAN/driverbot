export type PublicDayAvailability = {
    date: string;
    state: 'free' | 'partial' | 'busy';
    can_start: boolean;
    can_end: boolean | null;
};

// The public website always quotes noon in Bangkok. Never infer an available
// whole period from a legacy inclusive busy-date list or a partial-day marker.
export function publicDayAvailability(
    payload: unknown,
    selectedStart: string | null,
): Map<string, PublicDayAvailability> {
    if (!payload || typeof payload !== 'object') {
        throw new Error('Missing calendar interval response');
    }

    const data = payload as Record<string, unknown>;

    if (
        data.interval_semantics !== 'half_open' ||
        data.pickup_time !== '12:00' ||
        data.return_time !== '12:00' ||
        data.selected_starts_on !== selectedStart ||
        !Array.isArray(data.day_availability) ||
        data.day_availability.length > 366
    ) {
        throw new Error('Unexpected calendar interval response');
    }

    const rows = new Map<string, PublicDayAvailability>();

    for (const value of data.day_availability) {
        if (!value || typeof value !== 'object') {
            throw new Error('Invalid calendar day');
        }

        const row = value as PublicDayAvailability;

        if (
            !/^\d{4}-\d{2}-\d{2}$/.test(row.date) ||
            !['free', 'partial', 'busy'].includes(row.state) ||
            typeof row.can_start !== 'boolean' ||
            (typeof row.can_end !== 'boolean' && row.can_end !== null) ||
            rows.has(row.date)
        ) {
            throw new Error('Invalid calendar day capability');
        }

        const parsed = new Date(row.date + 'T00:00:00Z');

        if (
            !Number.isFinite(parsed.getTime()) ||
            parsed.toISOString().slice(0, 10) !== row.date
        ) {
            throw new Error('Invalid calendar date');
        }

        rows.set(row.date, row);
    }

    return rows;
}
export function dayUnavailable(
    row: PublicDayAvailability | undefined,
    pickingEnd: boolean,
): boolean {
    return !row || (pickingEnd ? row.can_end !== true : !row.can_start);
}
