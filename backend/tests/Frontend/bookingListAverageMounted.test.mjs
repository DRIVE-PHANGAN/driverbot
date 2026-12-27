import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const backend = process.env.C06_LIST_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_LIST_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);
const require = createRequire(new URL('package.json', backend));
const vue = require('vue');
const { renderToString } = require('@vue/server-renderer');
const { parse, compileScript } = require('@vue/compiler-sfc');
const ts = require('typescript');
const key = '__c06BookingListAverage';
let manage = false;
const locale = vue.ref('en');
const empty = vue.defineComponent({ setup: () => () => null });
const wrapper = vue.defineComponent({
    inheritAttrs: false,
    setup:
        (_, { slots }) =>
        () =>
            slots.default?.(),
});
const link = vue.defineComponent({
    props: ['href'],
    setup:
        (props, { slots }) =>
        () =>
            vue.h('a', { href: props.href }, slots.default?.()),
});
const useLocale = () => ({ t: (value) => value, locale });
const modules = new Proxy(
    {
        vue,
        '@/composables/useLocale': {
            useLocale,
            getActiveLocale: () => locale.value,
        },
        '@/composables/useAdminCapabilities': {
            useAdminCapabilities: () => ({
                canManage: vue.computed(() => manage),
                canReviewBookings: vue.ref(true),
                canCreateBookings: vue.ref(true),
            }),
        },
        '@inertiajs/vue3': {
            Head: empty,
            Link: link,
            router: { on: () => () => {} },
            useForm: (values) => ({
                ...values,
                errors: {},
                reset() {},
                clearErrors() {},
            }),
        },
    },
    {
        get: (target, name) =>
            target[name] ??
            new Proxy(
                { default: wrapper },
                { get: (value, member) => value[member] ?? wrapper },
            ),
    },
);

function imports(code) {
    return code.replace(
        /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
        (_, bindings, module) =>
            bindings.startsWith('{')
                ? `const ${bindings.replace(/\bas\b/g, ':')}=globalThis.${key}[${JSON.stringify(module)}];`
                : `const ${bindings}=globalThis.${key}[${JSON.stringify(module)}].default;`,
    );
}

async function loadModule(relative) {
    const source = await readFile(new URL(relative, backend), 'utf8');
    const code = imports(
        ts.transpileModule(source, {
            compilerOptions: {
                target: ts.ScriptTarget.ES2022,
                module: ts.ModuleKind.ESNext,
            },
        }).outputText,
    );

    return import(
        'data:text/javascript;base64,' + Buffer.from(code).toString('base64')
    );
}

async function loadComponent(relative) {
    const source = await readFile(new URL(relative, backend), 'utf8');
    const descriptor = parse(source).descriptor;
    const script = compileScript(descriptor, {
        id: relative,
        genDefaultAs: 'component',
        inlineTemplate: true,
    });
    const code =
        imports(
            ts.transpileModule(script.content, {
                compilerOptions: {
                    target: ts.ScriptTarget.ES2022,
                    module: ts.ModuleKind.ESNext,
                },
            }).outputText,
        ) + '\nexport default component;';

    return (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(code).toString('base64')
        )
    ).default;
}

// Actual Index template + actual daily-average component, helper and money formatter.
// Inertia transport, unrelated UI wrappers and icons are boundaries only; no browser/network.
globalThis[key] = modules;
modules['@/lib/rentalAverage'] = await loadModule(
    'resources/js/lib/rentalAverage.ts',
);
modules['@/lib/bookings'] = await loadModule('resources/js/lib/bookings.ts');
modules['@/components/bookings/BookingDailyAverage.vue'] = {
    default: await loadComponent(
        'resources/js/components/bookings/BookingDailyAverage.vue',
    ),
};
const index = await loadComponent('resources/js/pages/bookings/Index.vue');

