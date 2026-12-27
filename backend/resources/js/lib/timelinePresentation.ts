type NamedVehicle = { name: string };

export function timelineVehicleModel(name: string): string {
    const model = vehicleNameLines(name)
        .model.replace(
            /^(?:Honda|Yamaha|Kawasaki|Suzuki|Toyota|Nissan|Mazda|Mitsubishi|Ford|Hyundai|Kia|Isuzu|BYD|MG)\s+/i,
            '',
        )
        .replace(/(\D)\d+(?:\.\d+)?\s*cc\b.*$/i, '$1')
        .trim();

    // Keep model families together across engine sizes/years, while retaining
    // meaningful multi-word models (Super Cub, Grand Filano) and HR-V hyphens.
    return (
        model
            .split(/\s+(?:\d+(?:\.\d+)?(?:\s*cc)?\b|ABS\b|CBS\b)/i)[0]
            .trim() || model
    );
}

export function timelineVehicleModels(rows: readonly NamedVehicle[]): string[] {
    const models = new Map<string, string>();

    for (const row of rows) {
        const model = timelineVehicleModel(row.name);

        if (model) {
            models.set(
                model.toLocaleLowerCase(),
                models.get(model.toLocaleLowerCase()) ?? model,
            );
        }
    }

    return [...models.values()].sort((a, b) => a.localeCompare(b));
}

export function filterTimelineRows<T extends NamedVehicle>(
    rows: readonly T[],
    query: string,
    model: string,
): T[] {
    const terms = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    const selectedModel = model.toLocaleLowerCase();

    return rows.filter(
        (row) =>
            terms.every((term) =>
                row.name.toLocaleLowerCase().includes(term),
            ) &&
            (!selectedModel ||
                timelineVehicleModel(row.name).toLocaleLowerCase() ===
                    selectedModel),
    );
}

export function timelineVisibleStats(
    rows: readonly {
        blocked_ranges: readonly unknown[];
        occupancies: readonly unknown[];
    }[],
): { vehicles: number; available: number; occupancies: number } {
    return {
        vehicles: rows.length,
        available: rows.filter((row) => row.blocked_ranges.length === 0).length,
        occupancies: rows.reduce(
            (sum, row) => sum + row.blocked_ranges.length,
            0,
        ),
    };
}

// Palette from the client's Timeline mockup. Identity must survive filtering.
const rowColors = [
    '#ee9878',
    '#f1ad80',
    '#f7c688',
    '#fff695',
    '#c5df9a',
    '#a8d49b',
    '#8bcb9c',
    '#87cec8',
    '#7ed1f8',
    '#85a9db',
    '#8796cc',
    '#8983c1',
    '#a188c1',
    '#b88fc1',
    '#ec9cc3',
    '#ed9a9d',
];
const paints: Record<string, string> = {
    red: '#ff3d4f',
    blue: '#4b9cff',
    black: '#050607',
    white: '#ffffff',
    green: '#82ef78',
    silver: '#d5dce4',
    orange: '#ffad54',
    beige: '#d8c2a5',
};

export function vehicleNameSegments(
    name: string,
): Array<{ text: string; ink: string | null }> {
    return name
        .split(/(\b(?:red|blue|black|white|green|silver|orange|beige)\b)/gi)
        .filter(Boolean)
        .map((text) => ({ text, ink: paints[text.toLowerCase()] ?? null }));
}

// Catalogue names put ABS in different places ("Filano 125cc, ABS, Blue, 2027"
// next to "PCX 160cc, Black, 2022"). Show it last so every row reads model,
// colour, year, then extras. Display only: the stored name is unchanged.
export function vehicleDisplayName(name: string): string {
    if (!/\bABS\b/i.test(name) || /,\s*ABS\s*$/i.test(name)) {
        return name;
    }

    const parts = name
        .replace(/\bABS\b/gi, '')
        .split(',')
        .map((part) => part.replace(/\s+/g, ' ').trim())
        .filter(Boolean);

    return parts.length > 0 ? [...parts, 'ABS'].join(', ') : name;
}

export function vehicleRowColor(id: number): string {
    return rowColors[Math.abs(Math.trunc(id) - 1) % rowColors.length];
}

