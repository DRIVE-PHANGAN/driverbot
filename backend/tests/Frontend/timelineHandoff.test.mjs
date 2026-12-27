import assert from 'node:assert/strict';
import test from 'node:test';
import {
    timelineBookingGeometry,
    timelineOccupancyLayout,
} from '../../resources/js/lib/timelineGeometry.ts';
import { occupancyLanes } from '../../resources/js/lib/timelinePresentation.ts';

const rangeStart = '2026-12-01';
const day = (value) => Date.parse(`${value}T00:00:00Z`) / 86_400_000;
const booking = (
    id,
    starts_on,
    ends_on,
    pickup = '09:00',
    dropoff = '09:00',
) => ({
    id,
    type: 'booking',
    status: 'approved',
    label: `Booking ${id}`,
    starts_on,
    ends_on,
    start_index: day(starts_on) - day(rangeStart),
    span_days: day(ends_on) - day(starts_on) + 1,
    starts_at: `${starts_on}T${pickup}:00+07:00`,
    ends_at: `${ends_on}T${dropoff}:00+07:00`,
    interval_precision: 'exact',
    booking_public_id: `booking-${id}`,
    continues_before: false,
    continues_after: false,
});
const bounds = (entries) =>
    entries.map(({ id, lane, display_start_index, display_span_days }) => ({
        id,
        lane,
        start: display_start_index,
        end: display_start_index + display_span_days,
    }));

test('return and next pickup share one day equally without increasing row height', () => {
    const first = booking(1, '2026-12-01', '2026-12-03');
    const next = booking(2, '2026-12-03', '2026-12-06', '12:00');
    const input = [next, first];
    const before = structuredClone(input);
    const result = occupancyLanes(input, rangeStart);

    assert.deepEqual(bounds(result), [
        { id: 1, lane: 0, start: 0, end: 2.5 },
        { id: 2, lane: 0, start: 2.5, end: 6 },
    ]);
    assert.deepEqual(
        input,
        before,
        'server dates and selection ranges are unchanged',
    );

    for (const compact of [true, false]) {
        for (const zoom of [0.5, 0.75, 1, 1.5, 2]) {
            const original = timelineOccupancyLayout(zoom, compact, 0);
            assert.ok(
                result.every(
                    ({ lane }) =>
                        timelineOccupancyLayout(zoom, compact, lane).top ===
                        original.top,
                ),
            );
        }
    }

    assert.equal(
        result[1].booking_public_id,
        'booking-2',
        'booking targets survive placement',
    );
});

test('equal exact endpoints are a handoff, even with UTC and Bangkok timestamp encodings', () => {
    const first = booking(1, '2026-12-01', '2026-12-03', '09:00', '00:30');
    const next = booking(2, '2026-12-03', '2026-12-04', '00:30');
    first.ends_at = '2026-12-02T17:30:00Z';
    next.starts_at = '2026-12-02T17:30:00Z';
    assert.deepEqual(bounds(occupancyLanes([next, first], rangeStart)), [
        { id: 1, lane: 0, start: 0, end: 2.5 },
        { id: 2, lane: 0, start: 2.5, end: 4 },
    ]);
});

test('a real overlap keeps independent targets in separate lanes, including a one-minute conflict', () => {
    const first = booking(1, '2026-12-01', '2026-12-03', '09:00', '12:01');
    const next = booking(2, '2026-12-03', '2026-12-06', '12:00');
    const result = occupancyLanes([next, first], rangeStart);
    assert.deepEqual(bounds(result), [
        { id: 1, lane: 0, start: 0, end: 3 },
        { id: 2, lane: 1, start: 2, end: 6 },
    ]);
    assert.deepEqual(new Set(result.map(({ id }) => id)), new Set([1, 2]));
});

