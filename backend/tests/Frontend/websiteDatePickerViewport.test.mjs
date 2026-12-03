import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = await readFile(
    process.env.C06_DATE_PICKER_SOURCE
        ? resolve(process.env.C06_DATE_PICKER_SOURCE)
        : new URL('../../resources/js/website/datePicker.ts', import.meta.url),
    'utf8',
);
const backend = process.env.C06_CALENDAR_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_CALENDAR_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);

// Mount the actual initializer with only the browser layout/event boundary
// doubled. Native pointer visibility and CSS layout remain browser acceptance.
class Element {
    listeners = new Map();
    attributes = new Map();
    style = {};
    dataset = {};
    hidden = false;
    inert = false;
    open = false;
    clientLeft = 0;
    clientTop = 0;
    scrollLeft = 0;
    scrollTop = 0;
    rect = { left: 16, top: 400, bottom: 560 };
    classes = new Set();
    classList = {
        add: (name) => this.classes.add(name),
        remove: (name) => this.classes.delete(name),
        toggle: (name, force) => {
            if (force) {
                this.classes.add(name);
            } else {
                this.classes.delete(name);
            }
        },
    };
    addEventListener(type, callback) {
        this.listeners.set(type, [
            ...(this.listeners.get(type) ?? []),
            callback,
        ]);
    }
    dispatchEvent(event) {
        for (const callback of this.listeners.get(event.type) ?? []) {
            callback(event);
        }
    }
    click() {
        this.dispatchEvent({ type: 'click' });
    }
    focus() {
        this.focused = true;
    }
    setAttribute(key, value) {
        this.attributes.set(key, value);
    }
    getAttribute(key) {
        return this.attributes.get(key) ?? null;
    }
    toggleAttribute(key, enabled) {
        if (enabled) {
            this.attributes.set(key, '');
        } else {
            this.attributes.delete(key);
        }
    }
    getBoundingClientRect() {
        return this.rect;
    }
    querySelector() {
        return null;
    }
    contains(node) {
        return node === this;
    }
}

