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
};

export type WebsiteThemeColor = Exclude<
    keyof WebsiteTheme,
    'display' | 'body' | 'radius' | 'h1'
>;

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

export const RADIUS_RANGE = [0, 36] as const;
export const H1_RANGE = [44, 104] as const;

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
};

const HEX = /^#[0-9a-fA-F]{6}$/;

export function normalizeTheme(value: unknown): WebsiteTheme {
    const theme = { ...DEFAULT_THEME };

    if (!value || typeof value !== 'object') {
        return theme;
    }

    const input = value as Record<string, unknown>;

    for (const key of Object.keys(THEME_COLORS) as WebsiteThemeColor[]) {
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

    if (Number.isInteger(input.radius)) {
        theme.radius = clamp(input.radius as number, RADIUS_RANGE);
    }

    if (Number.isInteger(input.h1)) {
        theme.h1 = clamp(input.h1 as number, H1_RANGE);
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

    return vars;
}

/** The same CSS the server prints into the page, for "Copy CSS". */
export function themeCss(theme: WebsiteTheme): string {
    const body = Object.entries(themeVariables(theme))
        .map(([name, value]) => `    ${name}: ${value};`)
        .join('\n');
    const mobile = Math.round(theme.h1 * 0.7);

    return `:root,\n.v2-tp {\n${body}\n}\n@media (max-width: 760px) {\n    :root,\n    .v2-tp {\n        --tp-h1-size: ${mobile}px;\n    }\n}\n`;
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
