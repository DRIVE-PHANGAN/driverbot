import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const vue = require('vue');
const { parse, compileScript } = require('@vue/compiler-sfc');
const ts = require('typescript');

// Runs the real SFC setup of the vehicle-change dialog with stubbed modules:
// it must load the free vehicles from the adminRequest `data` envelope and
// only allow saving a new price when the chosen vehicle has a quote.
const source = await readFile(
    new URL(
        '../../resources/js/components/bookings/BookingVehicleChange.vue',
        import.meta.url,
    ),
    'utf8',
);
const compiled = compileScript(parse(source).descriptor, {
    id: 'vehicle-change',
    genDefaultAs: 'component',
});
let code = ts.transpileModule(compiled.content, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const key = '__vehicleChangeMounted';
code = code.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) =>
        bindings.startsWith('{')
            ? `const ${bindings.replace(/\bas\b/g, ':')} = globalThis.${key}.modules[${JSON.stringify(module)}];`
            : `const ${bindings} = globalThis.${key}.modules[${JSON.stringify(module)}]?.default ?? {};`,
);
code += '\nexport default component;';

function form(defaults) {
    return vue.reactive({
        ...defaults,
        errors: {},
        processing: false,
        reset() {
            Object.assign(this, defaults);
        },
        clearErrors() {
            this.errors = {};
        },
        patch(url) {
            this.patched = url;
        },
        post(url) {
            this.posted = url;
        },
    });
}

const idle = async () => {
    await vue.nextTick();
    await new Promise((resolve) => setImmediate(resolve));
    await vue.nextTick();
};

test('vehicle change dialog loads free vehicles and guards the new-price choice', async () => {
    const requests = [];
    globalThis[key] = {
        modules: {
            vue,
            '@inertiajs/vue3': { useForm: form },
            '@lucide/vue': {},
            '@/components/InputError.vue': { default: {} },
            '@/components/ui/button': { Button: {} },
            '@/components/ui/dialog': {},
            '@/composables/useLocale': {
                useLocale: () => ({ t: (value) => value }),
            },
            '@/lib/adminRequest': {
                adminRequest: async (url) => {
                    requests.push(url);

                    return {
                        data: [
                            {
                                id: 2,
                                name: 'Synthetic PCX',
                                type: 'scooter',
                                inventory_code: 'P-02',
                                icon_url: null,
                                quote: {
                                    final_total: 1800,
                                    currency: 'THB',
                                    total_days: 4,
                                },
                            },
                            {
                                id: 4,
                                name: 'Synthetic Unpriced',
                                type: 'scooter',
                                inventory_code: null,
                                icon_url: null,
                                quote: null,
                            },
                        ],
                    };
                },
            },
            '@/lib/bookings': { formatDate: String, formatMoney: String },
        },
    };
    const component = (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(code).toString('base64')
        )
    ).default;
    const scope = vue.effectScope();
    const props = vue.reactive({
        booking: {
            public_id: 'fixture-public-id',
            price_snapshots: [{ final_total: 1200, currency: 'THB' }],
        },
        submitUrl: '/bookings/fixture-public-id/vehicle',
    });
    const state = vue.proxyRefs(
        scope.run(() =>
            component.setup(props, {
                expose() {},
                emit() {},
                attrs: {},
                slots: {},
            }),
        ),
    );

    state.open = true;
    await idle();
    assert.deepEqual(requests, ['/bookings/fixture-public-id/vehicle-options']);
    assert.equal(state.loadError, '');
    assert.deepEqual(
        state.options.map((vehicle) => vehicle.name),
        ['Synthetic PCX', 'Synthetic Unpriced'],
    );
    assert.equal(state.canSave, false);

    state.form.vehicle_id = 2;
    state.form.price_mode = 'new';
    await idle();
    assert.equal(state.priceDifference, 600);
    assert.equal(state.canSave, true);

    state.form.vehicle_id = 4;
    await idle();
    assert.equal(state.form.price_mode, 'keep');
    assert.equal(state.canSave, true);

    state.save();
    assert.equal(state.form.patched, '/bookings/fixture-public-id/vehicle');
    assert.equal(state.form.posted, undefined);

    // A closed request is offered again with a POST that creates a new request.
    props.mode = 'reoffer';
    props.submitUrl = '/bookings/fixture-public-id/reoffer';
    await idle();
    assert.equal(state.reoffer, true);
    state.save();
    assert.equal(state.form.posted, '/bookings/fixture-public-id/reoffer');
    scope.stop();
});
