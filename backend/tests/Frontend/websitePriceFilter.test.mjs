import test from 'node:test';
import assert from 'node:assert/strict';
import {
    priceToCents,
    priceFromCents,
    validPriceBudget,
    priceSubmission,
    priceSlider,
    movePriceThumb,
    withoutPriceBounds,
    priceDateState,
    priceBudgetForDates,
} from '../../resources/js/website/priceFilter.ts';

test('decimal budgets use exact cents and match server syntax without float rounding', () => {
    for (const [raw, cents] of [
        ['0', 0],
        ['0.01', 1],
        ['462.5', 46250],
        ['411.11', 41111],
        ['0001.20', 120],
        ['999999999.99', 99999999999],
    ]) {
        assert.equal(priceToCents(raw), cents);
        assert.equal(priceToCents(priceFromCents(cents)), cents);
    }

    for (const invalid of [
        '',
        '-1',
        '1e3',
        '+1',
        '1.234',
        '.5',
        '1.',
        'NaN',
        'Infinity',
        '1000000000',
        ' 1',
        '1\n',
    ]) {
        assert.equal(priceToCents(invalid), null);
    }

    for (const invalid of [-1, 1.5, NaN, Infinity, 100000000000]) {
        assert.throws(() => priceFromCents(invalid), RangeError);
    }
});

test('blank or one-sided budgets are valid; ordering and excessive precision are not', () => {
    for (const budget of [
        { min: '', max: '' },
        { min: '500', max: '' },
        { min: '', max: '0' },
        { min: '0.01', max: '0.01' },
    ]) {
        assert.equal(validPriceBudget(budget), true);
    }

    for (const budget of [
        { min: '500.01', max: '500' },
        { min: '0.001', max: '' },
        { min: '', max: 'NaN' },
    ]) {
        assert.equal(validPriceBudget(budget), false);
    }
});

test('hidden submissions preserve explicit out-of-dataset budgets but cleared dates omit both', () => {
    const budget = { min: '900.50', max: '1200' };
    assert.deepEqual(priceSubmission(budget, true), {
        valid: true,
        min: '900.50',
        max: '1200.00',
    });
    assert.deepEqual(priceSubmission(budget, false), {
        valid: true,
        min: null,
        max: null,
    });
    assert.deepEqual(priceSubmission({ min: '600', max: '500' }, true), {
        valid: false,
        min: null,
        max: null,
    });
});

test('slider extends only to real dataset and explicit bounds and never silently clamps them', () => {
    const slider = priceSlider('300.00', '500.00', {
        min: '100',
        max: '900.50',
    });
    assert.equal(slider.min, 10000);
    assert.equal(slider.max, 90050);
    assert.equal(slider.low, 10000);
    assert.equal(slider.high, 90050);
    assert.equal(slider.lowPercent, 0);
    assert.equal(slider.highPercent, 100);
    const oneSided = priceSlider('300', '500', { min: '900', max: '' });
    assert.equal(oneSided.low, 90000);
    assert.equal(oneSided.high, 90000);
});

test('null, invalid and inverted ranges do not invent a default slider domain', () => {
    for (const [min, max] of [
        ['', ''],
        ['300', ''],
        ['bad', '500'],
        ['500', '300'],
    ]) {
        assert.equal(priceSlider(min, max, { min: '100', max: '' }), null);
    }

    assert.equal(priceSlider('300', '500', { min: '600', max: '500' }), null);
});

test('a single-price dataset has accessible coincident thumbs and finite percentages', () => {
    const slider = priceSlider('462.50', '462.50', { min: '', max: '' });
    assert.deepEqual(slider, {
        min: 46250,
        max: 46250,
        low: 46250,
        high: 46250,
        lowPercent: 50,
        highPercent: 50,
    });
    assert.equal(movePriceThumb('min', 0, slider), 46250);
    assert.equal(movePriceThumb('max', Infinity, slider), 46250);
});