function mount({
    width = 390,
    height = 900,
    reduced = false,
    visual = false,
} = {}) {
    const wrapper = new Element();
    const popup = new Element();
    popup.hidden = true;
    popup.id = 'picker';
    popup.naturalHeight = 470;
    let popupRectReads = 0;
    popup.getBoundingClientRect = () => {
        popupRectReads++;

        return {
            width: popup.offsetWidth,
            height: popup.offsetHeight,
            top: 532,
        };
    };
    Object.defineProperties(popup, {
        offsetWidth: {
            get: () =>
                Math.min(
                    420,
                    width - 32,
                    parseFloat(popup.style.maxWidth) || Infinity,
                ),
        },
        offsetHeight: {
            get: () =>
                Math.min(
                    popup.naturalHeight,
                    parseFloat(popup.style.maxHeight) || Infinity,
                ),
        },
    });
    const calendar = new Element();
    const closeButton = new Element();
    closeButton.parentElement = popup;
    popup.parentElement = wrapper;
    popup.querySelector = (selector) =>
        selector === '[data-availability-calendar]'
            ? calendar
            : selector === '[data-date-close]'
              ? closeButton
              : null;
    const inputs = ['start', 'end'].map((id) => {
        const input = new Element();
        input.id = id;
        input.value = '';
        input.validity = { valid: true };
        input.after = () => {};

        return input;
    });
    wrapper.querySelector = (selector) =>
        selector === '[data-date-popover]' ? popup : null;
    wrapper.querySelectorAll = () => inputs;
    const buttons = [];
    const document = new Element();
    document.documentElement = new Element();
    document.querySelector = () => (popup.open ? popup : null);
    closeButton.focus = () => {
        document.activeElement = closeButton;
    };
    // Native dialog owns focus and makes the rest of the document inert. The
    // actual browser acceptance proves the native trap, not this boundary model.
    popup.showModal = () => {
        popup.open = true;
        closeButton.focus();
    };
    popup.close = () => {
        popup.open = false;
    };
    document.body = new Element();
    document.body.parentElement = document;
    document.activeElement = document.body;
    document.querySelectorAll = (selector) =>
        selector === '[data-date-picker]' ? [wrapper] : [];
    document.createElement = () => {
        const button = new Element();
        button.rect = { left: 16, top: 440, bottom: 488 };
        button.parentElement = wrapper;
        button.focus = (options) => {
            button.focused = true;
            button.focusOptions = options;
            document.activeElement = button;
        };
        buttons.push(button);

        return button;
    };
    const window = new Element();
    window.innerWidth = width;
    window.innerHeight = height;
    window.scrollY = 123;
    window.matchMedia = () => ({ matches: reduced });

    if (visual) {
        window.visualViewport = new Element();
        Object.assign(window.visualViewport, {
            width,
            height,
            offsetLeft: 0,
            offsetTop: 0,
        });
    }

    const frames = new Map();
    const timeouts = new Map();
    const observed = [];
    let sequence = 0;
    let observerCallback;
    const requestAnimationFrame = (callback) => {
        frames.set(++sequence, callback);

        return sequence;
    };
    runInNewContext(
        `${stripTypeScriptTypes(source.replace(/^import[^;]+;\s*/, '').replace('export function', 'function'))}; setupDatePickers('en', key => key);`,
        {
            document,
            window,
            Node: Element,
            HTMLElement: Element,
            Event,
            calendarDateLabel: (value) => value,
            requestAnimationFrame,
            cancelAnimationFrame: (id) => frames.delete(id),
            setTimeout: (callback, delay) => {
                timeouts.set(++sequence, { callback, delay });

                return sequence;
            },
            clearTimeout: (id) => timeouts.delete(id),
            ResizeObserver: class {
                constructor(callback) {
                    observerCallback = callback;
                }
                observe(element) {
                    observed.push(element);
                }
            },
        },
    );
    const flush = () => {
        const callbacks = [...frames.values()];
        frames.clear();
        callbacks.forEach((callback) => callback());
    };
    const focusChild = (contentTop, height = 44) => {
        const target = new Element();
        popup.clientTop = 1;
        Object.defineProperty(popup, 'clientHeight', {
            configurable: true,
            get: () => popup.offsetHeight - 2,
        });
        popup.getBoundingClientRect = () => ({ top: bounds().top });
        target.getBoundingClientRect = () => ({
            top: bounds().top + 1 + contentTop - popup.scrollTop,
            bottom: bounds().top + 1 + contentTop - popup.scrollTop + height,
        });
        popup.dispatchEvent({ type: 'focusin', target });

        return target;
    };
    const bounds = () => ({
        left: parseFloat(popup.style.left),
        top: parseFloat(popup.style.top),
        width: popup.offsetWidth,
        height: popup.offsetHeight,
    });
    const pressEscape = () => {
        let stopped = false;
        const event = {
            type: 'keydown',
            key: 'Escape',
            preventDefault() {},
            stopPropagation() {
                stopped = true;
            },
        };

        // Bubble from the modeled browser focus owner; BODY cannot reach the
        // wrapper handler. No test directly dispatches Escape to the wrapper.
        for (
            let node = document.activeElement;
            node && !stopped;
            node = node.parentElement
        ) {
            node.dispatchEvent(event);
        }
    };

    return {
        document,
        inputs,
        wrapper,
        popup,
        calendar,
        closeButton,
        buttons,
        window,
        frames,
        timeouts,
        observed,
        flush,
        bounds,
        focusChild,
        pressEscape,
        resizeContent: () => observerCallback(),
        popupRectReads: () => popupRectReads,
    };
}

