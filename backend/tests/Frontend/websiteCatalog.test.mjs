import assert from 'node:assert/strict';
import test from 'node:test';
import { readFile } from 'node:fs/promises';
import { calendarDateLabel } from '../../resources/js/website/domain.ts';

const read = (path) =>
    readFile(new URL(`../../${path}`, import.meta.url), 'utf8');
const [app, card, catalog, dates, css] = await Promise.all([
    read('resources/js/website/app.ts'),
    read('resources/views/website/partials/card.blade.php'),
    read('resources/views/website/catalog.blade.php'),
    read('resources/views/website/partials/dates.blade.php'),
    read('resources/css/website.css'),
]);

test('busy cards cannot expose price previews or stale period quotes', () => {
    assert.match(card, /\$availabilityStatus === 'unavailable' \? null/);
    assert.match(card, /\$hasPreview = \$availabilityStatus === 'not_checked'/);
    assert.match(card, /catalog_price_average/);
    assert.match(card, /catalog_unavailable/);
    assert.match(dates, /minimumRentalDays = max\(1, \(int\)/);
    assert.match(dates, /\$dateMinimumDays \?\? \$vehicle\['minimum_days'\]/);
    assert.match(dates, /CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS/);
});

test('global and detail calendars retain lazy date popovers and retry state without per-card widgets', () => {
    assert.match(app, /closest<HTMLElement>\('\[data-calendar-scope\]'/);
    assert.match(app, /!initialized\s*&&\s*\(!popup \|\| !popup.hidden\)\s*&&\s*\(!disclosure \|\| disclosure.open\)/);
    assert.match(app, /addEventListener\('calendar:open', initialize\)/);
    assert.match(app, /addEventListener\('toggle', initialize\)/);
    assert.match(app, /retry.hidden = false/);
    assert.match(app, /currentRequest !== request/);
    assert.match(dates, /\$datePrefix.*starts-on/);
    assert.doesNotMatch(card, /data-card-calendar|data-calendar-details-link/);
});

test('catalog uses real category and engine options and labels unapplied changes', () => {
    assert.match(catalog, /@foreach\(\$categoryOptions as \$categoryOption\)/);
    assert.match(catalog, /\$filterOptions\['engine_cc'\]/);
    assert.match(catalog, /data-catalog-pending/);
    assert.match(app, /notice.hidden = snapshot\(\) === applied/);
    assert.match(app, /start.required = needsDates/);
    assert.match(catalog, /availability_counts/);
    assert.match(catalog, /partials.client-messages/);
});

test('Escape closes an inner select without closing its advanced-filters disclosure', () => {
    const selects = app.slice(
        app.indexOf('function setupSelects()'),
        app.indexOf('function setupDates()'),
    );
    assert.match(
        selects,
        /if \(event.key === 'Escape'\)\s*\{\s*event.preventDefault\(\);\s*event.stopPropagation\(\);\s*close\(true\)/,
    );
});

test('catalog source cards have no added status, context or expanded calendar chrome', () => {
    assert.doesNotMatch(catalog, /busy_visible_hint/);
    assert.doesNotMatch(catalog, /availability_dates_hint|catalog_dates_hint/);
    assert.match(catalog, /catalog_unchecked/);
    assert.doesNotMatch(card, /card-availability|card-context|card-calendar|card-instance-name|price-scope/);
    assert.match(card, /preview-rates/);
    assert.match(card, /\$cardQuote\['final_total'\]/);
});

test('original catalogue face geometry and compact pricing remain scoped to source cards', () => {
    assert.match(
        css,
        /\.vehicle-grid-scooters \.source-catalog-card \.vehicle-visual\s*\{[\s\S]*?display: grid/,
    );
    assert.match(css, /grid-template-columns: 42% minmax\(0, 1fr\)/);
    assert.match(css, /max-width: 430px/);
    assert.match(css, /min-height: 302\.75px/);
    assert.match(card, /card-details-chevron/);
});

test('standalone calendar labeling remains explicit and is not duplicated inside catalogue cards', async () => {
    const calendar = await read(
        'resources/views/website/partials/calendar.blade.php',
    );
    assert.doesNotMatch(card, /partials.calendar|calendarShowHeading|calendarLabelledBy/);
    assert.match(calendar, /@if\(\$calendarShowHeading \?\? true\)<h2/);
    assert.match(calendar, /aria-labelledby="\{\{ \$calendarLabelledBy \?\?/);
    assert.match(calendar, /calendar_hint/);
});

test('calendar display dates are localized without changing date-only values or timezone boundaries', () => {
    assert.match(calendarDateLabel('2026-11-10', 'en'), /Nov/);
    assert.match(calendarDateLabel('2026-11-10', 'ru'), /нояб/);
    assert.match(calendarDateLabel('2026-11-10', 'uk'), /лист/);
    assert.match(calendarDateLabel('2026-01-01', 'en'), /2026/);
    assert.doesNotMatch(calendarDateLabel('2026-01-01', 'en'), /2025/);
    assert.equal(calendarDateLabel('', 'en'), '');
    assert.equal(calendarDateLabel('2026-02-30', 'en'), '2026-02-30');
});

test('catalog date pairs use text-relative reflow and results can wrap without hiding labels', () => {
    assert.match(
        css,
        /\.catalog-content \.section-heading\s*\{\s*flex-wrap: wrap/,
    );
    assert.match(css, /repeat\(auto-fit, minmax\(min\(100%, 9em\), 1fr\)\)/);
    assert.doesNotMatch(
        card,
        /\['count' => \$pricePreview\['day'\]\['total_days'\]\]\) \}\}\.<\/p>/,
    );
});
