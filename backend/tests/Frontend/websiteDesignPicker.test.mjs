import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const read = (path) =>
    readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('every part the preview can pick opens settings in the design editor', () => {
    const preview = read('resources/js/website/v2.ts');
    const editor = read('resources/js/pages/website-design/Edit.vue');
    const list = preview.slice(
        preview.indexOf('const PICK_TARGETS'),
        preview.indexOf('function pickTarget'),
    );
    const targets = [
        ...list.matchAll(/'[^']+',\s*'([a-zA-Z0-9]+)',?\s*\]/g),
    ].map((match) => match[1]);

    assert.ok(targets.length >= 10, 'preview lists the pickable parts');

    for (const target of targets) {
        assert.match(
            editor,
            new RegExp(`\\n\\s+${target}: \\{\\n\\s+label:`),
            `${target} has settings`,
        );
    }

    // While picking, a click is caught before links or other handlers see it.
    assert.match(
        preview,
        /event\.preventDefault\(\);\s*event\.stopPropagation\(\);/,
    );
    assert.match(preview, /\},\s*true,\s*\);/);
    assert.match(
        editor,
        /type: `\$\{PREVIEW_MESSAGE\}:pick`, on: picking\.value/,
    );
});
