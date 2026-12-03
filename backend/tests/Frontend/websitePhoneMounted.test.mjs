import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import { resolve } from 'node:path';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = await readFile(
    process.env.C06_PHONE_SOURCE
        ? resolve(process.env.C06_PHONE_SOURCE)
        : new URL('../../resources/js/website/phone.ts', import.meta.url),
    'utf8',
);

// Actual production initializer; only the browser boundary is doubled. The
// transient BODY/microtask-before-focusin order below is from root's retained
// native Chromium/WebKit touch traces, not a claim of native browser execution.
class Element {
    listeners = new Map();
    attributes = new Map();
    dataset = {};
    hidden = false;
    inert = false;
    value = '';
    textContent = '';
    scrollTop = 0;
    rect = { left: 35, top: 844, bottom: 892, height: 48 };
    style = { setProperty() {} };
    addEventListener(type, callback) {
        this.listeners.set(type, [
            ...(this.listeners.get(type) ?? []),
            callback,
        ]);
    }
    dispatchEvent(event) {
        event.target ??= this;
        const route = [this];

        for (
            let parent = event.bubbles ? this.parent : null;
            parent;
            parent = parent.parent
        ) {
            route.push(parent);
        }

        for (const node of route) {
            for (const callback of node.listeners.get(event.type) ?? []) {
                callback(event);
            }

            if (event.stopped) {
                break;
            }
        }
    }
    setAttribute(key, value) {
        this.attributes.set(key, value);
    }
    getAttribute(key) {
        return this.attributes.get(key) ?? null;
    }
    removeAttribute(key) {
        this.attributes.delete(key);

        if (key.startsWith('data-')) {
            delete this.dataset[
                key.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())
            ];
        }
    }
    contains(node) {
        for (; node; node = node.parent) {
            if (node === this) {
                return true;
            }
        }

        return false;
    }
    getBoundingClientRect() {
        return this.rect;
    }
    focus(options) {
        this.document.activeElement = this;
        this.focusOptions = options;
    }
    click() {
        this.dispatchEvent({ type: 'click', bubbles: true });
    }
}
function event(type, fields = {}) {
    return {
        type,
        bubbles: true,
        defaultPrevented: false,
        ...fields,
        preventDefault() {
            this.defaultPrevented = true;
        },
        stopPropagation() {
            this.stopped = true;
        },
    };
}
function mount(reduced = false) {
    const document = new Element();
    document.body = new Element();
    document.activeElement = document.body;
    const container = new Element();
    container.parent = document;
    const node = (parent = container) => {
        const value = new Element();
        value.parent = parent;
        value.document = document;

        return value;
    };
    const trigger = node(),
        panel = node(),
        search = node(panel),
        value = node();
    const selected = node(),
        selectedName = node(),
        empty = node(panel),
        list = node(panel);
    panel.hidden = true;
    panel.rect = { left: 34, top: 681, bottom: 836, height: 155 };
    list.rect = { top: 777, bottom: 823 };
    value.value = 'TH';
    selected.textContent = 'TH +66';
    const options = ['TH', 'GB'].map((country) => {
        const option = node(list);
        Object.assign(option.dataset, {
            country,
            dialCode: country === 'TH' ? '+66' : '+44',
            countryLabel: country === 'TH' ? 'Thailand' : 'United Kingdom',
        });
        option.id = 'country-' + country;
        option.rect = { top: 777, bottom: 823 };
        option.setAttribute('aria-selected', String(country === 'TH'));

        return option;
    });
    const selectors = new Map([
        ['[data-phone-country-trigger]', trigger],
        ['[data-phone-country-panel]', panel],
        ['[data-phone-country-search]', search],
        ['[data-phone-country-value]', value],
        ['[data-phone-country-selected]', selected],
        ['[data-phone-country-name]', selectedName],
        ['[data-phone-country-empty]', empty],
        ['[data-phone-country-list]', list],
    ]);
    container.querySelector = (selector) => selectors.get(selector) ?? null;
    container.querySelectorAll = () => options;
    document.querySelectorAll = (selector) =>
        selector === '[data-phone-country]' ? [container] : [];
    const outside = node(document);
    const microtasks = [],
        frames = [],
        closing = new Map();
    let timer = 0;
    const flushMicrotasks = () => {
        while (microtasks.length) {
            microtasks.shift()();
        }
    };
    const changes = [];
    value.addEventListener('change', () => changes.push(value.value));
    const window = {
        innerWidth: 390,
        innerHeight: 900,
        addEventListener() {},
        removeEventListener() {},
        matchMedia: () => ({ matches: reduced }),
    };
    runInNewContext(
        `${stripTypeScriptTypes(source.replace('export function', 'function'))}; setupPhoneControls();`,
        {
            document,
            window,
            Node: Element,
            Event: class {
                constructor(type, fields) {
                    Object.assign(this, { type }, fields);
                }
            },
            queueMicrotask: (callback) => microtasks.push(callback),
            requestAnimationFrame: (callback) => frames.push(callback),
            setTimeout: (callback, delay) => {
                closing.set(++timer, { callback, delay });

                return timer;
            },
            clearTimeout: (id) => closing.delete(id),
        },
    );
    const open = () => {
        trigger.click();

        while (frames.length) {
            frames.shift()();
        }

        search.value = 'GB';
        search.dispatchEvent(event('input'));
        assert.equal(options[0].hidden, true);
        assert.equal(options[1].hidden, false);
    };
    const transfer = (
        destination,
        relatedTarget = destination,
        settleBeforeCheckpoint = false,
    ) => {
        const from = document.activeElement;
        document.activeElement = document.body;
        from.dispatchEvent(event('focusout', { relatedTarget }));

        if (settleBeforeCheckpoint) {
            document.activeElement = destination;
        }

        flushMicrotasks();

        if (!panel.inert || !container.contains(destination)) {
            document.activeElement = destination;
        }
    };
    const key = (key) => {
        const e = event('keydown', { key });
        document.activeElement.dispatchEvent(e);

        return e;
    };

    return {
        document,
        container,
        panel,
        trigger,
        search,
        value,
        selected,
        selectedName,
        options,
        outside,
        changes,
        closing,
        open,
        transfer,
        key,
        flushMicrotasks,
    };
}