function props(price, days) {
    return {
        bookings: {
            data: [
                {
                    public_id: '11111111-1111-4111-8111-111111111111',
                    status: 'active',
                    source: 'admin_manual',
                    customer: {
                        id: 1,
                        name: 'Synthetic renter',
                        phone: null,
                        telegram: null,
                    },
                    vehicle: {
                        id: 1,
                        name: 'Synthetic scooter',
                        type: 'scooter',
                        inventory_code: null,
                    },
                    starts_on: '2026-11-01',
                    ends_on: '2026-11-09',
                    pickup_time: '12:00',
                    return_time: '12:00',
                    total_days: days,
                    price,
                    client_comment: null,
                    admin_note: null,
                    deposit_note: null,
                    created_at: null,
                    updated_at: null,
                },
            ],
            links: [],
            meta: {
                current_page: 1,
                last_page: 1,
                total: 1,
                from: 1,
                to: 1,
                per_page: 25,
            },
        },
        filters: {
            search: '',
            scope: 'active',
            event: '',
            delivery: '',
            status: '',
            source: '',
            vehicle_id: null,
            vehicle_type: '',
            starts_from: '',
            starts_to: '',
            documents: '',
            sort: 'created_at',
            direction: 'desc',
            per_page: 25,
        },
        eventDays: {},
        scopeCounts: {},
        today: '2026-12-15',
        summary: {
            pending: 0,
            approved: 0,
            active: 1,
            pickups_today: 0,
            returns_today: 0,
        },
        options: { statuses: [], sources: [], vehicle_types: [], vehicles: [] },
    };
}

for (const role of ['full_admin', 'reviewer']) {
    for (const value of [
        {
            name: 'manual agreed final',
            total: 1650,
            calculated: '2500',
            days: 5,
            expected: 330,
            source: 'manual_override',
        },
        {
            name: 'extended current final',
            total: 2350,
            calculated: '2100',
            days: 8,
            expected: 293.75,
            source: 'extension',
        },
        {
            name: 'explicit zero final',
            total: 0,
            calculated: '2500',
            days: 5,
            expected: 0,
            source: 'manual_override',
        },
    ]) {
        test(`${role}: actual list layouts ${role === 'full_admin' ? 'show' : 'hide'} ${value.name} and daily amounts`, async () => {
            manage = role === 'full_admin';
            const html = await renderToString(
                vue.createSSRApp(
                    index,
                    props(
                        {
                            final_total: value.total,
                            calculated_total: value.calculated,
                            currency: 'THB',
                            pricing_source: value.source,
                            total_days: 99,
                        },
                        value.days,
                    ),
                ),
            );
            const averages = [
                ...html.matchAll(/<dl\b[^>]*data-rental-average[^>]*>/g),
            ].map(([tag]) => ({
                average: Number(tag.match(/data-average="([^"]+)"/)?.[1]),
                days: Number(tag.match(/data-days="([^"]+)"/)?.[1]),
            }));

            if (!manage) {
                assert.equal(
                    averages.length,
                    0,
                    'operator hides both layouts even if stale price props are present',
                );
                assert.doesNotMatch(
                    html,
                    /Final price|Average per rental day|THB|Calculated|Adjusted/,
                );
                assert.match(html, /md:block/);
                assert.match(html, /md:hidden/);

                return;
            }

            assert.equal(
                averages.length,
                2,
                'desktop table and mobile card both render the actual component',
            );

            for (const result of averages) {
                assert.equal(result.days, value.days);
                assert.equal(
                    result.average,
                    value.expected,
                    'use current agreed rental final, not automatic base or a tariff anchor',
                );
            }

            assert.match(html, /Average per rental day/);
            assert.match(html, /md:block/);
            assert.match(html, /md:hidden/);
        });
    }

    test(`${role}: no invented daily amount when list price is missing`, async () => {
        manage = role === 'full_admin';
        const html = await renderToString(
            vue.createSSRApp(index, props(null, 5)),
        );
        assert.doesNotMatch(html, /data-rental-average/);
    });
}

test('actual operator detail renders the internal note and completion without saved price sections', async () => {
    const review = await loadComponent(
        'resources/js/components/bookings/BookingReview.vue',
    );
    const booking = {
        ...props(
            {
                final_total: 448877,
                calculated_total: '337766',
                currency: 'THB',
                pricing_source: 'manual_override',
            },
            5,
        ).bookings.data[0],
        admin_note: 'Delivery at the pier',
        options: {
            helmets_quantity: 1,
            delivery_required: true,
            delivery_address: 'Pier',
        },
        status_history: [],
        actions: {
            complete: true,
            approve: false,
            reject: false,
            extend: false,
        },
        planned_return: {
            date: '2026-11-09',
            at: null,
            timezone: 'Asia/Bangkok',
        },
    };
    const html = await renderToString(vue.createSSRApp(review, { booking }));
    assert.match(html, /Internal note/);
    assert.match(html, /Delivery at the pier/);
    assert.match(html, />Complete</);
    assert.doesNotMatch(
        html,
        /448877|337766|Final price|Average per rental day|Approve|Reject booking|Extend rental/,
    );
    booking.actions.complete = false;
    const closed = await renderToString(vue.createSSRApp(review, { booking }));
    assert.doesNotMatch(closed, />Complete</);
});