test('a handoff within an overlapping lane never conceals a longer conflicting rental', () => {
    const long = booking(1, '2026-12-01', '2026-12-06');
    const first = booking(2, '2026-12-02', '2026-12-03');
    const next = booking(3, '2026-12-03', '2026-12-05', '12:00');
    assert.deepEqual(bounds(occupancyLanes([next, long, first], rangeStart)), [
        { id: 1, lane: 0, start: 0, end: 6 },
        { id: 2, lane: 1, start: 1, end: 2.5 },
        { id: 3, lane: 1, start: 2.5, end: 5 },
    ]);
});

test('two sequential short bookings share the day instead of covering each other', () => {
    const first = booking(1, '2026-12-03', '2026-12-03', '08:00', '10:00');
    const next = booking(2, '2026-12-03', '2026-12-03', '10:00', '13:00');
    assert.deepEqual(bounds(occupancyLanes([next, first], rangeStart)), [
        { id: 1, lane: 0, start: 2, end: 2.5 },
        { id: 2, lane: 0, start: 2.5, end: 3 },
    ]);
});

test('unknown, invalid, reversed and timezone-less hours still share the turnover day', () => {
    const first = booking(1, '2026-12-01', '2026-12-03');
    const next = booking(2, '2026-12-03', '2026-12-04', '12:00');

    for (const invalid of [
        { interval_precision: 'conservative' },
        { starts_at: null },
        { ends_at: null },
        { starts_at: 'not a timestamp' },
        { ends_at: '2026-12-03T09:00:00' },
        { ends_at: first.starts_at },
        { ends_at: '2026-11-30T09:00:00+07:00' },
        { starts_on: '2026-11-30' },
    ]) {
        const result = occupancyLanes(
            [{ ...first, ...invalid }, next],
            rangeStart,
        );
        assert.deepEqual(
            result.map(({ lane }) => lane),
            [0, 0],
            JSON.stringify(invalid),
        );
        assert.equal(result[0].display_span_days, 2.5);
    }
});

test('maintenance keeps whole-day conflict lanes; date-only bookings share the day', () => {
    const maintenance = {
        ...booking(1, '2026-12-01', '2026-12-03'),
        type: 'maintenance',
        interval_precision: 'maintenance',
        booking_public_id: null,
    };
    const next = booking(2, '2026-12-03', '2026-12-04', '12:00');
    const result = occupancyLanes([maintenance, next], rangeStart);
    assert.deepEqual(bounds(result), [
        { id: 1, lane: 0, start: 0, end: 3 },
        { id: 2, lane: 1, start: 2, end: 4 },
    ]);
    assert.equal(result[0].booking_public_id, null);
    assert.deepEqual(
        occupancyLanes(
            [{ id: 'legacy', start_index: 0, span_days: 3 }, next],
            rangeStart,
        ).map(({ lane }) => lane),
        [0, 0],
    );
});

test('midnight returns exclude the next day, including completed history and clipped views', () => {
    const first = booking(1, '2026-12-01', '2026-12-03', '09:00', '00:00');
    const next = booking(2, '2026-12-03', '2026-12-05', '00:00');
    assert.deepEqual(bounds(occupancyLanes([first, next], rangeStart)), [
        { id: 1, lane: 0, start: 0, end: 2 },
        { id: 2, lane: 0, start: 2, end: 5 },
    ]);
    assert.deepEqual(
        bounds(
            occupancyLanes(
                [
                    {
                        ...first,
                        id: 'completed:1',
                        status: 'completed',
                        ends_on: '2026-12-02',
                        span_days: 2,
                    },
                    next,
                ],
                rangeStart,
            ),
        ),
        [
            { id: 'completed:1', lane: 0, start: 0, end: 2 },
            { id: 2, lane: 0, start: 2, end: 5 },
        ],
    );
    const clipped = {
        ...first,
        start_index: 0,
        span_days: 1,
        continues_before: true,
    };
    assert.deepEqual(
        occupancyLanes([clipped], '2026-12-03'),
        [],
        'exclusive endpoint outside the view adds no ghost block',
    );
});

