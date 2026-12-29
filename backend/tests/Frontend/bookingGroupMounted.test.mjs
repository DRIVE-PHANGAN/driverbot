import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const vue = require('vue');
const { parse, compileScript } = require('@vue/compiler-sfc');
const ts = require('typescript');

// Runs the real SFC setup of the multi-bike booking components with stubbed
// modules: "Add bike" must hide bikes already in the booking, and the group
// panel must count only bikes still in the booking and post the approve-all URL.
async function load(file, key, modules) {
    const source = await readFile(
        new URL(
            `../../resources/js/components/bookings/${file}`,
            import.meta.url,
        ),
        'utf8',
    );
    const compiled = compileScript(parse(source).descriptor, {
        id: key,
        genDefaultAs: 'component',
    });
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
                ? `const ${bindings.replace(/\bas\b/g, ':')} = globalThis.${key}.modules[${JSON.stringify(module)}];`
                : `const ${bindings} = globalThis.${key}.modules[${JSON.stringify(module)}]?.default ?? {};`,
    );
    code += '\nexport default component;';
    globalThis[key] = { modules: { vue, ...modules } };

    return (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(code).toString('base64')
        )
    ).default;
}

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
        post(url) {
            this.posted = url;
        },
    });
}

function mount(component, props) {
    const scope = vue.effectScope();

    return vue.proxyRefs(
        scope.run(() =>
            component.setup(vue.reactive(props), {
                expose() {},
                emit() {},
                attrs: {},
                slots: {},
            }),
        ),
    );
}

const idle = async () => {
    await vue.nextTick();
    await new Promise((resolve) => setImmediate(resolve));
    await vue.nextTick();
};

const common = {
    '@inertiajs/vue3': { useForm: form, Link: {} },
    '@lucide/vue': {},
    '@/components/InputError.vue': { default: {} },
    '@/components/bookings/BookingStatusBadge.vue': { default: {} },
    '@/components/ui/button': { Button: {} },
    '@/components/ui/dialog': {},
    '@/composables/useLocale': { useLocale: () => ({ t: (value) => value }) },
    '@/lib/bookings': {
        formatDate: String,
        formatMoney: String,
        shortBookingId: String,
    },
    '@/lib/rentalAverage': { rentalDaysBetween: () => 5 },
    '@/components/bookings/BookingDailySplit.vue': { default: {} },
};

const member = (overrides) => ({
    public_id: 'member',
    vehicle_id: 1,
    vehicle_name: 'Synthetic Click',
    status: 'pending',
    starts_on: '2026-08-10',
    ends_on: '2026-08-12',
    final_total: 2000,
    currency: 'THB',
    current: false,
    removed: false,
    ...overrides,
});

test('add bike dialog offers only free bikes that are not in the booking yet', async () => {
    const requests = [];
    const component = await load(
        'BookingAddVehicle.vue',
        '__addVehicleMounted',
        {
            ...common,
            '@/lib/adminRequest': {
                adminRequest: async (url) => {
                    requests.push(url);

                    return {
                        data: [2, 3, 4].map((id) => ({
                            id,
                            name: `Synthetic ${id}`,
                            inventory_code: null,
                            icon_url: null,
                            quote: {
                                final_total: 1000 * id,
                                currency: 'THB',
                                total_days: 2,
                            },
                        })),
                    };
                },
            },
        },
    );
    const state = mount(component, {
        booking: {
            public_id: 'fixture-public-id',
            starts_on: '2026-08-10',
            ends_on: '2026-08-12',
            vehicle: { id: 1 },
            group: {
                bookings: [
                    member({ vehicle_id: 1, current: true }),
                    member({ vehicle_id: 2 }),
                    member({ vehicle_id: 3, removed: true }),
                ],
            },
        },
        submitUrl: '/bookings/fixture-public-id/group-vehicles',
    });

    state.open = true;
    await idle();
    assert.deepEqual(requests, ['/bookings/fixture-public-id/vehicle-options']);
    // Bike 2 is already booked together; bike 3 was removed, so it can come back.
    assert.deepEqual(
        state.available.map((vehicle) => vehicle.id),
        [3, 4],
    );

    state.form.vehicle_id = 4;
    state.save();
    assert.equal(
        state.form.posted,
        '/bookings/fixture-public-id/group-vehicles',
    );
});

test('group panel counts bikes still in the booking and approves them all at once', async () => {
    const component = await load(
        'BookingGroupPanel.vue',
        '__groupPanelMounted',
        common,
    );
    const state = mount(component, {
        group: {
            public_id: 'group',
            same_period: true,
            total: { final_total: 5000, currency: 'THB' },
            bookings: [
                member({ current: true }),
                member({ vehicle_id: 2, final_total: 3000 }),
                member({ vehicle_id: 3, status: 'cancelled', removed: true }),
            ],
        },
        canApprove: true,
        approveUrl: '/bookings/fixture-public-id/group-approve',
    });

    assert.equal(state.activeCount, 2);
    assert.equal(state.error, undefined);
    state.approveAll();
    assert.equal(
        state.form.posted,
        '/bookings/fixture-public-id/group-approve',
    );
    state.form.errors = { action: 'This bike is already in the booking.' };
    assert.equal(state.error, 'This bike is already in the booking.');
});
