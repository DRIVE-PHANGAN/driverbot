import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const vue = require('vue');
const { parse, compileScript } = require('@vue/compiler-sfc');
const ts = require('typescript');

// Mount the actual SFC setup with Vue's renderer/reactive props. No browser,
// application bootstrap, HTTP transport, filesystem cleanup or mocked clone.
const source = await readFile(
    new URL(
        '../../resources/js/components/bookings/BookingExtension.vue',
        import.meta.url,
    ),
    'utf8',
);
const compiled = compileScript(parse(source).descriptor, {
    id: 'extension-regression',
    genDefaultAs: 'component',
});
let code = ts.transpileModule(compiled.content, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const key = '__c06ExtensionMounted';
code = code.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) => {
        if (bindings.startsWith('{')) {
            return `const ${bindings.replace(/\bas\b/g, ':')} = globalThis.${key}.modules[${JSON.stringify(module)}];`;
        }

        return `const ${bindings} = globalThis.${key}.modules[${JSON.stringify(module)}]?.default ?? {};`;
    },
);
code += '\nexport default component;';
const inputSource = await readFile(
    new URL(
        '../../resources/js/components/ui/input/Input.vue',
        import.meta.url,
    ),
    'utf8',
);
const inputCompiled = compileScript(parse(inputSource).descriptor, {
    id: 'extension-actual-number-input',
    genDefaultAs: 'inputComponent',
    inlineTemplate: true,
});
let inputCode = ts.transpileModule(inputCompiled.content, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
inputCode = inputCode.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) =>
        `const ${bindings.replace(/\bas\b/g, ':')} = globalThis.${key}.modules[${JSON.stringify(module)}];`,
);
inputCode += '\nexport default inputComponent;';
const base = (state) => ({
    expected_state: state.repeat(64),
    previous: { ends_on: '2026-11-10', return_time: '12:00', status: 'active' },
    base_snapshot: {
        id: state === 'a' ? 7 : 8,
        version: state === 'a' ? 1 : 2,
        final_total: state === 'a' ? 750 : 900,
        total_days: 3,
        currency: 'THB',
    },
});
const response = (context) => ({
    ...context,
    available: true,
    suggested_surcharge: 250,
    proposed: {
        ends_on: '2026-11-12',
        return_time: '12:00',
        total_days: 5,
        added_days: 2,
    },
});
function form(initial) {
    const defaults = { ...initial };

    return vue.reactive({
        ...initial,
        errors: {},
        processing: false,
        reset() {
            Object.assign(this, defaults);
        },
        clearErrors() {
            this.errors = {};
        },
        post() {
            throw Error('POST is forbidden in this pure mounted test');
        },
    });
}
const inputElements = [];
const renderer = vue.createRenderer({
    insert() {},
    remove() {},
    createElement(tag) {
        const element = {
            tagName: tag.toUpperCase(),
            type: '',
            value: '',
            listeners: {},
            addEventListener(name, fn) {
                (this.listeners[name] ??= []).push(fn);
            },
            removeEventListener() {},
            getRootNode: () => null,
        };

        if (tag === 'input') {
            inputElements.push(element);
        }

        return element;
    },
    createText: (text) => ({ text }),
    createComment: () => ({}),
    setText() {},
    setElementText() {},
    parentNode: () => null,
    nextSibling: () => null,
    patchProp(element, key, before, value) {
        element[key] = value;
    },
});
const idle = async () => {
    await vue.nextTick();
    await new Promise((resolve) => setImmediate(resolve));
};