export function vehicleNameParts(name: string): {
    before: string;
    color: string;
    after: string;
    ink: string | null;
} {
    const match = /\b(red|blue|black|white|green|silver|orange|beige)\b/i.exec(
        name,
    );

    if (!match) {
        return { before: name, color: '', after: '', ink: null };
    }

    return {
        before: name.slice(0, match.index),
        color: match[0],
        after: name.slice(match.index + match[0].length),
        ink: paints[match[0].toLowerCase()],
    };
}

export function vehicleNameLines(name: string): {
    model: string;
    details: string;
} {
    const comma = name.indexOf(',');
    const color = /\b(red|blue|black|white|green|silver|orange|beige)\b/i.exec(
        name,
    );
    // Prefer the explicit catalogue separator. With legacy names, split only
    // before a known paint word or a trailing year; never discard the suffix.
    const split =
        comma > 0
            ? comma
            : color && color.index > 0
              ? color.index
              : name.search(/\s+(?:19|20)\d{2}\b/);

    return split > 0
        ? {
              model: name.slice(0, split).trim(),
              details: name.slice(split + (comma === split ? 1 : 0)).trim(),
          }
        : { model: name, details: '' };
}

export function timelineMonthBands(
    dates: Array<{ date: string; month: string }>,
): Array<{ start: number; span: number; label: string; month: string }> {
    const bands: Array<{
        start: number;
        span: number;
        label: string;
        month: string;
    }> = [];
    dates.forEach((day, index) => {
        const month = day.date.slice(0, 7);
        const previous = bands.at(-1);

        // A band per week (Monday to Sunday), cut at month changes, so the
        // month name repeats over every week.
        const monday = new Date(`${day.date}T00:00:00Z`).getUTCDay() === 1;

        if (previous && previous.month === month && !monday) {
            previous.span += 1;
        } else {
            bands.push({ start: index, span: 1, label: day.month, month });
        }
    });

    return bands;
}

type OccupancyRange = {
    id: number | string;
    start_index: number;
    span_days: number;
    type?: string;
    status?: string;
    starts_on?: string;
    ends_on?: string;
    starts_at?: string | null;
    ends_at?: string | null;
    interval_precision?: string;
    continues_before?: boolean;
};

export type TimelineOccupancyPlacement = {
    lane: number;
    display_start_index: number;
    display_span_days: number;
};

const calendarDay = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Bangkok',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
});

function dayNumber(date?: string): number {
    return date && /^\d{4}-\d{2}-\d{2}$/.test(date)
        ? Date.parse(`${date}T00:00:00Z`) / 86_400_000
        : Number.NaN;
}

function exactBookingRange(item: OccupancyRange) {
    // Missing offsets must not acquire the browser's timezone. Legacy dates
    // and maintenance retain their conservative, whole-day placement.
    const timestamp = (value?: string | null) =>
        value && /(?:Z|[+-]\d{2}:\d{2})$/i.test(value)
            ? Date.parse(value)
            : Number.NaN;
    const start = timestamp(item.starts_at);
    const end = timestamp(item.ends_at);

    if (
        item.type !== 'booking' ||
        item.interval_precision !== 'exact' ||
        !Number.isFinite(start) ||
        !Number.isFinite(end) ||
        end <= start
    ) {
        return null;
    }

    const firstDay = dayNumber(calendarDay.format(start));
    // Physical intervals are [start, end): midnight belongs to the next day.
    const lastDay = dayNumber(calendarDay.format(end - 1));
    const declaredLastDay = dayNumber(item.ends_on);

    if (
        firstDay !== dayNumber(item.starts_on) ||
        !Number.isFinite(declaredLastDay) ||
        (lastDay !== declaredLastDay &&
            dayNumber(calendarDay.format(end)) !== declaredLastDay)
    ) {
        return null;
    }

    return { start, end, firstDay, lastDay };
}

