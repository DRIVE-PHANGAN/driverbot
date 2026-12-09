import assert from 'node:assert/strict';
import test from 'node:test';
import {
    DEFAULT_THEME,
    normalizeTheme,
    themeCss,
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
