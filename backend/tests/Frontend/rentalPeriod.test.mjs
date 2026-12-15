import assert from 'node:assert/strict';
import test from 'node:test';
import {rentalDayCount} from '../../resources/js/lib/rentalPeriod.ts';
test('rental preview matches date-only days, not inclusive calendar cells', () => {
    assert.equal(rentalDayCount('2026-08-20', '2026-08-27'), 7);
    assert.equal(rentalDayCount('2026-10-20', '2026-10-22'), 2);
    assert.equal(rentalDayCount('2026-10-20', '2026-10-20'), 1);
    assert.equal(rentalDayCount('2026-12-31', '2027-01-01'), 1);
    assert.equal(rentalDayCount('2026-02-30', '2026-03-02'), 0);
    assert.equal(rentalDayCount('2026-10-22', '2026-10-20'), 0);
});

test('admin start in the past follows the Bangkok clock like the server rule', async () => {
    const {rentalStartHasPassed} = await import('../../resources/js/lib/rentalPeriod.ts');
    // 2026-12-15 10:00 in Bangkok.
    const now = new Date('2026-12-15T03:00:00Z');
    assert.equal(rentalStartHasPassed('2026-12-14', '', now), true);
    assert.equal(rentalStartHasPassed('2026-12-15', '', now), false);
    assert.equal(rentalStartHasPassed('2026-12-16', '', now), false);
    assert.equal(rentalStartHasPassed('2026-12-15', '09:30', now), true);
    assert.equal(rentalStartHasPassed('2026-12-15', '10:30', now), false);
    // Late evening UTC is already the next day in Bangkok.
    assert.equal(rentalStartHasPassed('2026-12-15', '', new Date('2026-12-15T18:00:00Z')), true);
    assert.equal(rentalStartHasPassed('', '', now), false);
});
