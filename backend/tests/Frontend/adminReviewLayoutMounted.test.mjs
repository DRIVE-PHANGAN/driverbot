import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';

const backend = process.env.C06_REVIEW_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_REVIEW_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);
const require = createRequire(new URL('package.json', backend));
const vue = require('vue');
const { renderToString } = require('@vue/server-renderer');
const { parse, compileScript, compileTemplate } = require('@vue/compiler-sfc');
const ts = require('typescript');
const key = '__c06AdminReviewTemplate';
const wrapper = vue.defineComponent({
    inheritAttrs: false,
    setup:
        (_, { slots }) =>
        () =>
            slots.default?.(),
});
const button = vue.defineComponent({
    inheritAttrs: false,
    setup:
        (_, { attrs, slots }) =>
        () =>
            vue.h('button', attrs, slots.default?.()),
});
const input = vue.defineComponent({
    inheritAttrs: false,
    setup:
        (_, { attrs }) =>
        () =>
            vue.h('input', attrs),
});
const modules = {
    vue,
    '@/components/ui/button': { Button: button },
    '@/components/ui/input': { Input: input },
    '@/components/AdminDateInput.vue': { default: input },
    '@/components/InputError.vue': { default: wrapper },
    '@/components/bookings/BookingDailyAverage.vue': { default: wrapper },
    '@/composables/useAdminCapabilities': {
        useAdminCapabilities: () => ({ canExtendBookings: vue.ref(true) }),
    },
    '@inertiajs/vue3': {
        useForm(initial) {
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
                    throw Error('No financial POST in the pure template test');
                },
            });
        },
    },
};
globalThis[key] = modules;
function imports(code) {
    return code.replace(
        /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
        (_, bindings, module) =>
            bindings.startsWith('{')
                ? `const ${bindings.replace(/\bas\b/g, ':')}=globalThis.${key}[${JSON.stringify(module)}];`
                : `const ${bindings}=globalThis.${key}[${JSON.stringify(module)}].default;`,
    );
}
let evaluation = 0;
async function evaluate(source) {
    const code = imports(
        ts.transpileModule(source, {
            compilerOptions: {
                target: ts.ScriptTarget.ES2022,
                module: ts.ModuleKind.ESNext,
            },
        }).outputText,
    );

    return import(
        'data:text/javascript;base64,' +
            Buffer.from(code).toString('base64') +
            '#' +
            ++evaluation
    );
}
async function component(relative) {
    const candidate = process.env.C06_REVIEW_CANDIDATE_ROOT
        ? resolve(process.env.C06_REVIEW_CANDIDATE_ROOT, relative)
        : null;
    const source = await readFile(
        candidate && existsSync(candidate)
            ? candidate
            : new URL(relative, backend),
        'utf8',
    );
    const descriptor = parse(source).descriptor;
    const script = compileScript(descriptor, {
        id: relative,
        genDefaultAs: 'component',
    });
    const template = compileTemplate({
        id: relative,
        source: descriptor.template.content,
        filename: relative,
        compilerOptions: { bindingMetadata: script.bindings },
    });
    assert.deepEqual(template.errors, []);

    return (
        await evaluate(
            script.content +
                '\n' +
                template.code +
                '\ncomponent.render=render; export default component;',
        )
    ).default;
}
const actualLocale = await evaluate(
    await readFile(
        new URL('resources/js/composables/useLocale.ts', backend),
        'utf8',
    ),
);
modules['@/composables/useLocale'] = actualLocale;
const tools = await evaluate(
    await readFile(
        new URL('resources/js/lib/pricingTools.ts', backend),
        'utf8',
    ),
);
modules['@/lib/bookings'] = { formatMoney: (value) => String(value) };
modules['@/lib/utils'] = {
    cn: (...values) =>
        require('tailwind-merge').twMerge(require('clsx').clsx(values)),
};
modules['reka-ui'] = { DialogClose: wrapper };
const footer = await component(
    'resources/js/components/ui/dialog/DialogFooter.vue',
);
modules['@/components/ui/dialog'] = Object.fromEntries(
    [
        'Dialog',
        'DialogContent',
        'DialogDescription',
        'DialogHeader',
        'DialogTitle',
    ].map((name) => [name, wrapper]),
);
modules['@/components/ui/dialog'].DialogFooter = footer;
const months = [
    'high',
    'middle',
    'low',
    'high',
    'middle',
    'low',
    'high',
    'middle',
    'low',
    'high',
    'middle',
    'low',
];
const previous = {
    expected_state: 'a'.repeat(64),
    previous: { ends_on: '2026-11-10', return_time: '12:00', status: 'active' },
    base_snapshot: {
        id: 7,
        version: 1,
        final_total: 1650,
        total_days: 5,
        currency: 'THB',
    },
};