test('thumb crossing clamps only the moved thumb, not the other explicit budget', () => {
    const slider = priceSlider('100', '1000', { min: '300', max: '500' });
    assert.equal(movePriceThumb('min', 80000, slider), 50000);
    assert.equal(movePriceThumb('max', 20000, slider), 30000);
    assert.equal(slider.low, 30000);
    assert.equal(slider.high, 50000);
    assert.equal(movePriceThumb('min', NaN, slider), 30000);
});

test('clearing dates strips only price bounds from same-origin language/category/page links', () => {
    const base = 'https://rent.example.invalid/en/scooters';
    assert.equal(
        withoutPriceBounds(
            '/ru/scooters?price_min=300&price_max=500&page=2&category_id=7#catalog',
            base,
        ),
        '/ru/scooters?page=2&category_id=7#catalog',
    );
    assert.equal(
        withoutPriceBounds(
            'https://rent.example.invalid/en/cars?price_min=0&only_available=1',
            base,
        ),
        '/en/cars?only_available=1',
    );
    assert.equal(
        withoutPriceBounds('https://external.invalid/?price_min=3', base),
        'https://external.invalid/?price_min=3',
    );
    assert.equal(withoutPriceBounds('#starts-on', base), '#starts-on');
    assert.equal(
        withoutPriceBounds('mailto:team@example.invalid', base),
        'mailto:team@example.invalid',
    );
});

test('calendar partial-to-valid sequence preserves the budget but never submits incomplete dates', () => {
    const applied = ['2026-11-10', '2026-11-13'];
    let budget = { min: '200.50', max: '800.75' };
    const partial = priceDateState('2026-11-09', '', false, ...applied, true);
    assert.equal(partial, 'partial');
    budget = priceBudgetForDates(budget, partial);
    assert.deepEqual(budget, { min: '200.50', max: '800.75' });
    assert.deepEqual(priceSubmission(budget, false), {
        valid: true,
        min: null,
        max: null,
    });
    const completed = priceDateState(
        '2026-11-09',
        '2026-11-13',
        true,
        ...applied,
        true,
    );
    assert.equal(completed, 'pending');
    budget = priceBudgetForDates(budget, completed);
    assert.deepEqual(priceSubmission(budget, true), {
        valid: true,
        min: '200.50',
        max: '800.75',
    });
    assert.equal(priceDateState(...applied, true, ...applied, true), 'applied');
});

test('partial-to-empty and partial-to-complete-invalid reset without later resurrecting old bounds', () => {
    for (const [start, end, nativeValid, expected] of [
        ['', '', false, 'empty'],
        ['2026-11-13', '2026-11-10', false, 'invalid'],
        ['2026-11-10', '2026-11-11', false, 'invalid'],
    ]) {
        let budget = priceBudgetForDates(
            { min: '200.50', max: '800.75' },
            'partial',
        );
        const state = priceDateState(
            start,
            end,
            nativeValid,
            '2026-11-10',
            '2026-11-13',
            true,
        );
        assert.equal(state, expected);
        budget = priceBudgetForDates(budget, state);
        assert.deepEqual(budget, { min: '', max: '' });
        budget = priceBudgetForDates(budget, 'pending');
        assert.deepEqual(priceSubmission(budget, true), {
            valid: true,
            min: null,
            max: null,
        });
    }
});