for (const reduced of [false, true]) {
    test(`unfocused mouse activation owns Escape through repeated pickup and return opens (reduced=${reduced})`, () => {
        const h = mount({ reduced });
        const focusAtCalendarOpen = [];
        h.calendar.addEventListener('calendar:open', () => {
            focusAtCalendarOpen.push(h.document.activeElement);
        });
        assert.equal(h.document.activeElement === h.document.body, true);

        // The click model deliberately performs no native focus, matching the
        // root's WebKit return-trigger/BODY trace rather than Chromium behavior.
        h.buttons[0].click();
        assert.equal(h.document.activeElement === h.closeButton, true);
        assert.equal(h.buttons[0].focusOptions.preventScroll, true);
        assert.equal(focusAtCalendarOpen[0] === h.closeButton, true);
        h.flush();
        h.pressEscape();
        assert.equal(h.popup.inert, true);
        assert.equal(h.buttons[0].getAttribute('aria-expanded'), 'false');
        assert.equal(h.document.activeElement === h.closeButton, true);
        const close = [...h.timeouts.values()][0];
        assert.equal(close.delay, reduced ? 0 : 350);
        close.callback();
        h.timeouts.clear();
        assert.equal(h.document.activeElement === h.buttons[0], true);
        assert.equal(h.popup.hidden, true);
        assert.equal(
            h.document.documentElement.attributes.has('data-date-modal-open'),
            false,
        );

        h.inputs[0].value = '2026-11-07';
        h.document.activeElement = h.document.body;
        h.buttons[1].click();
        assert.equal(h.calendar.dataset.pick, 'end');
        assert.equal(h.document.activeElement === h.closeButton, true);
        assert.equal(h.buttons[1].focusOptions.preventScroll, true);
        assert.equal(focusAtCalendarOpen[1] === h.closeButton, true);
        h.flush();
        h.pressEscape();
        assert.equal(h.popup.inert, true);
        assert.equal(h.buttons[1].getAttribute('aria-expanded'), 'false');
        assert.equal(h.document.activeElement === h.closeButton, true);
        [...h.timeouts.values()][0].callback();
        assert.equal(h.popup.hidden, true);
        assert.equal(
            h.document.documentElement.attributes.has('data-date-modal-open'),
            false,
        );
        assert.equal(h.document.activeElement === h.buttons[1], true);
        assert.equal(h.window.scrollY, 123);
    });
}

test('return activation during pending pickup close cancels the stale timer and retains keyboard ownership', () => {
    const h = mount();
    h.buttons[0].click();
    h.flush();
    h.pressEscape();
    assert.equal(h.popup.inert, true);
    assert.equal(h.timeouts.size, 1);
    h.inputs[0].value = '2026-11-07';
    h.document.activeElement = h.document.body;
    h.buttons[1].click();
    assert.equal(h.timeouts.size, 0);
    assert.equal(h.popup.hidden, false);
    assert.equal(h.popup.inert, false);
    assert.equal(h.document.activeElement === h.buttons[1], true);
    h.flush();
    h.pressEscape();
    assert.equal(h.popup.inert, true);
    assert.equal(h.document.activeElement === h.buttons[1], true);
    assert.equal(h.timeouts.size, 1);
    assert.equal([...h.timeouts.values()][0].delay, 350);
    assert.equal(h.window.scrollY, 123);
});

for (const reduced of [false, true]) {
    test(`390x900 modal is centered independently of low trigger, without transform feedback (reduced=${reduced})`, () => {
        const h = mount({ reduced });
        h.buttons[0].rect.top = 541;
        h.wrapper.rect = { left: 16, top: 480, bottom: 620 };
        h.buttons[0].click();
        h.flush();
        const b = h.bounds();
        assert.equal(b.top, 215);
        assert.ok(b.left >= 16 && b.left + b.width <= 374);
        assert.ok(b.top >= 16 && b.top + b.height <= 884);
        assert.equal(h.popupRectReads(), 0);
        assert.equal(h.window.scrollY, 123);
        assert.equal(h.popup.classList === undefined, false);
        assert.equal(h.popup.classes.has('is-visible'), true);
    });
}

test('desktop modal is centered and ignores wrapper border/scroll offsets', () => {
    const h = mount({ width: 1440, height: 1000 });
    h.wrapper.rect = { left: 980, top: 80, bottom: 220 };
    Object.assign(h.wrapper, {
        clientLeft: 2,
        clientTop: 3,
        scrollLeft: 5,
        scrollTop: 7,
    });
    h.buttons[0].click();
    assert.equal(h.bounds().top, 265);
    assert.equal(h.bounds().left, 510);
    assert.equal(h.popup.style.top, '265px');
    assert.equal(h.popup.style.left, '510px');
});

