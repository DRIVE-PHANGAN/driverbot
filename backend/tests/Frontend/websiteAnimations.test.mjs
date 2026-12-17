import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) =>
    readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('scroll reveal hides nothing until the script has run, and never with reduced motion', () => {
    const css = read('resources/css/website-v2.css');
    const script = read('resources/js/website/v2.ts');
    const hiding = [...css.matchAll(/([^{}]*)\{[^{}]*opacity:\s*0;/g)]
        .map((match) => match[1].trim())
        .filter((selector) => selector.includes('data-v2-reveal'));

    assert.ok(hiding.length > 0, 'the reveal has a hidden state');

    for (const selector of hiding) {
        // .v2-reveal is put on <html> by v2.ts only: without JavaScript the page stays visible.
        assert.match(selector, /html\[data-anim-reveal\]\.v2-reveal /);
    }

    const setup = script.slice(
        script.indexOf('function setupScrollReveal'),
        script.indexOf('function setupCardTilt'),
    );
    assert.match(setup, /reducedMotion\.matches/);
    assert.ok(
        setup.indexOf('reducedMotion.matches') <
            setup.indexOf("classList.add('v2-reveal')"),
        'reduced motion returns before anything is hidden',
    );
});

test('the card tilt needs a mouse and the moving parts stop for reduced motion', () => {
    const css = read('resources/css/website-v2.css');
    const script = read('resources/js/website/v2.ts');
    const tilt = script.slice(
        script.indexOf('function setupCardTilt'),
        script.indexOf('function setupMobileBar'),
    );

    assert.match(tilt, /\(hover: hover\) and \(pointer: fine\)/);
    assert.match(tilt, /pointerType === 'mouse'/);
    assert.match(tilt, /!reducedMotion\.matches/);

    const reduced = css.slice(
        css.lastIndexOf('@media (prefers-reduced-motion'),
    );

    for (const part of [
        '.v2-hero-img',
        '.v2-hero .v2-w',
        '.v2-mbar',
        '.v2-tilt',
    ]) {
        assert.ok(reduced.includes(part), `${part} stops for reduced motion`);
    }
});

test('the live preview clears animation switches before applying a theme', () => {
    const script = read('resources/js/website/v2.ts');

    assert.match(script, /name\.startsWith\('data-anim-'\)/);
});