test('actual sequential DOM date events retain pending budget and reset explicit empty/invalid periods', async (t) => {
    const runtime = process.env.PRICE_FILTER_PLAYWRIGHT_MODULE;
    let chromium;

    try {
        ({ chromium } = await import(runtime || 'playwright'));
    } catch {
        t.skip(
            'Optional DOM regression requires Playwright; set PRICE_FILTER_PLAYWRIGHT_MODULE to an existing runtime (no download).',
        );

        return;
    }

    const { readFile } = await import('node:fs/promises');
    const ts = await import('typescript');
    const source = await readFile(
        new URL('../../resources/js/website/priceFilter.ts', import.meta.url),
        'utf8',
    );
    const script = ts.transpileModule(source, {
        compilerOptions: {
            target: ts.ScriptTarget.ES2022,
            module: ts.ModuleKind.ESNext,
        },
    }).outputText;
    const browser = await chromium.launch({ headless: true });

    try {
        const context = await browser.newContext({ offline: true });
        const page = await context.newPage();
        await page.setContent(`<form data-filter-form><input type="date" name="starts_on" data-start-date value="2026-11-10" min="2026-11-02"><input type="date" name="ends_on" data-end-date value="2026-11-13" min="2026-11-13">
          <fieldset data-price-filter data-enabled="true" data-range-min="300.00" data-range-max="500.00" data-starts-on="2026-11-10" data-ends-on="2026-11-13" data-currency="THB" data-invalid-message="Invalid budget" data-choose-message="Choose dates" data-refresh-message="Refresh prices" data-empty-message="No prices">
          <div data-price-track><span class="price-slider-fill"></span><input type="range" data-price-thumb="min"><input type="range" data-price-thumb="max"></div>
          <input type="number" data-price-amount="min" name="price_min" value="200.50"><input type="number" data-price-amount="max" name="price_max" value="800.75"><input type="hidden" data-price-submit="min"><input type="hidden" data-price-submit="max"><p data-price-message></p></fieldset></form>
          <a href="https://rent.example.invalid/ru/scooters?price_min=200.50&price_max=800.75">Language</a>`);
        await page.addScriptTag({
            type: 'module',
            content: `${script}\nwindow.setupTestPriceFilters = setupPriceFilters;`,
        });
        await page.waitForFunction(
            () => typeof window.setupTestPriceFilters === 'function',
        );
        await page.evaluate(() => {
            window.setupTestPriceFilters('en');
            window.changeTestDates = (startValue, endValue) => {
                const start = document.querySelector('[data-start-date]');
                const end = document.querySelector('[data-end-date]');
                start.value = startValue;
                end.value = endValue;
                const minimum = new Date(`${startValue}T00:00:00Z`);
                minimum.setUTCDate(minimum.getUTCDate() + 3);
                end.min = Number.isNaN(minimum.getTime())
                    ? '2026-11-05'
                    : minimum.toISOString().slice(0, 10);
                // Same ordering as setupCalendar.updateInputs: both values first.
                start.dispatchEvent(new Event('input', { bubbles: true }));
                end.dispatchEvent(new Event('input', { bubbles: true }));
                end.dispatchEvent(new Event('change', { bubbles: true }));
            };
            window.testPriceState = () => ({
                bounds: Object.fromEntries(
                    [...new FormData(document.querySelector('form'))].filter(
                        ([key]) => key.startsWith('price_'),
                    ),
                ),
                amounts: [
                    ...document.querySelectorAll('[data-price-amount]'),
                ].map((input) => input.value),
                disabled: [
                    ...document.querySelectorAll('[data-price-amount]'),
                ].every((input) => input.disabled),
                message: document.querySelector('[data-price-message]')
                    .textContent,
            });
        });
        await page.evaluate(() => window.changeTestDates('2026-11-09', ''));
        assert.deepEqual(await page.evaluate(() => window.testPriceState()), {
            bounds: {},
            amounts: ['200.50', '800.75'],
            disabled: true,
            message: 'Refresh prices',
        });
        await page.evaluate(() =>
            window.changeTestDates('2026-11-09', '2026-11-13'),
        );
        assert.deepEqual(await page.evaluate(() => window.testPriceState()), {
            bounds: { price_min: '200.50', price_max: '800.75' },
            amounts: ['200.50', '800.75'],
            disabled: true,
            message: 'Refresh prices',
        });
        await page.evaluate(() => window.changeTestDates('', ''));
        assert.deepEqual(
            (await page.evaluate(() => window.testPriceState())).amounts,
            ['', ''],
        );
        await page.evaluate(() =>
            window.changeTestDates('2026-11-10', '2026-11-13'),
        );
        assert.deepEqual(
            (await page.evaluate(() => window.testPriceState())).bounds,
            {},
        );
        await page.evaluate(() => {
            document.querySelector('[data-price-amount="min"]').value =
                '200.50';
            document.querySelector('[data-price-amount="max"]').value =
                '800.75';
            window.changeTestDates('2026-11-10', '2026-11-11');
        });
        assert.deepEqual(
            (await page.evaluate(() => window.testPriceState())).amounts,
            ['', ''],
        );
    } finally {
        await browser.close();
    }
});
