import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig } from 'vite';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts', 'resources/css/website.css', 'resources/js/website/app.ts', 'resources/css/website-v2.css', 'resources/js/website/v2.ts'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
                // Optional admin fonts (Settings → Design & colors, see
                // resources/js/lib/adminFonts.ts). Not preloaded: a browser
                // downloads one only when an administrator picks it.
                // Panel text fonts.
                ...[
                    'Inter',
                    'Manrope',
                    'Montserrat',
                    'Rubik',
                    'Roboto',
                    'Open Sans',
                    'IBM Plex Sans',
                    'Fira Sans',
                    'Golos Text',
                    'Onest',
                    'Nunito',
                    'Ubuntu',
                ].map((family) =>
                    bunny(family, {
                        weights: [400, 500, 700],
                        subsets: ['latin', 'cyrillic'],
                        preload: false,
                    }),
                ),
                // Timeline-only fonts (the grid is always bold).
                ...[
                    'Exo 2',
                    'Oswald',
                    'Roboto Condensed',
                    'Play',
                    'JetBrains Mono',
                    'Fira Code',
                ].map((family) =>
                    bunny(family, {
                        weights: [700],
                        subsets: ['latin', 'cyrillic'],
                        preload: false,
                    }),
                ),
                bunny('Russo One', {
                    weights: [400],
                    subsets: ['latin', 'cyrillic'],
                    preload: false,
                }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        wayfinder({
            formVariants: true,
        }),
    ],
});
