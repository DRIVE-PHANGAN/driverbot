import test from 'node:test';
import assert from 'node:assert/strict';
import {
    galleryIndex,
    gallerySwipe,
} from '../../resources/js/website/gallery.ts';
import {
    rentalMinimumDays,
    validPeriod,
    selectCalendarDay,
    calendarSeason,
} from '../../resources/js/website/domain.ts';

test('gallery handles empty, single and cycling image collections', () => {
    assert.equal(galleryIndex(8, 0), 0);
    assert.equal(galleryIndex(-1, 1), 0);
    assert.equal(galleryIndex(-1, 3), 2);
    assert.equal(galleryIndex(3, 3), 0);
    assert.equal(galleryIndex(7, 3), 1);
});

test('swipe changes images only for intentional horizontal gestures', () => {
    assert.equal(gallerySwipe(200, 100, 100, 105), 1);
    assert.equal(gallerySwipe(100, 100, 200, 105), -1);
    assert.equal(gallerySwipe(200, 100, 180, 100), 0);
    assert.equal(gallerySwipe(200, 100, 100, 250), 0);
});

test('customer minimum defaults to five days and preserves explicit positive owner values', () => {
    assert.equal(rentalMinimumDays(), 5);
    assert.equal(rentalMinimumDays('1'), 1);
    assert.equal(rentalMinimumDays('7'), 7);
    assert.equal(rentalMinimumDays('bad'), 5);
    assert.equal(rentalMinimumDays(0), 5);
    assert.equal(rentalMinimumDays(-1), 5);
    assert.equal(validPeriod('2026-11-10', '2026-11-14', rentalMinimumDays()), false);
    assert.equal(validPeriod('2026-11-10', '2026-11-15', rentalMinimumDays()), true);
    assert.equal(validPeriod('2026-11-10', '2026-11-12', 3), false);
    assert.equal(validPeriod('2026-11-10', '2026-11-13', 3), true);
    assert.equal(validPeriod('2026-12-30', '2027-01-02', 3), true);
    assert.equal(validPeriod('2028-02-28', '2028-03-02', 3), true);
    assert.equal(validPeriod('2026-11-10', '2026-11-13', 7), false);
    const selection = { start: '2026-11-10', end: '' };
    assert.deepEqual(
        selectCalendarDay(selection, '2026-11-12', '2026-11-05', [], 3),
        { selection, error: 'minimum' },
    );
    assert.deepEqual(
        selectCalendarDay(selection, '2026-11-13', '2026-11-05', [], 3),
        { selection: { ...selection, end: '2026-11-13' }, error: null },
    );
});

test('calendar accepts only API season keys and never guesses months on the client', () => {
    for (const key of ['low', 'middle', 'high']) {
        assert.equal(calendarSeason(key), key);
    }

    for (const key of ['summer', '', null, undefined, 1, {}, '<script>']) {
        assert.equal(calendarSeason(key), null);
    }
});