test('actual mounted extension handles reactive props, unchanged-return guard, explicit refresh and later stale props', async () => {
    const previousFetch = globalThis.fetch;
    const previousDocument = globalThis.Document;
    const previousShadowRoot = globalThis.ShadowRoot;
    globalThis.Document = class {};
    globalThis.ShadowRoot = class {};
    const modules = {
        vue,
        '@vueuse/core': { useVModel: require('@vueuse/core').useVModel },
        '@/lib/utils': { cn: (...args) => args.filter(Boolean).join(' ') },
        '@inertiajs/vue3': { useForm: form },
        '@/composables/useAdminCapabilities': {
            useAdminCapabilities: () => ({ canExtendBookings: vue.ref(true) }),
        },
        '@/composables/useLocale': {
            useLocale: () => ({ t: (value) => value }),
        },
        '@/lib/bookings': { formatMoney: String },
    };

    for (const module of [
        '@/components/AdminDateInput.vue',
        '@/components/InputError.vue',
        '@/components/bookings/BookingDailyAverage.vue',
    ]) {
        modules[module] = { default: {} };
    }

    modules['@/components/ui/button'] = { Button: {} };
    modules['@/components/ui/input'] = { Input: {} };
    modules['@/components/ui/dialog'] = Object.fromEntries(
        [
            'Dialog',
            'DialogContent',
            'DialogDescription',
            'DialogFooter',
            'DialogHeader',
            'DialogTitle',
        ].map((k) => [k, {}]),
    );
    globalThis[key] = { modules };
    const requests = [];
    let next = base('a');
    globalThis.fetch = async (url, options) => {
        assert.equal(options?.method ?? 'GET', 'GET');
        assert.match(url, /^\/bookings\/fixture-public-id\/extension-quote\?/);
        requests.push(new URL(url, 'https://localhost'));

        return { ok: true, json: async () => ({ data: response(next) }) };
    };
    let app;
    let inputApp;

    try {
        const component = (
            await import(
                'data:text/javascript;base64,' +
                    Buffer.from(code).toString('base64')
            )
        ).default;
        component.render = () => null;
        const booking = vue.reactive({
            public_id: 'fixture-public-id',
            actions: { extend: true },
            extension_context: base('a'),
        });
        assert(vue.isProxy(booking.extension_context));
        app = renderer.createApp(component, { booking });
        const vm = app.mount({});
        const state = vm.$.setupState;
        assert.doesNotThrow(() => state.begin());
        await idle();
        assert.equal(
            requests.length,
            0,
            'opening unchanged return never sends an invalid quote',
        );
        await state.quote(true);
        assert.equal(
            requests.length,
            0,
            'refresh on unchanged return also stays local',
        );
        state.form.ends_on = '2026-11-12';
        await idle();
        assert.equal(
            requests.length,
            1,
            'one changed proposal sends one real quote',
        );
        // Actual Input.vue + Vue's real vModelText directive perform number coercion.
        // The custom renderer supplies only an in-memory host; no browser/app/network is used.
        const actualInput = (
            await import(
                'data:text/javascript;base64,' +
                    Buffer.from(inputCode).toString('base64')
            )
        ).default;
        inputApp = renderer.createApp({
            render: () =>
                vue.h(actualInput, {
                    type: 'number',
                    modelValue: state.form.surcharge,
                    'onUpdate:modelValue': (value) => {
                        state.form.surcharge = value;
                    },
                }),
        });
        inputApp.mount({});
        const element = inputElements.at(-1);
        const input = async (value) => {
            element.value = value;

            for (const listener of element.listeners.input ?? []) {
                listener({ target: element });
            }

            await idle();
        };
        await input('250');
        assert.equal(state.form.surcharge, 250);
        assert.equal(state.extra, 250);
        assert.equal(state.newTotal, 1000);
        await input('0');
        assert.equal(state.form.surcharge, 0);
        assert.equal(state.extra, 0);
        assert.equal(state.newTotal, 750);
        await input('');
        assert.equal(state.form.surcharge, '');
        assert.equal(state.extra, null);
        assert.equal(state.newTotal, null);
        assert.equal(state.form.expected_state, 'a'.repeat(64));
        assert.equal(state.captured.base_snapshot.id, 7);
        assert.equal(state.changed, false);
        booking.extension_context = base('b');
        await idle();
        assert.equal(state.changed, true, 'known newer props block stale save');
        next = base('b');
        await state.quote(true);
        assert.equal(state.form.expected_state, 'b'.repeat(64));
        assert.equal(state.changed, false);
        assert.equal(
            requests.at(-1).searchParams.has('expected_state'),
            false,
            'explicit refresh asks for current server state',
        );
        // A fresh server result must remain reviewed even if Inertia still holds
        // the older props used when the explicit refresh began.
        booking.extension_context = base('a');
        await idle();
        next = base('b');
        await state.quote(true);
        assert.equal(state.changed, false);
        booking.extension_context = base('c');
        await idle();
        assert.equal(state.changed, true);
        assert.equal(
            state.form.surcharge,
            '',
            'suggestion never silently becomes an agreed surcharge',
        );
        assert.doesNotThrow(
            () => state.submit(),
            'Enter/programmatic submit cannot bypass known stale state',
        );
        assert.equal(state.newTotal, null);
        state.form.surcharge = '0';
        assert.equal(state.newTotal, 900);
        let pendingSignal;
        globalThis.fetch = (url, options) => {
            pendingSignal = options.signal;

            return new Promise((resolve, reject) =>
                options.signal.addEventListener(
                    'abort',
                    () => reject(new Error('Aborted owned test request')),
                    { once: true },
                ),
            );
        };
        state.form.ends_on = '2026-11-13';
        assert.equal(state.loading, true);
        state.form.ends_on = state.captured.previous.ends_on;
        await idle();
        assert.equal(pendingSignal.aborted, true);
        assert.equal(state.loading, false);
        assert.equal(
            state.preview,
            null,
            'returning to unchanged proposal retires pending loading without a new request',
        );
    } finally {
        inputApp?.unmount();
        app?.unmount();
        globalThis.fetch = previousFetch;

        if (previousDocument === undefined) {
            delete globalThis.Document;
        } else {
            globalThis.Document = previousDocument;
        }

        if (previousShadowRoot === undefined) {
            delete globalThis.ShadowRoot;
        } else {
            globalThis.ShadowRoot = previousShadowRoot;
        }

        delete globalThis[key];
    }
});
