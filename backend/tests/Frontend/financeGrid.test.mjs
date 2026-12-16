import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import {
    financeCell,
    financeMoney,
    financePlain,
    moveInGrid,
} from '../../resources/js/lib/finance.ts';

const read = (path) =>
    readFile(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');

test('arrow keys move one cell and stop at the edges', () => {
    const size = { rows: 3, cols: 24 };

    assert.deepEqual(moveInGrid('ArrowRight', { row: 0, col: 0 }, size), {
        row: 0,
        col: 1,
    });
    assert.deepEqual(moveInGrid('ArrowDown', { row: 2, col: 5 }, size), {
        row: 2,
        col: 5,
    });
    assert.deepEqual(moveInGrid('ArrowLeft', { row: 1, col: 0 }, size), {
        row: 1,
        col: 0,
    });
    assert.deepEqual(moveInGrid('ArrowUp', { row: 1, col: 3 }, size), {
        row: 0,
        col: 3,
    });
    assert.deepEqual(moveInGrid('End', { row: 1, col: 3 }, size), {
        row: 1,
        col: 23,
    });
    assert.deepEqual(moveInGrid('Home', { row: 1, col: 3 }, size), {
        row: 1,
        col: 0,
    });
    assert.equal(moveInGrid('Enter', { row: 0, col: 0 }, size), null);
    assert.equal(
        moveInGrid('ArrowDown', { row: 0, col: 0 }, { rows: 0, cols: 24 }),
        null,
    );
});

test('amounts are whole baht and empty cells stay blank', () => {
    assert.equal(financeCell(0, 'en'), '');
    assert.equal(financeCell(12500, 'en'), '12,500');
    assert.equal(financePlain(-400, 'en'), '-400');
    assert.equal(financeMoney(-1200, 'en'), '−฿1,200');
    assert.equal(financeMoney(1200.6, 'en'), '฿1,201');
});

test('the finance tabs share one layout and the year sheet uses the grid', async () => {
    const layout = await read('components/finance/FinanceLayout.vue');
    const overview = await read('pages/finance/Index.vue');
    const sheet = await read('pages/finance/YearSheet.vue');
    const grid = await read('components/finance/FinanceGrid.vue');

    assert.match(layout, /href: '\/finance\/year'/);
    assert.match(layout, /storage-key="finance_palette_schemes"/);
    assert.match(overview, /<FinanceLayout/);
    assert.match(overview, /<FinanceFleetTable/);
    assert.match(sheet, /<FinanceLayout/);
    assert.match(sheet, /<FinanceGrid/);
    // Only the focused cell is in the Tab order; arrows move between cells.
    assert.match(
        grid,
        /active\.col === g \* columns\.length \+ c\s+\? 0\s+: -1/,
    );
    assert.match(grid, /@keydown="onKeydown"/);

    // No inline <style> injection or HTML strings: the admin CSP forbids them.
    for (const source of [layout, overview, sheet, grid]) {
        assert.doesNotMatch(source, /v-html/);
        assert.doesNotMatch(source, /setAttribute\(\s*'style'/);
    }
});
