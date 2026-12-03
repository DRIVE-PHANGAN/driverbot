import type { BusyPeriod, SeasonKey } from './domain';

const moveCalendarDay = (day: string, offset: number) =>
    new Date(Date.parse(`${day}T00:00:00Z`) + offset * 86400000)
        .toISOString()
        .slice(0, 10);

type DayState = { busy: boolean; season: SeasonKey | null; revision: number };
export type CalendarState = {
    revision: number;
    days: Map<string, DayState>;
    busy: BusyPeriod[];
    seasons: Record<string, SeasonKey | null>;
    subscribers: Set<() => void>;
};
const states = new WeakMap<object, CalendarState>();

export function calendarState(owner: object): CalendarState {
    let state = states.get(owner);

    if (!state) {
        state = {
            revision: 0,
            days: new Map(),
            busy: [],
            seasons: {},
            subscribers: new Set(),
        };
        states.set(owner, state);
    }

    return state;
}

/** A late response never overwrites fresher day metadata or unrelated cached months. */
export function applyCalendarResponse(
    state: CalendarState,
    from: string,
    to: string,
    busy: BusyPeriod[],
    seasons: Record<string, unknown>,
    revision: number,
): void {
    let count = 0;

    for (let day = from; day <= to; day = moveCalendarDay(day, 1)) {
        if (++count > 740) {
            throw new Error('Calendar response range exceeded');
        }

        if ((state.days.get(day)?.revision ?? -1) > revision) {
            continue;
        }

        const key = seasons[day];
        const season =
            key === 'low' || key === 'middle' || key === 'high' ? key : null;
        state.days.set(day, {
            busy: busy.some(
                (range) => day >= range.starts_on && day <= range.ends_on,
            ),
            season,
            revision,
        });
        state.seasons[day] = season;
    }

    const ranges: BusyPeriod[] = [];

    for (const [day, data] of [...state.days].sort(([a], [b]) =>
        a.localeCompare(b),
    )) {
        if (!data.busy) {
            continue;
        }

        const last = ranges[ranges.length - 1];

        if (last && moveCalendarDay(last.ends_on, 1) === day) {
            last.ends_on = day;
        } else {
            ranges.push({ starts_on: day, ends_on: day });
        }
    }

    state.busy = ranges;
    state.subscribers.forEach((update) => update());
}
