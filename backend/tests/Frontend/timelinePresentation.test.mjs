import assert from 'node:assert/strict';
import test from 'node:test';
import {occupancyLanes, timelineHistoryColor, timelineMonthBands, vehicleNameParts, vehicleRowColor} from '../../resources/js/lib/timelinePresentation.ts';

test('vehicle identity and name colors do not depend on filtering order', () => {
    assert.equal(vehicleRowColor(51), vehicleRowColor(51));
    assert.notEqual(vehicleRowColor(1), vehicleRowColor(2));
    assert.equal(vehicleNameParts('PCX 160cc, Black, 2022').color, 'Black');
    assert.equal(vehicleNameParts('Unrecognized <script>').before, 'Unrecognized <script>');
    assert.equal(vehicleNameParts('Redwood scooter').ink, null);
});

test('month bands repeat every week and stop at month changes', () => {
    const dates = Array.from({length: 20}, (_, index) => {
        const date = new Date(Date.UTC(2026, 11, 28 + index)).toISOString().slice(0, 10);

        return {date, month: date.slice(0, 7)};
    });
    const bands = timelineMonthBands(dates);
    assert.deepEqual(bands.map(({span}) => span), [4, 3, 7, 6]);
    assert.deepEqual(bands.map(({start}) => start), [0, 4, 7, 14]);
});

test('overlapping requests remain independently clickable and adjacent ranges reuse a lane', () => {
    const input = [
        {id: 3, start_index: 5, span_days: 2},
        {id: 2, start_index: 1, span_days: 3},
        {id: 1, start_index: 0, span_days: 5},
    ];
    assert.deepEqual(occupancyLanes(input).map(({id, lane}) => [id, lane]), [[1, 0], [2, 1], [3, 0]]);
    assert.equal(input[0].id, 3);
});

test('finished bookings get a stable tint of their own in dark design styles', () => {
    const first = timelineHistoryColor('#2A2A2A', 'booking-1');
    assert.match(first, /^#[0-9A-F]{6}$/);
    assert.equal(timelineHistoryColor('#2A2A2A', 'booking-1'), first);
    const tints = new Set(Array.from({length: 8}, (_, index) => timelineHistoryColor('#2A2A2A', `booking-${index}`)));
    assert.ok(tints.size > 3);
    assert.equal(timelineHistoryColor('not-a-color', 1), 'not-a-color');
});

test('vehicle display name moves ABS to the end and keeps other names', async () => {
    const { vehicleDisplayName } = await import('../../resources/js/lib/timelinePresentation.ts');
    assert.equal(vehicleDisplayName('Filano 125cc, ABS, Blue, 2027'), 'Filano 125cc, Blue, 2027, ABS');
    assert.equal(vehicleDisplayName('Aerox 155cc, ABS Green, 2018'), 'Aerox 155cc, Green, 2018, ABS');
    assert.equal(vehicleDisplayName('Click 125cc, Blue, 2019, ABS'), 'Click 125cc, Blue, 2019, ABS');
    assert.equal(vehicleDisplayName('PCX 160cc, Black, 2022'), 'PCX 160cc, Black, 2022');
    assert.equal(vehicleDisplayName('ADV 160cc, ABS, Red, 2024'), 'ADV 160cc, Red, 2024, ABS');
});
