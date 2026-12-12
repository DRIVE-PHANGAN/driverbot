// Shared by the admin "Website design" page and the public v2 site (live preview).
// The server (App\Domain\Website\WebsiteTheme) applies the same rules to saved themes.

export type WebsiteTheme = {
    bg: string;
    band: string;
    card: string;
    text: string;
    soft: string;
    muted: string;
    accent: string;
    accentHi: string;
    onAccent: string;
    display: string;
    body: string;
    radius: number;
    h1: number;
    fxScope: string;
    fxStroke: number;
    fxStrokeColor: string;
    fxShadow: string;
    fxShadowColor: string;
    fxShadowStrength: number;
    fxBevel: number;
    fxBevelColor: string;
    fxPlate: string;
    fxPlateColor: string;
    fxPlateOpacity: number;
    fxSpacing: number;
    cardBorder: string;
    cardBorderColor: string;
    cardStripOpacity: number;
    cardStripBlur: number;
    cardBoxOpacity: number;
    cardChipOpacity: number;
};

export type WebsiteThemeColor =
    | 'bg'
    | 'band'
    | 'card'
    | 'text'
    | 'soft'
    | 'muted'
    | 'accent'
    | 'accentHi'
    | 'onAccent';

export const FX_COLORS = [
    'fxStrokeColor',
    'fxShadowColor',
    'fxBevelColor',
    'fxPlateColor',
    'cardBorderColor',
] as const;

export const FX_CHOICES = {
    fxScope: ['h1', 'all'],
    fxShadow: ['auto', 'none', 'soft', 'hard', 'long', 'glow'],
    fxPlate: ['none', 'solid', 'glass'],
    cardBorder: ['auto', 'accent', 'line', 'custom', 'none'],
} as const;

type NumberKey =
    | 'radius'
    | 'h1'
    | 'fxStroke'
    | 'fxShadowStrength'
    | 'fxBevel'
    | 'fxPlateOpacity'
    | 'fxSpacing'
    | 'cardStripOpacity'
    | 'cardStripBlur'
    | 'cardBoxOpacity'
    | 'cardChipOpacity';

export const RANGES: Record<NumberKey, readonly [number, number]> = {
    radius: [0, 36],
    h1: [44, 104],
    fxStroke: [0, 6],
    fxShadowStrength: [0, 100],
    fxBevel: [0, 10],
    fxPlateOpacity: [0, 100],
    fxSpacing: [-4, 20],
    cardStripOpacity: [0, 95],
    cardStripBlur: [0, 20],
    cardBoxOpacity: [0, 95],
    cardChipOpacity: [0, 40],
};

export const THEME_COLORS: Record<WebsiteThemeColor, string> = {
    bg: '--tp-bg',
    band: '--tp-band',
    card: '--tp-card',
    text: '--tp-text',
    soft: '--tp-soft',
    muted: '--tp-muted',
    accent: '--tp-orange',
    accentHi: '--tp-orange-hi',
    onAccent: '--tp-on-accent',
};

export const DISPLAY_FONTS: Record<string, number> = {
    Anton: 400,
    Oswald: 700,
    'Russo One': 400,
    Unbounded: 800,
    Montserrat: 800,
    Rubik: 800,
    'Playfair Display': 800,
    Manrope: 800,
};

export const BODY_FONTS = [
    'Manrope',
    'Inter',
    'Montserrat',
    'Rubik',
    'Nunito Sans',
    'Golos Text',
    'Onest',
    'Roboto',
];

export const RADIUS_RANGE = RANGES.radius;
export const H1_RANGE = RANGES.h1;

export const DEFAULT_THEME: WebsiteTheme = {
    bg: '#0A0E18',
    band: '#0D1220',
    card: '#121828',
    text: '#F4F1EA',
    soft: '#D9DCE6',
    muted: '#A9B0C2',
    accent: '#FF7A1A',
    accentHi: '#FF9440',
    onAccent: '#1A0C00',
    display: 'Anton',
    body: 'Manrope',
    radius: 20,
    h1: 76,
    fxScope: 'h1',
    fxStroke: 0,
    fxStrokeColor: '#0A0E18',
    fxShadow: 'auto',
    fxShadowColor: '#000000',
    fxShadowStrength: 60,
    fxBevel: 0,
    fxBevelColor: '#7A2E00',
    fxPlate: 'none',
    fxPlateColor: '#0A0E18',
    fxPlateOpacity: 60,
    fxSpacing: 0,
    cardBorder: 'auto',
    cardBorderColor: '#FF7A1A',
    cardStripOpacity: 45,
    cardStripBlur: 8,
    cardBoxOpacity: 35,
    cardChipOpacity: 8,
};

