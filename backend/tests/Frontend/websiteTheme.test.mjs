import assert from 'node:assert/strict';
import test from 'node:test';
import {
    DEFAULT_THEME,
    normalizeTheme,
    themeCss,
    themeCards,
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
    assert.equal(theme.radius, 48);
    assert.equal(theme.h1, 32);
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
    // Card hover is on by default; the heading effects themselves are not.
    assert.deepEqual(themeEffects(normalizeTheme({ cardHover: 'none' })), {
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
            cardHover: 'none',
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

test('vehicle card settings match the server output and default to the original look', () => {
    assert.deepEqual(themeCards(DEFAULT_THEME), {
        '--tp-card-border-scooter': 'var(--tp-line)',
        '--tp-card-border-car': 'var(--tp-orange)',
        '--tp-card-strip': 'rgba(6,7,9,0.45)',
        '--tp-card-strip-blur': '8px',
        '--tp-card-box': 'rgba(20,22,26,0.35)',
        '--tp-card-chip': 'rgba(255,255,255,0.08)',
        '--tp-card-img-scale': '1',
        '--tp-card-img-height': '1',
        '--tp-card-title-scale': '1',
        '--tp-card-img-x': '0%',
        '--tp-card-img-fill': '1',
    });

    const custom = normalizeTheme({
        cardBorder: 'custom',
        cardBorderColor: '#00ff88',
        cardStripOpacity: 70,
        cardStripBlur: 0,
        cardBoxOpacity: 99,
        cardChipOpacity: 20,
        cardImageSize: 125,
        cardImageHeight: 160,
        cardTitleSize: 90,
        cardImageX: -12,
        cardTitleFx: 'on',
    });

    assert.deepEqual(themeCards(custom), {
        '--tp-card-border-scooter': '#00FF88',
        '--tp-card-border-car': '#00FF88',
        '--tp-card-strip': 'rgba(6,7,9,0.7)',
        '--tp-card-strip-blur': '0px',
        '--tp-card-box': 'rgba(20,22,26,0.99)',
        '--tp-card-chip': 'rgba(255,255,255,0.2)',
        '--tp-card-img-scale': '1.25',
        '--tp-card-img-height': '1.6',
        '--tp-card-title-scale': '0.9',
        '--tp-card-img-x': '-12%',
        '--tp-card-img-fill': '1.24',
    });
    // Bevel and shadow match WebsiteTheme::effects() on the server (see WebsiteThemeTest).
    const panels = themeEffects(
        normalizeTheme({ cardBevel: 4, panelShadow: 50 }),
    );
    assert.equal(panels.attributes['data-panel-fx'], '');
    assert.equal(
        panels.variables['--tp-panel-bevel'],
        'inset 0 4px 6px rgba(255,255,255,0.09), inset 0 -4px 6px rgba(0,0,0,0.31)',
    );
    assert.equal(
        panels.variables['--tp-panel-shadow'],
        '0 25px 50px rgba(0,0,0,0.5)',
    );
    assert.equal(
        themeEffects(DEFAULT_THEME).attributes['data-panel-fx'],
        undefined,
    );
    // Card hover matches WebsiteTheme::effects() on the server.
    const hover = themeEffects(
        normalizeTheme({ cardHover: 'shine', cardHoverStrength: 100 }),
    );
    assert.equal(hover.attributes['data-card-hover'], 'shine');
    assert.equal(hover.variables['--tp-hover-bright'], '1.4');
    assert.equal(hover.variables['--tp-hover-contrast'], '1.2');
    assert.equal(
        themeEffects(normalizeTheme({ cardHover: 'none' })).attributes[
            'data-card-hover'
        ],
        undefined,
    );
    // Card titles take the heading effects only when switched on.
    assert.equal(themeEffects(custom).attributes['data-fx-cards'], '');
    assert.equal(
        themeEffects(DEFAULT_THEME).attributes['data-fx-cards'],
        undefined,
    );
    assert.equal(themeVariables(custom)['--tp-card-strip'], 'rgba(6,7,9,0.7)');
    assert.equal(normalizeTheme({ cardBorder: 'red' }).cardBorder, 'auto');
    assert.equal(
        themeCards(normalizeTheme({ cardBorder: 'none' }))[
            '--tp-card-border-car'
        ],
        'transparent',
    );
});