for (const reduced of [false, true]) {
    test(`real traced touch focus transition preserves GB until its click, then national-phone focus (reduced=${reduced})`, () => {
        const ui = mount(reduced);
        ui.open();
        const gb = ui.options[1];
        gb.dispatchEvent(event('pointerdown', { pointerType: 'touch' }));
        gb.dispatchEvent(event('pointerup', { pointerType: 'touch' }));
        gb.dispatchEvent(event('mousedown'));
        // Native trace: relatedTarget is GB but activeElement is still BODY at
        // the microtask checkpoint, before GB focusin/mouseup/click can finish.
        ui.transfer(gb);
        assert.equal(
            ui.panel.inert,
            false,
            'internal focus transfer must not inert the native click target',
        );
        assert.equal(ui.trigger.getAttribute('aria-expanded'), 'true');
        // An inert overlay retargets native pointer events to the underlay.
        const nativeTarget = ui.panel.inert ? ui.outside : gb;
        nativeTarget.dispatchEvent(event('mouseup'));
        nativeTarget.click();
        assert.equal(ui.value.value, 'GB');
        assert.equal(ui.selected.textContent, 'GB +44');
        assert.equal(ui.selectedName.textContent, 'United Kingdom');
        assert.equal(gb.getAttribute('aria-selected'), 'true');
        assert.equal(ui.options[0].getAttribute('aria-selected'), 'false');
        assert.deepEqual(ui.changes, ['GB']);
        assert.equal(ui.panel.inert, true);
        assert.equal(ui.trigger.getAttribute('aria-expanded'), 'false');
        assert.equal(ui.document.activeElement === ui.trigger, true);
        assert.equal([...ui.closing.values()][0].delay, reduced ? 0 : 350);
        assert.equal(ui.panel.hidden, false);
        [...ui.closing.values()][0].callback();
        assert.equal(ui.panel.hidden, true);
        ui.outside.focus();
        ui.flushMicrotasks();
        assert.equal(
            ui.value.value,
            'GB',
            'the next telephone focus does not replace country',
        );
    });
}

test('external focus with relatedTarget still dismisses without selecting', () => {
    const ui = mount();
    ui.open();
    ui.transfer(ui.outside);
    assert.equal(ui.panel.inert, true);
    assert.equal(ui.value.value, 'TH');
    assert.deepEqual(ui.changes, []);
});

test('null relatedTarget keeps the original settled-focus fallback for inside and outside', () => {
    for (const inside of [false, true]) {
        const ui = mount();
        ui.open();
        ui.transfer(inside ? ui.options[1] : ui.outside, null, true);
        assert.equal(ui.panel.inert, !inside);
        assert.equal(ui.value.value, 'TH');
    }
});

test('keyboard Enter still selects once, Escape and Tab still dismiss and preserve propagation rules', () => {
    const entered = mount();
    entered.open();
    assert.equal(entered.key('Enter').defaultPrevented, true);
    assert.equal(entered.value.value, 'GB');
    assert.deepEqual(entered.changes, ['GB']);

    for (const key of ['Escape', 'Tab']) {
        const ui = mount();
        ui.open();
        const e = ui.key(key);
        assert.equal(ui.panel.inert, true);
        assert.equal(ui.document.activeElement === ui.trigger, true);
        assert.equal(ui.value.value, 'TH');
        assert.equal(e.defaultPrevented, key === 'Escape');
        assert.equal(Boolean(e.stopped), key === 'Escape');
    }
});

test('outside pointer still dismisses before any country selection', () => {
    const ui = mount();
    ui.open();
    ui.outside.dispatchEvent(event('pointerdown', { pointerType: 'touch' }));
    assert.equal(ui.panel.inert, true);
    assert.equal(ui.value.value, 'TH');
    assert.deepEqual(ui.changes, []);
});