test('390x667 and landscape constrain height for internal scrolling instead of off-screen rows', () => {
    for (const [width, height] of [
        [390, 667],
        [844, 390],
    ]) {
        const h = mount({ width, height });
        h.popup.naturalHeight = 900;
        h.buttons[0].click();
        const b = h.bounds();
        assert.equal(b.height, height - 32);
        assert.ok(b.top >= 16 && b.top + b.height <= height - 16);
        assert.ok(h.popup.naturalHeight > b.height);
        assert.equal(h.window.scrollY, 123);
    }
});

test('visual viewport offsets, narrow width and keyboard resize/scroll stay contained', () => {
    const h = mount({ visual: true });
    Object.assign(h.window.visualViewport, {
        offsetLeft: 35,
        offsetTop: 210,
        width: 280,
        height: 320,
    });
    h.buttons[0].click();
    let b = h.bounds();
    assert.ok(b.left >= 51 && b.left + b.width <= 299);
    assert.ok(b.top >= 226 && b.top + b.height <= 514);
    Object.assign(h.window.visualViewport, { offsetTop: 260, height: 220 });
    h.window.visualViewport.dispatchEvent({ type: 'resize' });
    h.window.visualViewport.dispatchEvent({ type: 'scroll' });
    h.flush();
    b = h.bounds();
    assert.ok(b.top >= 276 && b.top + b.height <= 464);
    assert.equal(h.window.scrollY, 123);
});

test('async calendar growth is remeasured, observer feedback is stable and scroll is RAF coalesced', () => {
    const h = mount();
    h.popup.naturalHeight = 80;
    h.buttons[0].click();
    h.flush();
    assert.equal(h.bounds().top, 410);
    h.popup.naturalHeight = 550;
    h.resizeContent();
    h.window.dispatchEvent({ type: 'scroll' });
    h.window.dispatchEvent({ type: 'resize' });
    assert.equal(h.frames.size, 1);
    h.flush();
    assert.equal(h.bounds().top, 175);
    const styles = { ...h.popup.style };
    h.resizeContent();
    h.flush();
    assert.deepEqual(h.popup.style, styles);
    assert.equal(h.frames.size, 0);
    assert.ok(h.observed.includes(h.popup) && h.observed.includes(h.calendar));
});

test('Escape retains focus/350ms semantics and cancels queued placement after close', () => {
    for (const reduced of [false, true]) {
        const h = mount({ reduced });
        h.buttons[0].click();
        h.flush();
        h.resizeContent();
        h.wrapper.dispatchEvent({
            type: 'keydown',
            key: 'Escape',
            preventDefault() {},
            stopPropagation() {},
        });
        assert.equal(h.frames.size, 0);
        assert.equal(h.popup.inert, true);
        assert.equal(h.buttons[0].focused, true);
        assert.equal([...h.timeouts.values()][0].delay, reduced ? 0 : 350);
        const styles = { ...h.popup.style };
        h.resizeContent();
        h.window.dispatchEvent({ type: 'scroll' });
        h.flush();
        assert.deepEqual(h.popup.style, styles);
        [...h.timeouts.values()][0].callback();
        assert.equal(h.popup.hidden, true);
    }
});

test('popup focus reveals late and earlier days inside the panel without moving the page', () => {
    const h = mount({ width: 844, height: 390 });
    h.popup.naturalHeight = 700;
    h.buttons[0].click();
    h.flush();
    const late = h.focusChild(560);
    assert.equal(h.popup.scrollTop, 248);
    assert.ok(late.getBoundingClientRect().bottom <= h.bounds().top + 357);
    const earlier = h.focusChild(20);
    assert.equal(h.popup.scrollTop, 20);
    assert.equal(earlier.getBoundingClientRect().top, h.bounds().top + 1);
    assert.equal(h.window.scrollY, 123);
});

