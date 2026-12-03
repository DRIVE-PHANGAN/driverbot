import assert from 'node:assert/strict';
import test from 'node:test';
import {
    averageRentalRate,
    rentalPreviewTotal,
} from '../../resources/js/lib/rentalAverage.ts';

test('manual preview total and average use the agreed amount while the automatic quote remains intact', () => {
    const quote = Object.freeze({ final_total: 1500, total_days: 5 });
    const displayed = rentalPreviewTotal(quote.final_total, true, '1650');
    assert.equal(displayed, 1650);
    assert.equal(averageRentalRate(displayed, quote.total_days), 330);
    assert.equal(quote.final_total, 1500);
    assert.equal(rentalPreviewTotal(quote.final_total, false, '1650'), 1500);
    assert.equal(
        averageRentalRate(rentalPreviewTotal(1500, false, ''), 5),
        300,
    );
});

test('blank and invalid manual drafts remain unset instead of reverting to automatic total or fabricated zero', () => {
    for (const input of [
        '',
        ' ',
        undefined,
        null,
        'abc',
        '-1',
        '1650.5',
        '1e3',
        'Infinity',
        Infinity,
        NaN,
        100000000,
    ]) {
        const displayed = rentalPreviewTotal(1500, true, input);
        assert.equal(displayed, null, String(input));
        assert.equal(averageRentalRate(displayed, 5), null);
    }

    assert.equal(rentalPreviewTotal(1500, true, '0'), 0);
    assert.equal(rentalPreviewTotal(1500, true, 99999999), 99999999);
    assert.equal(rentalPreviewTotal(1500, false, 'invalid'), 1500);
});

test('average uses actual final rental total and real days, independent of tariff anchors', () => {
    assert.equal(averageRentalRate(1650, 5), 330);
    assert.equal(averageRentalRate('1000', 3), 1000 / 3);
    assert.equal(averageRentalRate(0, 3), 0);
    const manual = {
        final_total: 1234,
        calculated_total: 1650,
        total_days: 5,
        deposit: 5000,
        prepayment: 1500,
        tier_key: '1d',
    };
    assert.equal(
        averageRentalRate(manual.final_total, manual.total_days),
        246.8,
    );
    assert.equal(manual.calculated_total, 1650);
});
test('missing, invalid, negative totals or invalid day counts have no fabricated average', () => {
    for (const total of ['', ' ', undefined, null, 'abc', -1, Infinity]) {
        assert.equal(averageRentalRate(total, 5), null);
    }

    for (const days of [0, -1, 2.5, Infinity, NaN]) {
        assert.equal(averageRentalRate(1650, days), null);
    }
});
