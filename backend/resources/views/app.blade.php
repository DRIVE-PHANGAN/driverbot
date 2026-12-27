<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark' || ($adminStyle ?? 'classic') !== 'classic']) @if (($adminStyle ?? 'classic') !== 'classic') data-admin-style="{{ $adminStyle }}" @endif>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script nonce="{{ Vite::cspNonce() }}">
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }

                // Personal admin fonts (resources/js/lib/adminFonts.ts), before the first paint.
                try {
                    const root = document.documentElement;
                    const safe = /^[A-Za-z0-9 ]{2,40}$/;
                    const panel = localStorage.getItem('admin_font');
                    const panelFamily = localStorage.getItem('admin_font_family');
                    const timeline = localStorage.getItem('admin_timeline_font');
                    const timelineFamily = localStorage.getItem('admin_timeline_font_family');

                    if (panel && panel !== 'default' && /^[a-z0-9-]{2,30}$/.test(panel) && panelFamily && safe.test(panelFamily)) {
                        root.dataset.adminFont = panel;
                        root.style.setProperty('--admin-panel-font', "'" + panelFamily + "'");
                    }

                    if (timeline && timeline !== 'default' && timelineFamily && safe.test(timelineFamily)) {
                        root.style.setProperty('--admin-timeline-font', "'" + timelineFamily + "'");
                    }
                } catch (error) {
                    // Storage can be unavailable (private mode); the default fonts stay.
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style nonce="{{ Vite::cspNonce() }}">
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }

            html[data-admin-style='midnight'] { background-color: #060918; }
            html[data-admin-style='silver'] { background-color: #151922; }
            html[data-admin-style='obsidian'] { background-color: #0b0b0b; }
            html[data-admin-style='fin-neon'] { background-color: #070b1f; }
            html[data-admin-style='fin-graphite'] { background-color: #0a0a0b; }
            html[data-admin-style='fin-silver'] { background-color: #1b2030; }

            /* Date buttons remain interactive; their add markers are decorative. */
            .timeline-day > [data-partial-day-select],
            .timeline-day > .timeline-cell-add {
                display: none;
            }
        </style>

        <link rel="icon" href="/favicon.svg" type="image/svg+xml">

        {{-- Installable web app (iPhone "Add to Home Screen" / Android install) --}}
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="DP Admin">
        <meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
        <meta name="theme-color" content="#0a0a0a" media="(prefers-color-scheme: dark)">

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <script nonce="{{ Vite::cspNonce() }}" data-page="app" type="application/json">{!! json_encode($page, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
        <div id="app"></div>
    </body>
</html>
