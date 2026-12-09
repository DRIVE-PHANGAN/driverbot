import assert from 'node:assert/strict';
import test from 'node:test';
import {
    DEFAULT_THEME,
    normalizeTheme,
    themeCss,
    themeEffects,
    themeFontsUrl,
    themeVariables,
} from '../../resources/js/lib/websiteTheme.ts';

test('preview themes keep only safe, known values', () => {
    const theme = normalizeTheme({
        accent: '#ff5e3a',
        bg: 'red;}body{display:none',
        display: 'Comic Sans',
        body: 'Inter',
        radius: 99,
        h1: 10,
        extra: 'x',
    });

    assert.equal(theme.accent, '#FF5E3A');
    assert.equal(theme.bg, DEFAULT_THEME.bg);
    assert.equal(theme.display, 'Anton');
    assert.equal(theme.body, 'Inter');
    assert.equal(theme.radius, 36);
    assert.equal(theme.h1, 44);
    assert.equal('extra' in theme, false);
    assert.deepEqual(normalizeTheme(null), DEFAULT_THEME);
});

test('theme variables, fonts and CSS match the server output', () => {
    const theme = normalizeTheme({ display: 'Oswald', body: 'Rubik', h1: 80 });

    assert.equal(themeVariables(theme)['--tp-display-weight'], '700');
    assert.equal(
        themeFontsUrl(theme),
        'https://fonts.bunny.net/css?family=oswald:700|rubik:400,500,600,700,800&display=swap',
    );
    assert.equal(themeFontsUrl(DEFAULT_THEME), null);
    assert.match(themeCss(theme), /--tp-h1-size: 56px;/);
});

test('heading effects match the server output', () => {
    assert.deepEqual(themeEffects(DEFAULT_THEME), {
        attributes: { 'data-fx-scope': 'h1' },
        variables: {},
    });

    const effects = themeEffects(
        normalizeTheme({
            fxScope: 'all',
            fxStroke: 2,
            fxStrokeColor: '#112233',
            fxBevel: 2,
            fxShadow: 'soft',
            fxShadowStrength: 50,
            fxPlate: 'glass',
            fxSpacing: 5,
        }),
    );

    assert.deepEqual(effects.attributes, {
        'data-fx-scope': 'all',
        'data-fx-stroke': '',
        'data-fx-shadow': '',
        'data-fx-plate': 'glass',
        'data-fx-spacing': '',
    });
    assert.deepEqual(effects.variables, {
        '--tp-fx-stroke': '2px #112233',
        '--tp-fx-shadow':
            '-1px -1px 0 rgba(255,255,255,0.35),0 1px 0 #7A2E00,0 2px 0 #7A2E00,0 2px 14px rgba(0,0,0,0.65)',
        '--tp-fx-plate': 'rgba(10,14,24,0.6)',
        '--tp-fx-spacing': '0.05em',
    });
    assert.equal(normalizeTheme({ fxShadow: 'neon' }).fxShadow, 'auto');
});
