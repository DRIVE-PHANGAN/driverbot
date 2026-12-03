import assert from 'node:assert/strict';
import test from 'node:test';
import {
    isTimelineColor,
    timelineColorStyle,
    timelineEntryLabel,
    timelineEntryTitle,
    timelineHasHistoryAt,
    timelineStatusClasses,
} from '../../resources/js/lib/timeline.ts';
import { occupancyLanes, timelineVisibleStats } from '../../resources/js/lib/timelinePresentation.ts';

const history = {
    id: 'completed:old-booking', type: 'booking', status: 'completed',
    label: 'Customer', starts_on: '2026-11-05', ends_on: '2026-11-07',
    scheduled_starts_on: '2026-11-05', scheduled_ends_on: '2026-11-15',
    start_index: 0, span_days: 3, continues_before: false, continues_after: false,
    booking_public_id: 'old-booking', blocks_availability: false, is_history: true,
    completed_at: '2026-11-07T05:30:00Z',
    ends_at: '2026-11-07T05:30:00Z', completion_time_verified: true, return_time_recorded: true,
};
const t = (value) => value;
const range = (start, end) => `${start} / ${end}`;

test('timeline colors retain a readable foreground and accept only six-digit hex', () => {
    assert.deepEqual(timelineColorStyle('#F0F0F0'), {
        backgroundColor: '#F0F0F0', color: '#000000', borderColor: '#000000',
    });
    assert.deepEqual(timelineColorStyle('#123456'), {
        backgroundColor: '#123456', color: '#FFFFFF', borderColor: '#FFFFFF',
    });
    assert.equal(timelineColorStyle('#757575').color, '#FFFFFF');
    assert.equal(timelineColorStyle('#767676').color, '#000000');

    for (const badColor of ['red', '#fff', '#abcdef00', '#abcdef\n', '#112233;display:none']) {
        assert.equal(isTimelineColor(badColor), false);
        assert.equal(timelineColorStyle(badColor), undefined);
    }
});

test('completed entries have a text label and distinct muted, dashed styling', () => {
    assert.equal(timelineEntryLabel(history, t), 'Completed · Customer');
    assert.equal(timelineEntryLabel({ ...history, status: 'active' }, t), 'Customer');
    assert.match(timelineStatusClasses.completed, /border-dashed/);
    assert.match(timelineStatusClasses.completed, /text-slate-800/);
    assert.notEqual(timelineStatusClasses.completed, timelineStatusClasses.active);
    assert.equal(timelineEntryLabel(history, (message) => message === 'Completed' ? 'Завершена' : message), 'Завершена · Customer');
});

test('early completion describes effective history separately from original dates', () => {
    const title = timelineEntryTitle(history, t, range, (date) => `formatted ${date}`);
    assert.match(title, /2026-11-05 \/ 2026-11-07/);
    assert.match(title, /Planned rental: 2026-11-05 \/ 2026-11-15/);
    assert.match(title, /Completed at: formatted 2026-11-07T05:30:00Z/);
    assert.match(title, /History only. New rentals can use free dates./);
    assert.doesNotMatch(title, /Exact rental times are incomplete/);
});

test('scheduled exact hours and an audit timestamp do not invent a verified return', () => {
    const title = timelineEntryTitle({ ...history, completion_time_verified: false, return_time_recorded: false }, t, range, (date) => date);
    assert.match(title, /Completed at:/);
    assert.match(title, /Shown period is the planned rental./);
    assert.doesNotMatch(title, /Exact rental times are incomplete/);
});

test('manually confirmed historical return is not labelled unknown', () => {
    const title = timelineEntryTitle({ ...history, completion_time_verified: false, return_time_recorded: true, completed_at: null }, t, range, () => assert.fail('no audit timestamp'));
    assert.doesNotMatch(title, /Exact rental times are incomplete|Shown period is the planned rental./);
});

test('legacy history does not fabricate an exact return time', () => {
    const title = timelineEntryTitle({ ...history, completed_at: null, starts_at: null, ends_at: null }, t, range, () => {
        assert.fail('unknown legacy time must not be formatted');
    });
    assert.match(title, /Exact rental times are incomplete/);
    assert.doesNotMatch(title, /Completed at:/);
});

test('history never changes available vehicles or blocking counts', () => {
    const free = { occupancies: [history], blocked_ranges: [] };
    const occupied = { occupancies: [{ ...history, id: 1, status: 'active' }], blocked_ranges: [{ start_index: 3, span_days: 2 }] };
    assert.deepEqual(timelineVisibleStats([free, occupied]), { vehicles: 2, available: 1, occupancies: 1 });
    assert.equal(timelineHasHistoryAt(free.occupancies, 0), true);
    assert.equal(timelineHasHistoryAt(free.occupancies, 2), true);
    assert.equal(timelineHasHistoryAt(free.occupancies, 3), false, 'remaining planned days have no historical overlay');
    assert.equal(timelineHasHistoryAt(occupied.occupancies, 3), false);
});

test('stable string history IDs and numeric occupancy IDs stack independently', () => {
    const active = { ...history, id: 1, status: 'active', start_index: 0, span_days: 2 };
    const maintenance = { ...history, id: 20, status: 'maintenance', start_index: 3, span_days: 1 };
    const input = [history, active, maintenance];
    const result = occupancyLanes(input);
    assert.deepEqual(result.map(({ id, lane }) => [id, lane]), [[1, 0], ['completed:old-booking', 1], [20, 0]]);
    assert.equal(input[0], history, 'layout does not mutate server props');
    assert.equal(result[2].id, 20, 'maintenance retains its real occupancy ID');
});
