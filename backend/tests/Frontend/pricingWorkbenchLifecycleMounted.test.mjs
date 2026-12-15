import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const backend = process.env.C06_REVIEW_SOURCE_ROOT
    ? pathToFileURL(resolve(process.env.C06_REVIEW_SOURCE_ROOT) + '/')
    : new URL('../../', import.meta.url);
const require = createRequire(new URL('package.json', backend)),
    vue = require('vue'),
    ts = require('typescript');
const { parse, compileScript } = require('@vue/compiler-sfc');
const sourceFile = process.env.C06_WORKBENCH_SOURCE_FILE
    ? pathToFileURL(resolve(process.env.C06_WORKBENCH_SOURCE_FILE))
    : new URL('resources/js/components/pricing/PricingWorkbench.vue', backend);
const source = await readFile(sourceFile, 'utf8');
const libSource = await readFile(
    new URL('resources/js/lib/pricingTools.ts', backend),
    'utf8',
);
const libCode = ts.transpileModule(libSource, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const lib = await import(
    'data:text/javascript;base64,' + Buffer.from(libCode).toString('base64')
);
const compiled = compileScript(parse(source).descriptor, {
    id: 'workbench-lifecycle',
    genDefaultAs: 'component',
});
const key = '__c06WorkbenchLifecycle';
let code = ts.transpileModule(compiled.content, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
code = code.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) =>
        bindings.startsWith('{')
            ? `const ${bindings.replace(/\bas\b/g, ':')}=globalThis.${key}[${JSON.stringify(module)}]??{};`
            : `const ${bindings}=globalThis.${key}[${JSON.stringify(module)}]?.default??{};`,
);
code += '\nexport default component;';
const renderer = vue.createRenderer({
    insert() {},
    remove() {},
    createElement: () => ({}),
    createText: () => ({}),
    createComment: () => ({}),
    setText() {},
    setElementText() {},
    parentNode: () => null,
    nextSibling: () => null,
    patchProp() {},
});
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((a, b) => {
        resolve = a;
        reject = b;
    });

    return { promise, resolve, reject };
};
const flush = async () => {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
        await vue.nextTick();
    }
};
const result = () => ({
    version: 1,
    matrix: { high: [400, 750], middle: [300, 550], low: [200, 350] },
    data: { total: 1000, days: 10 },
});
let serial = 0;
async function mount(transport) {
    const calls = [];
    globalThis[key] = {
        vue,
        '@/lib/pricingTools': {
            ...lib,
            pricingRequest(url, method = 'GET', data, signal) {
                assert.equal(
                    method,
                    'GET',
                    'No write transport in this mounted test',
                );
                assert.equal(data, undefined);
                calls.push({ url, signal });

                return transport(url, signal);
            },
        },
        '@/composables/useLocale': {
            useLocale: () => ({ t: (v) => v, locale: vue.ref('en') }),
        },
        '@/composables/useAdminCapabilities': {
            useAdminCapabilities: () => ({ canDeleteRecords: vue.ref(true) }),
        },
        // Personal colours and section order are not part of this lifecycle test.
        '@/lib/displayPreferences': {
            readDisplayPreference: () => null,
            saveDisplayPreference() {},
        },
    };
    const component = (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(code + '\n// instance ' + ++serial).toString(
                    'base64',
                )
        )
    ).default;
    component.render = () => null;
    const prices = {
        high: { '1d': 400, '7d': 2000, '14d': 3500, '21d': 5000, month: 7000 },
        middle: {
            '1d': 300,
            '7d': 1500,
            '14d': 2500,
            '21d': 3500,
            month: 5000,
        },
        low: { '1d': 200, '7d': 1000, '14d': 1800, '21d': 2400, month: 3500 },
    };
    const app = renderer.createApp(component, {
        presets: [
            {
                id: 1,
                name: 'Synthetic lifecycle preset',
                version: 1,
                prices,
                calculation_settings: lib.defaultPricingSettings(),
            },
        ],
        calendarState: {
            active: true,
            revision: 'a'.repeat(64),
            months: lib.defaultPricingSettings().prefs.seasonCalendar,
        },
    });
    const vm = app.mount({}),
        state = vm.$.setupState;
    let disposed = false;

    return {
        app,
        state,
        calls,
        dispose() {
            if (!disposed) {
                disposed = true;
                app.unmount();
            }
        },
    };
}

test('actual mounted workbench does not start calculate after disposal while initial fleet read is pending', async () => {
    const fleet = deferred();
    let h;

    try {
        h = await mount((url) =>
            url === '/pricing-presets/fleet'
                ? fleet.promise
                : Promise.resolve(result()),
        );
        assert.equal(h.calls.length, 1);
        h.dispose();
        fleet.resolve({ data: [] });
        await flush();
        assert.equal(
            h.calls.filter((c) => c.url.includes('/calculate?')).length,
            0,
            'Disposed initialization must not create a new network request',
        );
    } finally {
        h?.dispose();
        delete globalThis[key];
    }
});

test('actual late calculation completion cannot apply matrix or busy state after unmount', async () => {
    const calculation = deferred();
    let h;

    try {
        h = await mount((url) =>
            url === '/pricing-presets/fleet'
                ? Promise.resolve({ data: [] })
                : calculation.promise,
        );
        await flush();
        const request = h.calls.find((c) => c.url.includes('/calculate?'));
        assert.ok(request);
        assert.equal(h.state.matrix, null);
        h.dispose();
        calculation.resolve(result());
        await flush();
        assert.equal(
            h.state.matrix,
            null,
            'A late transport completion cannot change disposed state',
        );
        assert.equal(
            h.state.busy,
            true,
            'Settled obsolete work must not update disposed busy state',
        );
    } finally {
        h?.dispose();
        delete globalThis[key];
    }
});

test('obsolete calculation rejection after changed inputs does not replace current UI error state', async () => {
    const calculation = deferred();
    let h;

    try {
        h = await mount((url) =>
            url === '/pricing-presets/fleet'
                ? Promise.resolve({ data: [] })
                : calculation.promise,
        );
        await flush();
        h.state.days = 11;
        await vue.nextTick();
        calculation.reject(new Error('Obsolete transport failure'));
        await flush();
        assert.equal(
            h.state.error,
            '',
            'Failure of an obsolete period must not report a current calculation failure',
        );
        assert.equal(h.state.matrix, null);
    } finally {
        h?.dispose();
        delete globalThis[key];
    }
});

test('current live calculation failure still reaches existing visible error state', async () => {
    let h;

    try {
        h = await mount((url) =>
            url === '/pricing-presets/fleet'
                ? Promise.resolve({ data: [] })
                : Promise.reject(new Error('Current transport failure')),
        );
        await flush();
        assert.equal(h.state.error, 'Current transport failure');
        assert.equal(h.state.matrix, null);
        assert.equal(h.state.busy, false);
    } finally {
        h?.dispose();
        delete globalThis[key];
    }
});

test('existing generation guard keeps a successful obsolete period from applying a quote', async () => {
    const calculation = deferred();
    let h;

    try {
        h = await mount((url) =>
            url === '/pricing-presets/fleet'
                ? Promise.resolve({ data: [] })
                : calculation.promise,
        );
        await flush();
        h.state.days = 11;
        await vue.nextTick();
        calculation.resolve(result());
        await flush();
        assert.equal(h.state.quote, null);
        assert.equal(h.state.matrix, null);
        assert.equal(h.state.error, '');
    } finally {
        h?.dispose();
        delete globalThis[key];
    }
});
