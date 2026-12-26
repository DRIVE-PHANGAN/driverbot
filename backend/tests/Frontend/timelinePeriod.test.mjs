import assert from 'node:assert/strict';
import test from 'node:test';

import {
    shiftTimelineRange,
    timelineQuickRangeDays,
    timelineRangeFromToday,
} from '../../resources/js/lib/timelinePeriod.ts';

test('fullscreen quick ranges expose the approved day options', () => {
    assert.deepEqual(timelineQuickRangeDays, [30, 45, 60, 90, 180]);
});

test('quick ranges open one week before today', () => {
    assert.deepEqual(timelineRangeFromToday('2026-08-12', 30), {
        startsOn: '2026-08-05',
        endsOn: '2026-09-03',
    });
    assert.deepEqual(timelineRangeFromToday('2026-08-12', 90), {
        startsOn: '2026-08-05',
        endsOn: '2026-11-02',
    });
});

test('quick ranges reject an invalid business date', () => {
    assert.equal(timelineRangeFromToday('2026-02-30', 30), null);
});

test('period arrows preserve a two-calendar-month window', () => {
    assert.deepEqual(
        shiftTimelineRange('2026-07-01', '2026-08-31', 1),
        {
            startsOn: '2026-09-01',
            endsOn: '2026-10-31',
        },
    );
    assert.deepEqual(
        shiftTimelineRange('2026-07-01', '2026-08-31', -1),
        {
            startsOn: '2026-05-01',
            endsOn: '2026-06-30',
        },
    );
});
