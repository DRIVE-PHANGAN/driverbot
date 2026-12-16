import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import test from 'node:test';

const backend = new URL('../../', import.meta.url);
const require = createRequire(new URL('package.json', backend));
const vue = require('vue');
const ts = require('typescript');
const { parse, compileScript } = require('@vue/compiler-sfc');
const { baseParse } = require('@vue/compiler-dom');
const source = await readFile(
    new URL('resources/js/pages/website-admin/cards/Edit.vue', backend),
    'utf8',
);
const library = await readFile(
    new URL('resources/js/lib/websiteCms.ts', backend),
    'utf8',
);
const transpile = (value) =>
    ts.transpileModule(value, {
        compilerOptions: {
            target: ts.ScriptTarget.ES2022,
            module: ts.ModuleKind.ESNext,
        },
    }).outputText;
const lib = await import(
    'data:text/javascript;base64,' +
        Buffer.from(transpile(library)).toString('base64')
);
const bindingsKey = '__ui020CmsEditor';
let code = transpile(
    compileScript(parse(source).descriptor, {
        id: 'ui020-cms',
        genDefaultAs: 'component',
    }).content,
);
code = code.replace(
    /import\s+([\s\S]*?)\s+from\s+['"]([^'"]+)['"];?/g,
    (_, bindings, module) =>
        bindings.startsWith('{')
            ? `const ${bindings.replace(/\bas\b/g, ':')}=globalThis.${bindingsKey}[${JSON.stringify(module)}]??{};`
            : `const ${bindings}=globalThis.${bindingsKey}[${JSON.stringify(module)}]?.default??{};`,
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
const content = () => ({
    schema_version: 1,
    title: lib.emptyLocaleText(),
    summary: lib.emptyLocaleText(),
    meta_title: lib.emptyLocaleText(),
    meta_description: lib.emptyLocaleText(),
    image_alt: lib.emptyLocaleText(),
});
let serial = 0;
async function mount() {
    const calls = [];
    const useForm = (key, values) => {
        const defaults = structuredClone(values ?? key);
        const fields = Object.keys(defaults);
        const form = vue.reactive({
            ...structuredClone(defaults),
            processing: false,
            errors: {},
        });
        let transform = (data) => data;
        const send = (method, url, options) => {
            form.processing = true;
            calls.push({
                method,
                url,
                options,
                form,
                data: transform(
                    Object.fromEntries(
                        fields.map((field) => [field, form[field]]),
                    ),
                ),
            });
        };
        Object.assign(form, {
            transform(callback) {
                transform = callback;

                return form;
            },
            post(url, options) {
                send('POST', url, options);
            },
            delete(url, options) {
                send('DELETE', url, options);
            },
            reset() {
                for (const field of fields) {
                    form[field] = structuredClone(defaults[field]);
                }
            },
            clearErrors() {
                form.errors = {};
            },
        });

        return form;
    };
    globalThis[bindingsKey] = {
        vue,
        '@inertiajs/vue3': { useForm },
        '@/lib/websiteCms': lib,
        '@/composables/useAdminCapabilities': {
            useAdminCapabilities: () => ({ canDeleteRecords: vue.ref(true) }),
        },
        '@/composables/useWebsiteCms': {
            useWebsiteCms: () => ({
                ct: (value) => value,
                locale: vue.ref('en'),
            }),
        },
    };
    const component = (
        await import(
            'data:text/javascript;base64,' +
                Buffer.from(code + '\n// mount ' + ++serial).toString('base64')
        )
    ).default;
    component.render = () => null;
    const props = {
        vehicle: {
            id: 42,
            name: 'Synthetic CMS scooter',
            inventory_code: null,
            type: 'scooter',
            year: 2019,
            fleet_eligible: true,
            fleet_url: '/vehicles/42/edit',
        },
        profile: {
            revision: 4,
            published_revision: 3,
            published_at: '2026-11-09T00:00:00Z',
            draft: { ...content(), cover_asset_id: 'old-cover' },
            published: content(),
        },
        media: [],
        locales: ['en', 'ru', 'uk'],
        limits: {
            max_bytes: 8388608,
            max_pixels: 8000000,
            max_dimension: 4096,
        },
        capabilities: { edit: true, publish: true },
        actions: {
            draft: '/website/cards/42/draft',
            publish: '/website/cards/42/publish',
            unpublish: '/website/cards/42/unpublish',
            upload: '/website/cards/42/media',
            preview: { en: '/website/cards/42/preview/en' },
        },
    };
    const app = renderer.createApp(component, props);
    const vm = app.mount({});

    return {
        app,
        state: vm.$.setupState,
        props,
        calls,
        finish(call, mutate) {
            mutate?.();
            call.form.processing = false;
            call.options.onSuccess?.();
        },
    };
}

// Actual Vue setup and form callbacks execute. Transport and rendering boundaries
// are doubled; real upload/native file selection/preview are browser acceptance.
test('successful upload clears the native file input without replacing an unsaved draft or publishing', async () => {
    const h = await mount();

    try {
        const input = { value: 'selected-file' };
        h.state.uploadInput = input;
        h.state.form.content.title.en = 'Unsaved title';
        h.state.upload.media = { name: 'cover.png', type: 'image/png' };
        h.state.upload.kind = 'artwork';
        h.state.upload.alt_text.en = 'Blue synthetic scooter';
        h.state.sendUpload();
        assert.equal(h.calls.length, 1);
        assert.equal(h.calls[0].url, '/website/cards/42/media');
        assert.equal(h.calls[0].options.forceFormData, true);
        assert.equal(h.calls[0].data.kind, 'artwork');
        assert.deepEqual(h.calls[0].data.alt_text, {
            en: 'Blue synthetic scooter',
        });
        assert.equal(h.state.processing, true);
        h.finish(h.calls[0], () => h.props.media.push({ id: 'new-cover' }));
        assert.equal(input.value, '');
        assert.equal(h.state.upload.media, null);
        assert.equal(h.state.uploadComplete, true);
        assert.equal(h.state.form.cover_asset_id, 'old-cover');
        assert.equal(h.state.form.content.title.en, 'Unsaved title');
        assert.equal(h.state.dirty, true);
        assert.equal(
            h.calls.length,
            1,
            'Uploading never silently saves or publishes',
        );
    } finally {
        h.app.unmount();
        delete globalThis[bindingsKey];
    }
});

test('failed upload retains the file and draft so the administrator can correct and retry', async () => {
    const h = await mount();

    try {
        const input = { value: 'selected-file' };
        h.state.uploadInput = input;
        h.state.upload.media = { name: 'cover.png' };
        h.state.upload.kind = 'photo';
        h.state.sendUpload();
        h.calls[0].form.processing = false;
        h.calls[0].form.errors = { media: 'Synthetic invalid upload' };
        assert.equal(input.value, 'selected-file');
        assert.equal(h.state.upload.media.name, 'cover.png');
        assert.equal(h.state.uploadComplete, false);
        assert.equal(h.state.form.cover_asset_id, 'old-cover');
        assert.equal(h.state.form.expected_revision, 4);
    } finally {
        h.app.unmount();
        delete globalThis[bindingsKey];
    }
});

test('saving an explicit cover choice captures the revision and updates only after the server succeeds', async () => {
    const h = await mount();

    try {
        assert.equal(h.state.hasTitle, false);
        h.state.form.cover_asset_id = 'new-cover';
        h.state.form.content.title.en = 'Real vehicle name';
        assert.equal(h.state.hasTitle, true);
        h.state.save();
        const request = h.calls[0];
        assert.equal(request.url, '/website/cards/42/draft');
        assert.equal(request.data.expected_revision, 4);
        assert.equal(request.data.cover_asset_id, 'new-cover');
        assert.deepEqual(request.data.content.title, {
            en: 'Real vehicle name',
        });
        assert.equal(h.state.dirty, true);
        h.finish(request, () => {
            h.props.profile.revision = 5;
            h.props.profile.draft = {
                ...content(),
                title: { en: 'Real vehicle name', ru: '', uk: '' },
                cover_asset_id: 'new-cover',
            };
        });
        assert.equal(h.state.form.expected_revision, 5);
        assert.equal(h.state.dirty, false);
        h.state.publish('publish');
        assert.equal(h.calls[1].url, '/website/cards/42/publish');
        assert.equal(h.calls[1].data.expected_revision, 5);
    } finally {
        h.app.unmount();
        delete globalThis[bindingsKey];
    }
});

test('cover removal remains explicit null and does not mutate the saved snapshot on a rejected draft', async () => {
    const h = await mount();

    try {
        h.state.form.cover_asset_id = null;
        h.state.save();
        assert.equal(h.calls[0].data.cover_asset_id, null);
        h.calls[0].form.processing = false;
        h.calls[0].form.errors = { revision: 'Synthetic stale revision' };
        assert.equal(h.state.saved.cover_asset_id, 'old-cover');
        assert.equal(h.state.form.cover_asset_id, null);
        assert.equal(h.state.dirty, true);
        assert.equal(h.state.form.expected_revision, 4);
    } finally {
        h.app.unmount();
        delete globalThis[bindingsKey];
    }
});

test('the rendered file control is native and upload precedes the explicit cover selection', () => {
    const ast = baseParse(parse(source).descriptor.template.content);
    const elements = [];
    const walk = (node) => {
        if (node.type === 1) {
            elements.push(node);
        }

        node.children?.forEach(walk);
    };
    walk(ast);
    const attr = (node, name) =>
        node.props.find((prop) => prop.type === 6 && prop.name === name)?.value
            ?.content;
    const file = elements.find((node) => attr(node, 'type') === 'file');
    assert.equal(
        file?.tag,
        'input',
        'A generic v-model text Input is not a file input ref',
    );
    assert.equal(attr(file, 'ref'), 'uploadInput');
    assert.equal(
        file.props.some((prop) => prop.type === 7 && prop.name === 'model'),
        false,
    );
    const upload = elements.find((node) =>
        node.props.some(
            (prop) => prop.type === 6 && prop.name === 'data-cms-upload',
        ),
    );
    const choice = elements.find(
        (node) => attr(node, 'data-cms-cover-choice') === 'fleet',
    );
    assert.ok(
        upload.loc.start.offset < choice.loc.start.offset,
        'After upload the administrator continues down to the choices',
    );
});
