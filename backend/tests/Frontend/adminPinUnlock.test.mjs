import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const read = (path) =>
    readFile(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8');

const pinUnlock = await read('components/PinUnlock.vue');
const managePin = await read('components/ManagePin.vue');
const login = await read('pages/auth/Login.vue');
const locale = await read('composables/useLocale.ts');

test('the PIN keypad has every digit, Face ID, erase and the password fallback', () => {
    for (let digit = 0; digit <= 9; digit++) {
        assert.match(
            pinUnlock,
            digit === 0
                ? /data-test="pin-key-0"/
                : new RegExp(`digit: '${digit}'`),
        );
    }

    assert.match(pinUnlock, /const PIN_LENGTH = 8;/);
    assert.match(pinUnlock, /data-test="pin-face-id"/);
    assert.match(pinUnlock, /data-test="pin-use-password"/);
    assert.match(pinUnlock, /usePasskeyVerify/);
    assert.match(pinUnlock, /pinLogin\.url\(\)/);
    assert.match(login, /<PinUnlock/);
    assert.match(login, /data-test="use-pin"/);
});

test('the PIN screens stay CSP-safe: no inline style attributes or v-html', () => {
    for (const source of [pinUnlock, managePin]) {
        assert.doesNotMatch(source, /\sstyle="/);
        assert.doesNotMatch(source, /:style=/);
        assert.doesNotMatch(source, /v-html/);
    }
});

test('every PIN text has a Russian translation', () => {
    const keys = new Set();

    for (const source of [pinUnlock, managePin, login]) {
        for (const match of source.matchAll(/\bt\(\s*'([^']+)'/g)) {
            keys.add(match[1]);
        }
    }

    assert.ok(keys.size > 20);

    for (const key of keys) {
        const quoted = key.replaceAll(/[.*+?^${}()|[\]\\]/g, '\\$&');
        assert.match(
            locale,
            new RegExp(`(^|\\s)('${quoted}'|${quoted}):`, 'm'),
            `Missing Russian text for "${key}"`,
        );
    }
});