export function occupancyLanes<T extends OccupancyRange>(
    items: T[],
    rangeStartsOn?: string,
): Array<T & TimelineOccupancyPlacement> {
    const entries = items
        .map((item) => {
            const exact = exactBookingRange(item);
            const rangeDay = rangeStartsOn
                ? dayNumber(rangeStartsOn)
                : !item.continues_before
                  ? dayNumber(item.starts_on) - item.start_index
                  : Number.NaN;
            const start =
                exact && Number.isFinite(rangeDay)
                    ? Math.max(item.start_index, exact.firstDay - rangeDay)
                    : item.start_index;
            const end =
                exact && Number.isFinite(rangeDay)
                    ? Math.min(
                          item.start_index + item.span_days,
                          exact.lastDay - rangeDay + 1,
                      )
                    : item.start_index + item.span_days;

            return { item, exact, start, end, lane: 0 };
        })
        // An exact midnight return before the viewport touches no visible day.
        .filter((entry) => entry.end > entry.start)
        .sort(
            (a, b) =>
                a.start - b.start ||
                (a.exact?.start ?? Number.NEGATIVE_INFINITY) -
                    (b.exact?.start ?? Number.NEGATIVE_INFINITY) ||
                (typeof a.item.id === 'number' && typeof b.item.id === 'number'
                    ? a.item.id - b.item.id
                    : String(a.item.id).localeCompare(String(b.item.id))),
        );
    const lanes: (typeof entries)[] = [];
    const handoff = (
        previous: (typeof entries)[number],
        next: (typeof entries)[number],
    ) => {
        // Only bookings that meet on one shared day: the return day of one
        // is the pickup day of the next.
        if (
            previous.end - 1 !== next.start ||
            (previous.item.type ?? 'booking') !== 'booking' ||
            (next.item.type ?? 'booking') !== 'booking'
        ) {
            return false;
        }

        // Finished rentals are history and block nothing, and unknown hours
        // prove no conflict: both split the shared day in halves.
        if (
            previous.item.status === 'completed' ||
            next.item.status === 'completed' ||
            previous.exact === null ||
            next.exact === null
        ) {
            return true;
        }

        // Exact hours that overlap are a real double booking: own lane.
        return previous.exact.end <= next.exact.start;
    };

    for (const entry of entries) {
        let lane = lanes.findIndex((items) => {
            const previous = items.at(-1)!;

            return previous.end <= entry.start || handoff(previous, entry);
        });

        if (lane < 0) {
            lane = lanes.length;
            lanes.push([]);
        }

        entry.lane = lane;
        lanes[lane].push(entry);
    }

    const placement = new Map<
        (typeof entries)[number],
        { start: number; end: number }
    >();

    for (const lane of lanes) {
        const sharedDays = new Map<number, typeof entries>();
        lane.forEach((entry, index) => {
            placement.set(entry, { start: entry.start, end: entry.end });
            const previous = lane[index - 1];

            if (previous && handoff(previous, entry)) {
                const group = sharedDays.get(entry.start) ?? [previous];
                group.push(entry);
                sharedDays.set(entry.start, group);
            }
        });

        for (const [day, group] of sharedDays) {
            group.forEach((entry, index) => {
                const bounds = placement.get(entry)!;

                if (entry.start === day) {
                    bounds.start = day + index / group.length;
                }

                if (entry.end === day + 1) {
                    bounds.end = day + (index + 1) / group.length;
                }
            });
        }
    }

    return entries.map((entry) => {
        const bounds = placement.get(entry)!;

        return {
            ...entry.item,
            lane: entry.lane,
            display_start_index: bounds.start,
            display_span_days: bounds.end - bounds.start,
        };
    });
}

// Hues that tint finished bookings in the dark admin design styles, so
// neighbouring history bars are told apart instead of one flat grey.
const historyHues = [
    '#6366F1',
    '#0EA5E9',
    '#14B8A6',
    '#22C55E',
    '#EAB308',
    '#F97316',
    '#EC4899',
    '#A855F7',
];

export function timelineHistoryColor(
    base: string,
    id: number | string,
    amount = 0.42,
): string {
    if (!/^#[0-9a-f]{6}$/i.test(base)) {
        return base;
    }

    const key = String(id);
    let hash = 0;

    for (let index = 0; index < key.length; index += 1) {
        hash = (hash * 31 + key.charCodeAt(index)) >>> 0;
    }

    const hue = historyHues[hash % historyHues.length];
    const mix = [1, 3, 5].map((offset) => {
        const from = Number.parseInt(base.slice(offset, offset + 2), 16);
        const to = Number.parseInt(hue.slice(offset, offset + 2), 16);

        return Math.round(from + (to - from) * amount)
            .toString(16)
            .padStart(2, '0');
    });

    return `#${mix.join('')}`.toUpperCase();
}