for (const locale of ['en', 'ru']) {
    test(`actual extension template keeps refresh separate from wrapping save actions (${locale})`, async () => {
        actualLocale.useLocale().locale.value = locale;
        const extension = await component(
            'resources/js/components/bookings/BookingExtension.vue',
        );
        const setup = extension.setup;
        const html = await renderToString(
            vue.h(
                {
                    ...extension,
                    setup(props, context) {
                        const state = setup(props, context);
                        state.begin();

                        return state;
                    },
                },
                {
                    booking: {
                        public_id: 'synthetic',
                        actions: { extend: true },
                        extension_context: previous,
                    },
                },
            ),
        );
        const refresh = html.indexOf('data-extension-refresh');
        const actions = html.indexOf('data-extension-save-actions');
        assert(refresh > 0 && actions > refresh);
        assert.match(
            html,
            /class="[^"]*min-w-0[^"]*space-y-4"[^>]*data-extension-form/,
        );
        assert.match(
            html,
            /class="[^"]*flex-col[^"]*sm:flex-col[^"]*"[^>]*data-extension-actions/,
        );
        assert.match(
            html,
            /class="[^"]*w-full[^"]*whitespace-normal[^"]*"[^>]*data-extension-refresh/,
        );
        assert.match(
            html,
            /class="[^"]*flex-wrap[^"]*"[^>]*data-extension-save-actions/,
        );
        const t = actualLocale.useLocale().t;
        assert(html.includes(t('Refresh and review current booking')));
        assert(html.indexOf(t('Cancel'), actions) > actions);
        assert(html.indexOf(t('Save extension'), actions) > actions);
        assert(
            html.includes('1650'),
            'agreed amount remains in the actual template',
        );
    });
    test(`actual review request renders month-season pairs for presets and vehicles (${locale})`, async () => {
        actualLocale.useLocale().locale.value = locale;
        const original = {
            presets: [
                {
                    id: 1,
                    name: 'Synthetic individual',
                    stored_calendar: [...months],
                },
            ],
            vehicles: [
                {
                    id: 2,
                    name: 'Synthetic legacy',
                    stored_calendar: ['low', 'invalid'],
                },
            ],
        };
        const retained = JSON.stringify(original);
        const calls = [];
        modules['@/lib/pricingTools'] = {
            ...tools,
            pricingRequest: async (url, method = 'GET', body) => {
                calls.push({ url, method, body });

                if (method === 'GET') {
                    return {
                        calendar: {
                            months: [...months],
                            revision: 'a'.repeat(64),
                            active: false,
                        },
                    };
                }

                assert.equal(url, '/pricing-presets/season-calendar/preview');
                assert.equal(method, 'POST');

                return {
                    data: {
                        expected_state: 'b'.repeat(64),
                        updated_presets: 1,
                        updated_vehicles: 1,
                        legacy_vehicles: 1,
                        divergent_calendars: original,
                    },
                };
            },
        };
        const calendar = await component(
            'resources/js/components/pricing/PricingSeasonMonths.vue',
        );
        const setup = calendar.setup;
        const html = await renderToString(
            vue.h({
                ...calendar,
                async setup(props, context) {
                    const state = setup(props, context);
                    await state.loadCalendar();
                    await state.review();

                    return state;
                },
            }),
        );
        assert.deepEqual(
            calls.map((c) => c.method),
            ['GET', 'POST'],
        );
        assert.equal(calls[1].body.calendar.length, 12);
        assert.equal((html.match(/data-retained-calendar/g) ?? []).length, 2);
        const sections = [
            ...html.matchAll(
                /<section[^>]*data-retained-calendar[^>]*>([\s\S]*?)<\/section>/g,
            ),
        ].map((match) => match[1]);
        assert.equal(sections.length, 2);
        const t = actualLocale.useLocale().t;

        for (const section of sections) {
            assert.equal((section.match(/<dt\b/g) ?? []).length, 12);
            assert.equal((section.match(/<dd\b/g) ?? []).length, 12);

            for (let index = 0; index < 12; index++) {
                const name = new Intl.DateTimeFormat(
                    locale === 'ru' ? 'ru-RU' : 'en-US',
                    { month: 'long', timeZone: 'UTC' },
                ).format(new Date(Date.UTC(2026, index, 1)));
                assert(section.includes(name));
            }
        }

        assert(
            sections[0].includes(t('Preset')) &&
                sections[0].includes('Synthetic individual'),
        );
        assert(
            sections[1].includes(t('Vehicle')) &&
                sections[1].includes('Synthetic legacy'),
        );

        for (const label of Object.values(tools.pricingSeasonLabels)) {
            assert(sections[0].includes(t(label)));
        }

        assert(
            sections[1].includes(t('Not set')),
            'invalid or absent historical values are not invented',
        );
        assert(!sections[1].includes('invalid'));
        assert(
            !html.includes('[&quot;high&quot;') && !html.includes('["high"'),
        );
        assert.equal(
            JSON.stringify(original),
            retained,
            'review display never changes archived values',
        );
    });
}