test('one-day bookings and three sequential rentals divide the day without overlapping at every density and zoom', () => {
    const input = [
        booking(3, '2026-12-03', '2026-12-05', '16:00'),
        booking(2, '2026-12-03', '2026-12-03', '10:00', '14:00'),
        booking(1, '2026-12-01', '2026-12-03', '09:00', '09:00'),
    ];
    const result = occupancyLanes(input, rangeStart);
    assert.deepEqual(
        result.map(({ lane }) => lane),
        [0, 0, 0],
    );
    assert.equal(
        result[0].display_start_index + result[0].display_span_days,
        2 + 1 / 3,
    );
    assert.equal(result[1].display_start_index, 2 + 1 / 3);
    assert.equal(
        result[1].display_start_index + result[1].display_span_days,
        2 + 2 / 3,
    );
    assert.equal(result[2].display_start_index, 2 + 2 / 3);

    for (const zoom of [0.5, 0.75, 1, 1.5, 2]) {
        for (const density of [36, 48, 60]) {
            const width = Math.max(24, density * zoom);
            const boxes = result.map(
                ({ display_start_index, display_span_days }) =>
                    timelineBookingGeometry(
                        184,
                        width,
                        display_start_index,
                        display_span_days,
                        zoom,
                    ),
            );
            assert.ok(boxes.every(({ width }) => width > 0));
            assert.ok(boxes[0].left + boxes[0].width <= boxes[1].left);
            assert.ok(boxes[1].left + boxes[1].width <= boxes[2].left);
            assert.ok(
                boxes[1].left >= 184 + 2 * width &&
                    boxes[1].left + boxes[1].width <= 184 + 3 * width,
            );
        }
    }

    const short = occupancyLanes([input[1]], rangeStart)[0];
    assert.equal(
        short.display_span_days,
        1,
        'an isolated short booking keeps a full-day target',
    );
});

test('clipped handoffs at either viewport edge keep fractional placement inside visible cells', () => {
    const first = {
        ...booking(1, '2026-11-28', '2026-12-01'),
        start_index: 0,
        span_days: 1,
        continues_before: true,
    };
    const next = {
        ...booking(2, '2026-12-01', '2026-12-08', '12:00'),
        span_days: 4,
        continues_after: true,
    };
    assert.deepEqual(bounds(occupancyLanes([next, first], rangeStart)), [
        { id: 1, lane: 0, start: 0, end: 0.5 },
        { id: 2, lane: 0, start: 0.5, end: 4 },
    ]);
    const last = {
        ...booking(3, '2026-12-04', '2026-12-09', '12:00'),
        span_days: 1,
        continues_after: true,
    };
    const previous = booking(4, '2026-12-02', '2026-12-04');
    assert.deepEqual(bounds(occupancyLanes([last, previous], rangeStart)), [
        { id: 4, lane: 0, start: 1, end: 3.5 },
        { id: 3, lane: 0, start: 3.5, end: 4 },
    ]);
});

test('a completed rental returned after the next pickup still shares the day', () => {
    const history = {
        ...booking(1, '2026-12-01', '2026-12-03', '09:00', '15:00'),
        status: 'completed',
    };
    const next = booking(2, '2026-12-03', '2026-12-06', '10:00');
    assert.deepEqual(bounds(occupancyLanes([next, history], rangeStart)), [
        { id: 1, lane: 0, start: 0, end: 2.5 },
        { id: 2, lane: 0, start: 2.5, end: 6 },
    ]);
});

test('bookings overlapping by more than one day keep separate lanes', () => {
    const first = { ...booking(1, '2026-12-01', '2026-12-04'), interval_precision: 'conservative' };
    const next = booking(2, '2026-12-03', '2026-12-06', '12:00');
    assert.deepEqual(
        occupancyLanes([first, next], rangeStart).map(({ lane }) => lane),
        [0, 1],
    );
});
