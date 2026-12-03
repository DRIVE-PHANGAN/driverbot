import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const read = (path) =>
    readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('original page shells use real image assets while filters and prices remain semantic', () => {
    const home = read('resources/views/website/home.blade.php');
    const catalog = read('resources/views/website/catalog.blade.php');
    const layout = read('resources/views/website/layout.blade.php');
    const css = read('resources/css/original-shell.css');
    assert.match(home, /original-home-hero-optimized\.webp/);
    assert.match(catalog, /original-\{\{ \$catalog \}\}-hero\.webp/);
    assert.match(catalog, /data-filter-form/);
    assert.match(catalog, /website\.partials\.select/);
    assert.match(catalog, /website\.partials\.card/);
    assert.match(catalog, /getCollection\(\)->groupBy/);
    assert.match(css, /original-scooters-contact\.webp/);
    assert.match(css, /original-cars-contact\.webp/);
    assert.match(layout, /customer_auth.*enabled/);
    assert.match(layout, /website\.partials\.contacts/);
    assert.doesNotMatch(
        home + catalog + layout,
        /30\/16 Moo|141 reviews|href="#island-guide"/,
    );
    assert.match(
        read('resources/css/website.css'),
        /details\[open\] > summary \.chevron/,
    );
});

test('whole public canvas is centered and bounded without clipping interactive overlays', () => {
    const css = read('resources/css/website.css');
    const rule = css.match(/body\[data-website\]\s*\{([^}]+)\}/)?.[1];
    assert.ok(rule);
    assert.match(rule, /width:\s*100%/);
    assert.match(rule, /max-width:\s*1440px/);
    assert.match(rule, /margin-inline:\s*auto/);
    assert.doesNotMatch(rule, /overflow|clip|transform|contain:/);
});

test('source readability blur stays on decorative layers and categories retain a semantic source heading', () => {
    const css = read('resources/css/original-shell.css');

    for (const selector of ['home-hero', 'catalog-hero']) {
        const overlay = css.match(
            new RegExp(
                `body\\.source-page \\.${selector}::before\\s*\\{([^}]+)\\}`,
            ),
        )?.[1];
        assert.ok(overlay);
        assert.match(overlay, /filter:\s*blur\(70px\)/);
        assert.match(overlay, /opacity:\s*0\.5/);
        assert.match(overlay, /pointer-events:\s*none/);
        assert.doesNotMatch(overlay, /backdrop-filter/);
    }

    const categories = read(
        'resources/views/website/partials/catalog-categories.blade.php',
    );
    assert.match(categories, /<h2[^>]+id="catalog-categories-heading"/);
    assert.match(categories, /aria-labelledby="catalog-categories-heading"/);
    assert.match(css, /top:\s*451px/);
    assert.match(css, /margin-top:\s*30\.7377px/);
});
