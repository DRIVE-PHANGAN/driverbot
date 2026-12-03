import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const read = (path) =>
    readFile(new URL(`../../${path}`, import.meta.url), 'utf8');
const phone = await read('resources/js/website/phone.ts');
const partial = await read(
    'resources/views/website/partials/booking-contacts.blade.php',
);

test('booking quote setup allows modern contact and date changes without legacy contact fields', async () => {
    const app = await read('resources/js/website/app.ts');
    // Exercise the actual initializer without booting unrelated page features.
    const initializer = app.slice(
        app.indexOf('function setupQuotes()'),
        app.indexOf('function initializeCalendar('),
    );
    const listeners = new Map();
    const input = () => ({ value: '2027-01-10', addEventListener() {} });
    const start = input();
    const end = input();
    const button = { textContent: 'Check', addEventListener() {} };
    const fields = new Map([
        ['[data-quote-button], [data-booking-quote]', button],
        ['[data-start-date]', start],
        ['[data-end-date]', end],
    ]);
    const form = {
        querySelector: (selector) => fields.get(selector) ?? null,
        hasAttribute: () => false,
        addEventListener(type, listener) {
            const registered = listeners.get(type) ?? [];
            registered.push(listener);
            listeners.set(type, registered);
        },
    };
    runInNewContext(`${stripTypeScriptTypes(initializer)}; setupQuotes();`, {
        document: {
            querySelector: (selector) =>
                selector.includes('[data-booking-form]')
                    ? form
                    : selector === '[data-quote-result]'
                      ? {}
                      : null,
        },
        window: { addEventListener() {} },
    });

    for (const name of [
        'phone',
        'phone_country',
        'preferred_contact_channel',
        'starts_on',
        'ends_on',
    ]) {
        assert.doesNotThrow(() => {
            for (const listener of listeners.get('change') ?? []) {
                listener({ target: { name } });
            }
        }, `${name} changes must not dereference the removed legacy contact input`);
    }
});

test('phone inputs preserve raw national/international text and country data comes from the server', () => {
    assert.match(partial, /name="phone" type="tel" inputmode="tel"/);
    assert.match(partial, /PhoneNumberService::class/);
    assert.match(
        partial,
        /old\('phone_country', \$phoneDefaultCountry \?\? 'TH'\)/,
    );
    assert.doesNotMatch(
        phone,
        /geolocation|replace\(|parseInt\(|normalizePhone|dialCode\s*\+/,
    );
    assert.doesNotMatch(partial, /<select\b/);
});

test('country listbox supports keyboard dismissal and Tab advance without trapping focus', () => {
    assert.match(partial, /role="listbox"/);
    assert.match(phone, /aria-activedescendant/);
    assert.match(phone, /event\.key === 'Escape'/);
    assert.match(phone, /event\.key === 'Tab'/);
    assert.match(phone, /\['Enter', ' '\]/);
    assert.match(phone, /\['ArrowDown', 'ArrowUp', 'Home', 'End'\]/);
    assert.match(phone, /pointerdown/);
    assert.match(phone, /focusout/);
});

test('picker viewport listeners clean up on close and motion respects accessibility preferences', async () => {
    assert.match(phone, /removeEventListener\('resize', positionPanel\)/);
    assert.match(phone, /removeEventListener\('scroll', positionPanel/);
    assert.match(phone, /visualViewport/);
    const css = await read('resources/css/phone.css');
    assert.match(css, /350ms/);
    assert.match(css, /prefers-reduced-motion: reduce/);
    assert.match(css, /@media \(max-width: 360px\)/);
});

test('WhatsApp is a separately entered optional field and preferred channel follows provided contacts', () => {
    assert.match(partial, /name="whatsapp" type="tel"/);
    assert.match(partial, /name="preferred_contact_channel"/);
    assert.match(
        phone,
        /radio\.value !== 'phone' && !field\?\.value\.trim\(\)/,
    );
    assert.match(phone, /checked\?\.disabled/);
});

test('success links are configured channels only, without request tokens or fake anchors', async () => {
    const recommendation = await read(
        'resources/views/website/partials/request-contact-recommendation.blade.php',
    );
    assert.match(recommendation, /\$website\['contacts'\]/);
    assert.match(recommendation, /\['t\.me', 'telegram\.me'\]/);
    assert.match(
        recommendation,
        /\['wa\.me', 'api\.whatsapp\.com', 'www\.whatsapp\.com'\]/,
    );
    assert.doesNotMatch(recommendation, /href="#"|reference|session|token/);
    assert.match(recommendation, /request_contact_unavailable/);
});
