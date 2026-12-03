import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import { resolve } from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';
import { runInNewContext } from 'node:vm';

// Execute the real bootstrap/layout factory, then render actual installed Vue/Reka.
// Actual SSR style markup/context is inspected; this is not a native DOM mount.
// CSP enforcement and keyboard remain the independent real-browser acceptance.
const backend = process.env.C06_REVIEW_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_REVIEW_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);
const appFile = process.env.C06_ADMIN_APP_SOURCE
    ? pathToFileURL(resolve(process.env.C06_ADMIN_APP_SOURCE))
    : new URL('resources/js/app.ts', backend);
const source = await readFile(appFile, 'utf8');
const { createSSRApp, defineComponent, h } = await import(
    new URL('node_modules/vue/dist/vue.runtime.esm-bundler.js', backend)
);
const { renderToString } = await import(
    new URL(
        'node_modules/@vue/server-renderer/dist/server-renderer.esm-bundler.js',
        backend,
    )
);
const {
    ConfigProvider,
    SelectRoot,
    SelectTrigger,
    SelectContent,
    SelectViewport,
    SelectItem,
    DialogRoot,
    DialogOverlay,
    DialogContent,
    DialogTitle,
    DialogDescription,
    ScrollAreaRoot,
    ScrollAreaViewport,
} = await import(new URL('node_modules/reka-ui/dist/index.js', backend));
const code = stripTypeScriptTypes(
    source
        .replace(/^import .*;\r?\n/gm, '')
        .replace('import.meta.env.VITE_APP_NAME', '"Synthetic QA"'),
);
function layout(name, tag) {
    return defineComponent({
        name,
        inheritAttrs: false,
        setup(_props, { slots }) {
            return () => h(tag, { 'data-layout': name }, slots.default?.());
        },
    });
}
const AppLayout = layout('AppLayout', 'main');
const AuthLayout = layout('AuthLayout', 'section');
const SettingsLayout = layout('SettingsLayout', 'article');
function boot(nonce) {
    let options;
    const initialized = [];
    const script = nonce === null ? null : { nonce, getAttribute: () => '' };
    runInNewContext(code, {
        document: {
            querySelector(selector) {
                assert.equal(selector, 'script[data-page="app"]');

                return script;
            },
        },
        createInertiaApp(value) {
            options = value;
        },
        ConfigProvider,
        defineComponent,
        h,
        AppLayout,
        AuthLayout,
        SettingsLayout,
        initializeLocale: () => initialized.push('locale'),
        initializeTheme: () => initialized.push('theme'),
        initializeFlashToast: () => initialized.push('toast'),
    });
    assert.deepEqual(initialized, ['locale', 'theme', 'toast']);
    assert.equal(
        'setup' in options,
        false,
        'automatic Inertia setup stays in use',
    );

    return options;
}
function select() {
    return h(SelectRoot, { open: true, modelValue: 'photo' }, () => [
        h(SelectTrigger, null, () => 'Image type'),
        h(
            SelectContent,
            {
                forceMount: true,
                position: 'popper',
                bodyLock: false,
                disableOutsidePointerEvents: false,
            },
            () =>
                h(SelectViewport, null, () => [
                    h(SelectItem, { value: 'photo' }, () => 'Photo'),
                    h(SelectItem, { value: 'artwork' }, () => 'Artwork'),
                ]),
        ),
    ]);
}
async function render(options, page, widget = select) {
    const chosen = options.layout(page);
    const layouts = Array.isArray(chosen) ? chosen : chosen ? [chosen] : [];
    let tree = widget();

    for (let i = layouts.length - 1; i >= 0; i--) {
        const child = tree;
        tree = h(
            layouts[i],
            i === 0
                ? {
                      privatePageCanary: 'PRIVATE_PAGE_PROBE_DO_NOT_FORWARD',
                      nonce: 'UNTRUSTED_PAGE_PROP',
                  }
                : null,
            () => child,
        );
    }

    const html = await renderToString(createSSRApp({ render: () => tree }));

    return {
        html,
        layouts,
        styles: [...html.matchAll(/<style\b([^>]*)>([\s\S]*?)<\/style>/g)],
    };
}
function assertNonce(styles, nonce) {
    assert.ok(styles.length > 0, 'actual Reka generates its required style');

    for (const style of styles) {
        assert.equal(/\bnonce="([^"]*)"/.exec(style[1])?.[1], nonce);
    }
}

test('the shared provider preserves App/Auth/Settings order and adds no Welcome DOM wrapper', async () => {
    const options = boot('request-layout');

    for (const [page, expected] of [
        ['Welcome', []],
        ['auth/Login', [AuthLayout]],
        ['settings/Profile', [AppLayout, SettingsLayout]],
        ['bookings/Index', [AppLayout]],
    ]) {
        const result = await render(options, page);
        assert.equal(result.layouts[0].name, 'RekaConfigLayout');
        assert.equal(result.layouts.length - 1, expected.length);
        expected.forEach((component, index) =>
            assert.equal(result.layouts[index + 1], component),
        );
        assertNonce(result.styles, 'request-layout');
        assert.doesNotMatch(
            result.html,
            /PRIVATE_PAGE_PROBE_DO_NOT_FORWARD|UNTRUSTED_PAGE_PROP/,
        );

        if (page === 'Welcome') {
            assert.doesNotMatch(result.html, /data-layout=/);
        }
    }
});

test('actual SelectViewport generated stylesheet receives each initial script nonce despite hidden attribute', async () => {
    for (const nonce of ['request-one', 'request-two']) {
        const options = boot(nonce);
        assert.equal(
            options.nonce,
            nonce,
            'Inertia and Reka use the same initial page nonce',
        );
        const result = await render(options, 'bookings/Index');
        assert.equal(result.styles.length, 1);
        assert.match(
            result.styles[0][2],
            /\[data-reka-select-viewport\]::-webkit-scrollbar/,
        );
        assertNonce(result.styles, nonce);
    }
});

test('the global provider reaches select and scroll viewport styles inside a real dialog and backdrop', async () => {
    const options = boot('request-dialog');
    const result = await render(options, 'bookings/Index', () =>
        h(DialogRoot, { open: true }, () => [
            h(DialogOverlay, { forceMount: true, 'data-test-backdrop': '' }),
            h(DialogContent, { forceMount: true }, () => [
                h(DialogTitle, null, () => 'Synthetic dialog'),
                h(DialogDescription, null, () => 'Synthetic test content'),
                h(ScrollAreaRoot, null, () =>
                    h(ScrollAreaViewport, null, select),
                ),
            ]),
        ]),
    );
    assert.match(result.html, /role="dialog"/);
    assert.match(result.html, /data-test-backdrop/);
    assert.equal(result.styles.length, 2);
    assertNonce(result.styles, 'request-dialog');
    assert.doesNotMatch(
        result.html,
        /PRIVATE_PAGE_PROBE_DO_NOT_FORWARD|UNTRUSTED_PAGE_PROP/,
    );
});

test('a missing initial nonce remains unauthorised rather than inventing a token or removing Reka styles', async () => {
    const options = boot(null);
    const result = await render(options, 'auth/Login');
    assert.equal(options.nonce, undefined);
    assert.equal(result.styles.length, 1);
    assert.doesNotMatch(result.styles[0][1], /nonce=/);
});