test('focused async content is fitted synchronously before a queued ResizeObserver frame', () => {
    const h = mount();
    h.popup.naturalHeight = 80;
    h.buttons[0].click();
    h.flush();
    assert.equal(h.bounds().top, 410);
    h.popup.naturalHeight = 620;
    h.resizeContent();
    assert.equal(h.frames.size, 1);
    const day = h.focusChild(560);
    assert.equal(h.bounds().top, 140);
    assert.ok(day.getBoundingClientRect().bottom <= 760);
    assert.equal(h.window.scrollY, 123);
    h.popup.inert = true;
    const styles = { ...h.popup.style };
    const scrollTop = h.popup.scrollTop;
    h.focusChild(0);
    assert.deepEqual(h.popup.style, styles);
    assert.equal(h.popup.scrollTop, scrollTop);
});

test('expanded booking clipping is released only while the popup is not hidden, including its close transition', async () => {
    const { default: postcss } = await import(
        new URL('node_modules/postcss/lib/postcss.mjs', backend)
    );
    const css = await readFile(
        process.env.C06_CALENDAR_CSS_SOURCE
            ? resolve(process.env.C06_CALENDAR_CSS_SOURCE)
            : new URL('resources/css/source-pages.css', backend),
        'utf8',
    );
    const root = postcss.parse(css);
    const rules = [];
    root.walkRules((rule) => {
        if (
            rule.selector.includes('.vehicle-booking-disclosure') &&
            rule.selector.includes('::details-content')
        ) {
            rules.push(rule);
        }
    });
    const gated = rules.find((rule) =>
        rule.selector
            .replace(/\s+/g, '')
            .includes(
                '.vehicle-booking-disclosure.is-visible:has([data-date-popover]:not([hidden]))::details-content',
            ),
    );
    assert.ok(
        gated,
        'only the expanded booking with a non-hidden popup releases its ancestor clip',
    );
    assert.equal(
        gated.nodes.find((node) => node.prop === 'overflow').value,
        'visible',
    );
    assert.equal(gated.parent.name, 'supports');
    assert.ok(
        rules.some((rule) =>
            rule.nodes.some(
                (node) => node.prop === 'overflow' && node.value === 'clip',
            ),
        ),
        'ordinary opening/closing disclosure clipping remains',
    );
});

test('same trigger keeps modal open and selected dates remain visible', () => {
    const h = mount();
    h.inputs[0].value = '2026-11-07';
    h.inputs[0].dispatchEvent({ type: 'change' });
    assert.equal(h.buttons[0].textContent, '2026-11-07');
    assert.equal(h.buttons[1].textContent, 'calendar_choose_date');
    h.buttons[0].click();
    h.flush();
    h.buttons[0].click();
    assert.equal(h.popup.open, true);
    assert.equal(h.popup.inert, false);
    assert.equal(h.timeouts.size, 0);
    assert.equal(
        h.document.documentElement.attributes.has('data-date-modal-open'),
        true,
    );
});

for (const action of ['cancel', 'outside', 'close-button']) {
    test(`modal ${action} closes through the same 350ms path and restores trigger focus`, () => {
        const h = mount();
        h.buttons[0].click();
        h.flush();
        let prevented = false;

        if (action === 'cancel') {
            h.popup.dispatchEvent({
                type: 'cancel',
                preventDefault() {
                    prevented = true;
                },
            });
            assert.equal(prevented, true);
        } else if (action === 'outside') {
            h.popup.getBoundingClientRect = () => ({
                left: 16,
                top: 215,
                right: 374,
                bottom: 685,
            });
            h.popup.dispatchEvent({
                type: 'click',
                target: h.popup,
                clientX: 5,
                clientY: 100,
            });
        } else {
            h.closeButton.click();
        }

        assert.equal(h.popup.inert, true);
        assert.equal(h.popup.open, true);
        assert.equal(
            h.document.documentElement.attributes.has('data-date-modal-open'),
            true,
        );
        assert.equal([...h.timeouts.values()][0].delay, 350);
        [...h.timeouts.values()][0].callback();
        assert.equal(h.popup.open, false);
        assert.equal(h.popup.hidden, true);
        assert.equal(
            h.document.documentElement.attributes.has('data-date-modal-open'),
            false,
        );
        assert.equal(h.document.activeElement === h.buttons[0], true);
        assert.equal(h.buttons[0].focusOptions.preventScroll, true);
        assert.equal(h.window.scrollY, 123);
    });
}