const HEX = /^#[0-9a-fA-F]{6}$/;

export function normalizeTheme(value: unknown): WebsiteTheme {
    const theme = { ...DEFAULT_THEME };

    if (!value || typeof value !== 'object') {
        return theme;
    }

    const input = value as Record<string, unknown>;

    for (const key of [
        ...(Object.keys(THEME_COLORS) as WebsiteThemeColor[]),
        ...FX_COLORS,
    ]) {
        const color = input[key];

        if (typeof color === 'string' && HEX.test(color)) {
            theme[key] = color.toUpperCase();
        }
    }

    if (typeof input.display === 'string' && input.display in DISPLAY_FONTS) {
        theme.display = input.display;
    }

    if (typeof input.body === 'string' && BODY_FONTS.includes(input.body)) {
        theme.body = input.body;
    }

    for (const [key, choices] of Object.entries(FX_CHOICES) as [
        keyof typeof FX_CHOICES,
        readonly string[],
    ][]) {
        const choice = input[key];

        if (typeof choice === 'string' && choices.includes(choice)) {
            theme[key] = choice;
        }
    }

    for (const [key, range] of Object.entries(RANGES) as [
        NumberKey,
        readonly [number, number],
    ][]) {
        if (Number.isInteger(input[key])) {
            theme[key] = clamp(input[key] as number, range);
        }
    }

    return theme;
}

function clamp(value: number, [min, max]: readonly [number, number]): number {
    return Math.max(min, Math.min(max, value));
}

/** CSS custom properties for a theme (desktop heading size). */
export function themeVariables(theme: WebsiteTheme): Record<string, string> {
    const vars: Record<string, string> = {};

    for (const [key, variable] of Object.entries(THEME_COLORS)) {
        vars[variable] = theme[key as WebsiteThemeColor];
    }

    vars['--tp-font-display'] = `'${theme.display}'`;
    vars['--tp-display-weight'] = String(DISPLAY_FONTS[theme.display]);
    vars['--tp-font-body'] = `'${theme.body}'`;
    vars['--tp-display'] =
        `'${theme.display}','Noto Sans Thai',Impact,sans-serif`;
    vars['--tp-sans'] = `'${theme.body}','Noto Sans Thai',system-ui,sans-serif`;
    vars['--tp-radius'] = `${theme.radius}px`;
    vars['--tp-h1-size'] = `${theme.h1}px`;
    Object.assign(vars, themeEffects(theme).variables, themeCards(theme));

    return vars;
}

function rgba(hex: string, percent: number): string {
    const [red, green, blue] = [1, 3, 5].map((index) =>
        parseInt(hex.slice(index, index + 2), 16),
    );

    return `rgba(${red},${green},${blue},${percent / 100})`;
}

/**
 * Heading effects: <html> attributes that switch each effect on and the CSS
 * variables that hold its look. Mirrors WebsiteTheme::effects() on the server.
 */
