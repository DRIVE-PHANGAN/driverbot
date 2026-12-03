import { createInertiaApp } from '@inertiajs/vue3';
import { ConfigProvider } from 'reka-ui';
import { defineComponent, h } from 'vue';
import { initializeTheme } from '@/composables/useAppearance';
import { initializeLocale } from '@/composables/useLocale';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';
const cspNonce = document.querySelector<HTMLScriptElement>(
    'script[data-page="app"]',
)?.nonce;

// Persistent, DOM-transparent provider: portals inherit the initial page CSP nonce.
const RekaConfigLayout = defineComponent({
    name: 'RekaConfigLayout',
    inheritAttrs: false,
    setup(_props, { slots }) {
        return () => h(ConfigProvider, { nonce: cspNonce }, slots);
    },
});

createInertiaApp({
    nonce: cspNonce,
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'Welcome':
                return RekaConfigLayout;
            case name.startsWith('auth/'):
                return [RekaConfigLayout, AuthLayout];
            case name.startsWith('settings/'):
                return [RekaConfigLayout, AppLayout, SettingsLayout];
            default:
                return [RekaConfigLayout, AppLayout];
        }
    },
    progress: {
        color: '#4B5563',
    },
});

initializeLocale();

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();
