import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import {
    coverCrop,
    fileProblem,
    FOOTER_PAGE_LABELS,
    focusFromPoint,
    SLOT_HINTS,
    SLOT_LABELS,
} from '../../resources/js/lib/websiteImages.ts';

const read = (path) =>
    readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

const MB = 1024 * 1024;

test('the browser refuses wrong types and big files before uploading', () => {
    const file = (name, type, size = MB) => ({ name, type, size });

    assert.equal(fileProblem(file('a.jpg', 'image/jpeg'), 10 * MB), null);
    assert.equal(fileProblem(file('a.png', 'image/png'), 10 * MB), null);
    assert.equal(fileProblem(file('a.webp', 'image/webp'), 10 * MB), null);
    // Some systems send no type at all; then the extension decides.
    assert.equal(fileProblem(file('a.JPEG', ''), 10 * MB), null);
    assert.equal(fileProblem(file('a.gif', 'image/gif'), 10 * MB), 'type');
    assert.equal(
        fileProblem(file('a.pdf', 'application/pdf'), 10 * MB),
        'type',
    );
    assert.equal(fileProblem(file('a.exe', ''), 10 * MB), 'type');
    assert.equal(
        fileProblem(file('a.jpg', 'image/jpeg', 11 * MB), 10 * MB),
        'size',
    );
    assert.equal(fileProblem(file('a.jpg', 'image/jpeg', 0), 10 * MB), 'size');
});

test('a click sets the focus point in whole percent inside the picture', () => {
    const rect = { left: 100, top: 50, width: 200, height: 100 };

    assert.deepEqual(focusFromPoint(rect, 200, 100), [50, 50]);
    assert.deepEqual(focusFromPoint(rect, 150, 75), [25, 25]);
    assert.deepEqual(focusFromPoint(rect, 0, 500), [0, 100]);
    assert.deepEqual(
        focusFromPoint({ left: 0, top: 0, width: 0, height: 0 }, 5, 5),
        [50, 50],
    );
});

test('the crop frames follow the server: fill the frame around the focus', () => {
    const wide = { width: 2400, height: 1000 };
    const phone = { width: 1080, height: 1500 };

    // A tall phone cut of a wide photo keeps the full height and a narrow strip.
    const centre = coverCrop(wide, phone, [50, 50]);
    assert.equal(centre.top, 0);
    assert.equal(centre.height, 100);
    assert.ok(Math.abs(centre.width - 30) < 0.01);
    assert.ok(Math.abs(centre.left - 35) < 0.01);

    // The strip moves with the focus but never leaves the picture.
    assert.equal(coverCrop(wide, phone, [0, 50]).left, 0);
    const right = coverCrop(wide, phone, [100, 50]);
    assert.ok(Math.abs(right.left + right.width - 100) < 0.01);

    // Same proportions: the whole picture.
    assert.deepEqual(
        coverCrop(
            { width: 1000, height: 500 },
            { width: 2000, height: 1000 },
            [10, 90],
        ),
        { left: 0, top: 0, width: 100, height: 100 },
    );
});

test('every server slot and footer page has a label in the admin panel', () => {
    const server = read('app/Domain/Website/WebsiteImages.php');
    const slots = server.slice(
        server.indexOf('public const SLOTS'),
        server.indexOf('public const FOOTER_CHOICES'),
    );
    const keys = [...slots.matchAll(/\n\s+'([a-zA-Z]+)' => \['fit'/g)].map(
        (match) => match[1],
    );

    assert.ok(keys.length >= 8, 'server lists the slots');

    for (const key of keys) {
        assert.ok(SLOT_LABELS[key], `${key} has a label`);
        assert.ok(SLOT_HINTS[key], `${key} has a hint`);
    }

    const footer = server.slice(
        server.indexOf('public const FOOTER_DEFAULTS'),
        server.indexOf('/** @var array{slots'),
    );
    const pages = [
        ...footer.matchAll(/'([a-z-]+)' => '(?:road|viewpoint)'/g),
    ].map((match) => match[1]);

    assert.deepEqual(Object.keys(FOOTER_PAGE_LABELS).sort(), pages.sort());
});

test('the design pages read pictures through WebsiteImages, never fixed paths', () => {
    for (const view of [
        'resources/views/website/v2/layout.blade.php',
        'resources/views/website/v2/home.blade.php',
        'resources/views/website/v2/terms.blade.php',
    ]) {
        const source = read(view);
        assert.doesNotMatch(
            source,
            /\/website\/images\/v2\/(?!trim-rs)/,
            `${view} uses no fixed design picture`,
        );
        assert.match(source, /\$images->src\(/);
    }

    const panel = read(
        'resources/js/components/website-design/WebsiteImagesPanel.vue',
    );
    assert.match(panel, /forceFormData: true/);
    assert.match(panel, /URL\.revokeObjectURL/);

    const editor = read('resources/js/pages/website-design/Edit.vue');
    assert.match(editor, /<WebsiteImagesPanel :images="images"/);
    assert.match(editor, /previewNonce/);
});
