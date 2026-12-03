import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url),
    vue = require('vue'),
    ts = require('typescript');
const { parse, compileScript } = require('@vue/compiler-sfc');
const libSource = await readFile(
    new URL('../../resources/js/lib/pricingTools.ts', import.meta.url),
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
const source = await readFile(
    new URL(
        '../../resources/js/components/pricing/PricingRulesEditor.vue',
        import.meta.url,
    ),
    'utf8',
);
const compiled = compileScript(parse(source).descriptor, {
    id: 'pricing-record-regression',
    genDefaultAs: 'component',
});
let code = ts.transpileModule(compiled.content, {
    compilerOptions: {
        target: ts.ScriptTarget.ES2022,
        module: ts.ModuleKind.ESNext,
    },
}).outputText;
const key = '__c06PricingRulesMounted';
code = code.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) =>
        bindings.startsWith('{')
            ? `const ${bindings.replace(/\bas\b/g, ':')}=globalThis.${key}[${JSON.stringify(module)}];`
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

test('actual editor override triggers parent preview watch and survives JSON after PHP empty-map normalization', async () => {
    globalThis[key] = {
        vue,
        '@/lib/pricingTools': lib,
        '@/composables/useLocale': {
            useLocale: () => ({ t: (v) => v, locale: vue.ref('en') }),
        },
        '@/components/InputError.vue': {},
        '@/components/AdminSelect.vue': {},
        '@/components/ui/button': { Button: {} },
        '@/components/ui/input': { Input: {} },
    };
    let app;
    let stop;

    try {
        const component = (
            await import(
                'data:text/javascript;base64,' +
                    Buffer.from(code).toString('base64')
            )
        ).default;
        component.render = () => null;
        const wire = lib.defaultPricingSettings();
        wire.dayOverrides = [];
        const parent = vue.ref(lib.clonePricingSettings(wire));
        let previews = 0;
        stop = vue.watch(parent, () => previews++, { deep: true });
        app = renderer.createApp(component, {
            modelValue: parent.value,
            'onUpdate:modelValue': (value) => (parent.value = value),
        });
        const vm = app.mount({});
        vm.$.setupState.override(3, { target: { value: '1750' } });
        await vue.nextTick();
        assert.equal(previews, 1);
        assert.equal(
            JSON.parse(JSON.stringify(parent.value)).dayOverrides['high:3'],
            1750,
        );
        vm.$.setupState.override(40, { target: { value: '12000' } });
        await vue.nextTick();
        assert.equal(previews, 2);
        assert.equal(
            JSON.parse(JSON.stringify(parent.value)).dayOverrides['high:40'],
            12000,
        );
        assert.deepEqual(
            wire.dayOverrides,
            [],
            'incoming wire DTO stays unchanged',
        );
        vm.$.setupState.override(3, { target: { value: '' } });
        await vue.nextTick();
        assert.equal(previews, 3);
        assert.equal('high:3' in parent.value.dayOverrides, false);
        assert.equal(
            parent.value.dayOverrides['high:40'],
            12000,
            'clearing one override retains long-period values',
        );
    } finally {
        app?.unmount();
        stop?.();
        delete globalThis[key];
    }
});

test('settings clone preserves existing zero/long overrides, reactive copy independence and legacy null', () => {
    const wire = lib.defaultPricingSettings();
    wire.dayOverrides = { 'high:3': 0, 'low:40': 12345 };
    const original = vue.reactive(wire);
    const copy = lib.clonePricingSettings(original);
    assert.deepEqual(copy.dayOverrides, wire.dayOverrides);
    assert.equal(vue.isProxy(copy), false);
    copy.dayOverrides['high:3'] = 1750;
    copy.prefs.roundSteps.high[0] = 100;
    assert.equal(original.dayOverrides['high:3'], 0);
    assert.equal(original.prefs.roundSteps.high[0], 50);
    assert.equal(lib.clonePricingSettings(null), null);
    assert.equal(lib.clonePricingSettings(undefined), null);
    const oldArray = Object.assign([], { 'high:3': 1750, 'low:40': 12345 });
    const rescue = lib.clonePricingSettings({
        ...wire,
        dayOverrides: oldArray,
    });
    assert.deepEqual(
        rescue.dayOverrides,
        { 'high:3': 1750, 'low:40': 12345 },
        'normalize before JSON to preserve any already-entered string-key mapping',
    );
});
