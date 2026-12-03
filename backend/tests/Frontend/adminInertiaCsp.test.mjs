import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import { resolve } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { runInNewContext } from 'node:vm';

// The production bootstrap is executed with its layout/theme imports doubled.
// Actual installed Inertia Vue/core execute the nonce configuration and progress
// stylesheet injection. This proves the wiring; CSP enforcement remains a real
// staged-browser check, not a simulated policy assertion.
const backend = process.env.C06_REVIEW_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_REVIEW_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);
const appFile = process.env.C06_ADMIN_APP_SOURCE
    ? pathToFileURL(resolve(process.env.C06_ADMIN_APP_SOURCE))
    : new URL('resources/js/app.ts', backend);
const appSource = await readFile(appFile, 'utf8');
const { createInertiaApp } = await import(
    new URL('node_modules/@inertiajs/vue3/dist/index.js', backend)
);
const { defineComponent, h } = await import(
    new URL('node_modules/vue/dist/vue.runtime.esm-bundler.js', backend)
);
const { ConfigProvider } = await import(
    new URL('node_modules/reka-ui/dist/index.js', backend)
);
const { router } = await import(
    new URL('node_modules/@inertiajs/core/dist/index.js', backend)
);
const code = stripTypeScriptTypes(
    appSource
        .replace(/^import .*;\r?\n/gm, '')
        .replace('import.meta.env.VITE_APP_NAME', '"Synthetic QA"'),
);

async function boot(nonce, attribute = '') {
    const globals = new Map(
        ['window', 'document', 'HTMLElement'].map((name) => [
            name,
            Object.getOwnPropertyDescriptor(globalThis, name),
        ]),
    );
    const originalDecryptHistory = router.decryptHistory;
    const styles = [];
    const initialized = [];
    const script = nonce === null
        ? null
        : { nonce, getAttribute: () => attribute };
    class Element {
        nonce = '';
        setAttribute() {}
    }
    const document = {
        querySelector(selector) {
            assert.equal(selector, 'script[data-page="app"]');

            return script;
        },
        getElementById: () => ({}),
        createElement: () => new Element(),
        addEventListener() {},
        head: {
            appendChild(element) {
                // Record the nonce at insertion, not after a later mutation.
                styles.push({ nonce: element.nonce, text: element.textContent });
            },
        },
    };
    let started;

    try {
        globalThis.window = {};
        globalThis.document = document;
        globalThis.HTMLElement = Element;
        // History decryption is not part of the CSS/security boundary under test.
        router.decryptHistory = async () => {};
        runInNewContext(code, {
            document,
            defineComponent,
            h,
            ConfigProvider,
            createInertiaApp(options) {
                started = createInertiaApp({
                    ...options,
                    page: {
                        component: 'auth/Login',
                        props: {},
                        url: '/login',
                        version: null,
                    },
                    resolve: () => ({}),
                    setup: () => undefined,
                    dev: false,
                });
            },
            initializeLocale: () => initialized.push('locale'),
            initializeTheme: () => initialized.push('theme'),
            initializeFlashToast: () => initialized.push('toast'),
            AppLayout: {},
            AuthLayout: {},
            SettingsLayout: {},
        });
        await started;
        assert.deepEqual(initialized, ['locale', 'theme', 'toast']);
        assert.equal(styles.length, 1, 'the actual Inertia progress style is kept');

        return styles[0];
    } finally {
        router.decryptHistory = originalDecryptHistory;

        for (const [name, descriptor] of globals) {
            if (descriptor) {
                Object.defineProperty(globalThis, name, descriptor);
            } else {
                Reflect.deleteProperty(globalThis, name);
            }
        }
    }
}

test('admin bootstrap gives the actual injected progress style the current page nonce before insertion', async () => {
    for (const nonce of ['synthetic-request-one', 'synthetic-request-two']) {
        const style = await boot(nonce);
        assert.equal(style.nonce, nonce);
        assert.equal(
            createHash('sha256').update(style.text).digest('base64'),
            'o9wGWu2JerZ/3zHqAg2OdAfwNt3JRjOntlQBuBKK6hA=',
            'the exact stylesheet blocked in the retained stage evidence',
        );
    }
});

test('admin bootstrap reads the nonce property even when the browser conceals its attribute', async () => {
    const style = await boot('synthetic-hidden-attribute', '');
    assert.equal(style.nonce, 'synthetic-hidden-attribute');
});

test('a missing page nonce does not invent an authorization token or disable the progress stylesheet', async () => {
    const style = await boot(null);
    assert.equal(style.nonce, '');
    assert.ok(style.text.includes('#nprogress .bar'));
});
