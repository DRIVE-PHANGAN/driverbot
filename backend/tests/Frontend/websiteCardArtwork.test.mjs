import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

// Phone scooter cards are shrunk with CSS `zoom`; iOS Safari shrinks container
// units (cqw) inside them a second time, so the artwork stopped short of the
// card's right edge. The artwork must be sized in card percentages instead.
const css = (
    await readFile(
        new URL('../../resources/css/website.css', import.meta.url),
        'utf8',
    )
).replace(/\/\*[\s\S]*?\*\//g, '');

function rules(selector) {
    const found = [];
    const pattern = /([^{}]+)\{([^{}]*)\}/g;

    for (const [, selectors, body] of css.matchAll(pattern)) {
        if (selectors.split(',').some((item) => item.trim() === selector)) {
            found.push(body);
        }
    }

    return found;
}

test('scooter card artwork is sized without container units', () => {
    const bodies = rules(
        '.vehicle-grid-scooters .source-catalog-card .website-cover-artwork',
    );
    assert.ok(bodies.length >= 1);

    for (const body of bodies) {
        assert.doesNotMatch(body, /cq[whib]/);
    }

    const base = bodies.join('\n');
    assert.match(base, /width:\s*111\.86%/);
    assert.match(base, /left:\s*-1\.63%/);
    assert.match(base, /margin-top:\s*-17\.44%/);
    assert.match(base, /aspect-ratio:\s*111\.86 \/ 71\.4/);
});
