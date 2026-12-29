import assert from 'node:assert/strict';
import test from 'node:test';
import {
    dailySplit,
    rentalDaysBetween,
} from '../../resources/js/lib/rentalAverage.ts';

test('a booking total is split into days and a rounded price per day', () => {
    assert.equal(rentalDaysBetween('2027-01-18', '2027-01-23'), 5);
    assert.equal(rentalDaysBetween('2027-01-18', '2027-01-18'), 1);
    assert.equal(rentalDaysBetween(null, '2027-01-23'), null);
    const split = dailySplit(1500, 5);
    assert.equal(split.days, 5);
    assert.equal(split.perDay, 300);
    assert.equal(dailySplit(null, 5), null);
    assert.equal(dailySplit(1500, 0), null);
});
