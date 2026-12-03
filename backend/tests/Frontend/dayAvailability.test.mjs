import test from 'node:test';
import assert from 'node:assert/strict';
import {
    publicDayAvailability,
    dayUnavailable,
} from '../../resources/js/website/dayAvailability.ts';
const payload = (rows) => ({
    interval_semantics: 'half_open',
    pickup_time: '12:00',
    return_time: '12:00',
    selected_starts_on: '2026-11-07',
    day_availability: rows,
});
const partial = {
    date: '2026-11-10',
    state: 'partial',
    can_start: true,
    can_end: true,
};
test('partial return day is selectable when the server confirms the noon whole period', () => {
    const row = publicDayAvailability(payload([partial]), '2026-11-07').get(
        partial.date,
    );
    assert.equal(row.state, 'partial');
    assert.equal(dayUnavailable(row, false), false);
    assert.equal(dayUnavailable(row, true), false);
});
test('an end cannot cross interior occupancy even when its own day is free', () => {
    const row = {
        date: '2026-11-13',
        state: 'free',
        can_start: true,
        can_end: false,
    };
    const map = publicDayAvailability(payload([row]), '2026-11-07');
    assert.equal(dayUnavailable(map.get(row.date), true), true);
    assert.equal(dayUnavailable(map.get(row.date), false), false);
});
test('missing, stale-start, wrong-time and malformed calendar responses fail closed', () => {
    assert.throws(() => publicDayAvailability({ busy: [] }, null));
    assert.throws(() =>
        publicDayAvailability(payload([partial]), '2026-11-08'),
    );
    assert.throws(() =>
        publicDayAvailability(
            { ...payload([partial]), pickup_time: '14:00' },
            '2026-11-07',
        ),
    );
    assert.throws(() =>
        publicDayAvailability(payload([partial, partial]), '2026-11-07'),
    );
    assert.throws(() =>
        publicDayAvailability(
            payload([{ ...partial, date: '2026-02-30' }]),
            '2026-11-07',
        ),
    );
    assert.equal(dayUnavailable(undefined, true), true);
    assert.equal(dayUnavailable({ ...partial, can_end: null }, true), true);
});
test('a fresh selected-start projection replaces end capabilities across month navigation', () => {
    const first = publicDayAvailability(
        payload([{ ...partial, date: '2026-12-01', can_end: false }]),
        '2026-11-07',
    );
    const second = publicDayAvailability(
        {
            ...payload([{ ...partial, date: '2026-12-01', can_end: true }]),
            selected_starts_on: '2026-11-28',
        },
        '2026-11-28',
    );
    assert(dayUnavailable(first.get('2026-12-01'), true));
    assert(!dayUnavailable(second.get('2026-12-01'), true));
});