export function themeEffects(theme: WebsiteTheme): {
    attributes: Record<string, string>;
    variables: Record<string, string>;
} {
    const attributes: Record<string, string> = {
        'data-fx-scope': theme.fxScope,
    };
    const variables: Record<string, string> = {};

    if (theme.fxStroke > 0) {
        attributes['data-fx-stroke'] = '';
        variables['--tp-fx-stroke'] =
            `${theme.fxStroke}px ${theme.fxStrokeColor}`;
    }

    const shadows: string[] = [];

    if (theme.fxBevel > 0) {
        shadows.push('-1px -1px 0 rgba(255,255,255,0.35)');

        for (let i = 1; i <= theme.fxBevel; i++) {
            shadows.push(`0 ${i}px 0 ${theme.fxBevelColor}`);
        }
    }

    const color = theme.fxShadowColor;
    const strength = theme.fxShadowStrength;

    if (theme.fxShadow === 'auto' && theme.fxBevel > 0) {
        shadows.push('0 2px 12px rgba(0,0,0,0.6)');
    } else if (theme.fxShadow === 'soft') {
        shadows.push(
            `0 2px ${4 + Math.round(strength * 0.2)}px ${rgba(color, 35 + Math.round(strength * 0.6))}`,
        );
    } else if (theme.fxShadow === 'hard') {
        const offset = 1 + Math.round(strength / 20);
        shadows.push(`${offset}px ${offset}px 0 ${color}`);
    } else if (theme.fxShadow === 'long') {
        const steps = 2 + Math.round(strength / 10);

        for (let i = 1; i <= steps; i++) {
            shadows.push(`${i}px ${i}px 0 ${color}`);
        }
    } else if (theme.fxShadow === 'glow') {
        shadows.push(`0 0 ${6 + Math.round(strength * 0.3)}px ${color}`);
        shadows.push(`0 0 ${2 + Math.round(strength * 0.1)}px ${color}`);
    }

    if (shadows.length > 0 || theme.fxShadow === 'none') {
        attributes['data-fx-shadow'] = '';
        variables['--tp-fx-shadow'] =
            shadows.length > 0 ? shadows.join(',') : 'none';
    }

    if (theme.fxPlate !== 'none') {
        attributes['data-fx-plate'] = theme.fxPlate;
        variables['--tp-fx-plate'] = rgba(
            theme.fxPlateColor,
            theme.fxPlateOpacity,
        );
    }

    if (theme.fxSpacing !== 0) {
        attributes['data-fx-spacing'] = '';
        variables['--tp-fx-spacing'] = `${theme.fxSpacing / 100}em`;
    }

    return { attributes, variables };
}

/**
 * Vehicle card look, read by website.css and website-v2.css. The defaults give
 * the original hard-coded look. Mirrors WebsiteTheme::cards() on the server.
 */
export function themeCards(theme: WebsiteTheme): Record<string, string> {
    const borders: Record<string, [string, string]> = {
        accent: ['var(--tp-orange)', 'var(--tp-orange)'],
        line: ['var(--tp-line)', 'var(--tp-line)'],
        custom: [theme.cardBorderColor, theme.cardBorderColor],
        none: ['transparent', 'transparent'],
    };
    const [scooter, car] = borders[theme.cardBorder] ?? [
        'var(--tp-line)',
        'var(--tp-orange)',
    ];

    return {
        '--tp-card-border-scooter': scooter,
        '--tp-card-border-car': car,
        '--tp-card-strip': rgba('#060709', theme.cardStripOpacity),
        '--tp-card-strip-blur': `${theme.cardStripBlur}px`,
        '--tp-card-box': rgba('#14161A', theme.cardBoxOpacity),
        '--tp-card-chip': rgba('#FFFFFF', theme.cardChipOpacity),
    };
}

/** The same CSS the server prints into the page, for "Copy CSS". */
export function themeCss(theme: WebsiteTheme): string {
    const body = Object.entries(themeVariables(theme))
        .map(([name, value]) => `    ${name}: ${value};`)
        .join('\n');
    const mobile = Math.round(theme.h1 * 0.7);
    const attributes = Object.entries(themeEffects(theme).attributes)
        .map(([name, value]) => (value === '' ? name : `${name}="${value}"`))
        .join(' ');

    return `/* <html ${attributes}> */\n:root,\n.v2-tp {\n${body}\n}\n@media (max-width: 760px) {\n    :root,\n    .v2-tp {\n        --tp-h1-size: ${mobile}px;\n    }\n}\n`;
}

const slug = (font: string) => font.toLowerCase().replace(/ /g, '-');

/** Bunny Fonts stylesheet for fonts the site does not load by itself. */
export function themeFontsUrl(theme: WebsiteTheme): string | null {
    const families = new Set<string>();

    if (theme.display !== 'Anton') {
        families.add(`${slug(theme.display)}:${DISPLAY_FONTS[theme.display]}`);
    }

    if (theme.body !== 'Manrope') {
        families.add(`${slug(theme.body)}:400,500,600,700,800`);
    }

    return families.size === 0
        ? null
        : `https://fonts.bunny.net/css?family=${[...families].join('|')}&display=swap`;
}

export const PREVIEW_MESSAGE = 'drive-phangan:website-theme';
