// Fonts of the admin panel, a personal choice saved in this browser.
// "default" keeps the original fonts: Instrument Sans for the panel and
// Rajdhani for the timeline grid. The font files are self-hosted by the Vite
// font plugin (vite.config.ts lists the same families) and only download when
// a font is chosen.
// The inline script in resources/views/app.blade.php applies the saved
// choice before the page paints, from the same localStorage keys.

type FontOption = {
    value: string;
    label: string;
    family: string;
    // Latin only: Cyrillic text falls back to a system font.
    latinOnly?: boolean;
};

export const ADMIN_FONTS = [
    {
        value: 'default',
        label: 'Instrument Sans',
        family: 'Instrument Sans',
        latinOnly: true,
    },
    { value: 'inter', label: 'Inter', family: 'Inter' },
    { value: 'manrope', label: 'Manrope', family: 'Manrope' },
    { value: 'montserrat', label: 'Montserrat', family: 'Montserrat' },
    { value: 'rubik', label: 'Rubik', family: 'Rubik' },
    { value: 'roboto', label: 'Roboto', family: 'Roboto' },
    { value: 'open-sans', label: 'Open Sans', family: 'Open Sans' },
    { value: 'ibm-plex', label: 'IBM Plex Sans', family: 'IBM Plex Sans' },
    { value: 'fira', label: 'Fira Sans', family: 'Fira Sans' },
    { value: 'golos', label: 'Golos Text', family: 'Golos Text' },
    { value: 'onest', label: 'Onest', family: 'Onest' },
    { value: 'nunito', label: 'Nunito', family: 'Nunito' },
    { value: 'ubuntu', label: 'Ubuntu', family: 'Ubuntu' },
] as const satisfies readonly FontOption[];

export const TIMELINE_FONTS = [
    {
        value: 'default',
        label: 'Rajdhani',
        family: 'Rajdhani',
        latinOnly: true,
    },
    { value: 'exo2', label: 'Exo 2', family: 'Exo 2' },
    { value: 'oswald', label: 'Oswald', family: 'Oswald' },
    {
        value: 'roboto-condensed',
        label: 'Roboto Condensed',
        family: 'Roboto Condensed',
    },
    { value: 'russo', label: 'Russo One', family: 'Russo One' },
    { value: 'play', label: 'Play', family: 'Play' },
    { value: 'inter', label: 'Inter', family: 'Inter' },
    { value: 'manrope', label: 'Manrope', family: 'Manrope' },
    { value: 'montserrat', label: 'Montserrat', family: 'Montserrat' },
    { value: 'golos', label: 'Golos Text', family: 'Golos Text' },
    { value: 'ubuntu', label: 'Ubuntu', family: 'Ubuntu' },
    { value: 'jetbrains', label: 'JetBrains Mono', family: 'JetBrains Mono' },
    { value: 'fira-code', label: 'Fira Code', family: 'Fira Code' },
] as const satisfies readonly FontOption[];

export type AdminFont = (typeof ADMIN_FONTS)[number]['value'];
export type TimelineFont = (typeof TIMELINE_FONTS)[number]['value'];
export type AdminFonts = { panel: AdminFont; timeline: TimelineFont };

const PANEL_KEY = 'admin_font';
const TIMELINE_KEY = 'admin_timeline_font';
// The family names, so the inline script needs no copy of these lists.
const PANEL_FAMILY_KEY = 'admin_font_family';
const TIMELINE_FAMILY_KEY = 'admin_timeline_font_family';

function pick<T extends FontOption>(
    value: string | null,
    options: readonly T[],
): T {
    return options.find((option) => option.value === value) ?? options[0];
}

export function readAdminFonts(): AdminFonts {
    if (typeof window === 'undefined') {
        return { panel: 'default', timeline: 'default' };
    }

    return {
        panel: pick(localStorage.getItem(PANEL_KEY), ADMIN_FONTS).value,
        timeline: pick(localStorage.getItem(TIMELINE_KEY), TIMELINE_FONTS)
            .value,
    };
}

export function applyAdminFonts(fonts: AdminFonts): void {
    if (typeof document === 'undefined') {
        return;
    }

    const root = document.documentElement;
    const panel = pick(fonts.panel, ADMIN_FONTS);
    const timeline = pick(fonts.timeline, TIMELINE_FONTS);

    if (panel.value === 'default') {
        delete root.dataset.adminFont;
        root.style.removeProperty('--admin-panel-font');
    } else {
        root.dataset.adminFont = panel.value;
        root.style.setProperty('--admin-panel-font', `'${panel.family}'`);
    }

    if (timeline.value === 'default') {
        root.style.removeProperty('--admin-timeline-font');
    } else {
        root.style.setProperty('--admin-timeline-font', `'${timeline.family}'`);
    }
}

export function storeAdminFonts(fonts: AdminFonts): void {
    if (typeof window === 'undefined') {
        return;
    }

    const panel = pick(fonts.panel, ADMIN_FONTS);
    const timeline = pick(fonts.timeline, TIMELINE_FONTS);

    localStorage.setItem(PANEL_KEY, panel.value);
    localStorage.setItem(TIMELINE_KEY, timeline.value);
    localStorage.setItem(PANEL_FAMILY_KEY, panel.family);
    localStorage.setItem(TIMELINE_FAMILY_KEY, timeline.family);
    applyAdminFonts(fonts);
}
