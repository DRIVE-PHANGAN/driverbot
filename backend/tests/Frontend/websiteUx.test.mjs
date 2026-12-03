import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const read = (file) =>
    readFile(
        new URL(`../../resources/js/website/${file}`, import.meta.url),
        'utf8',
    );

// Small DOM boundary double: run the production initializers and their event
// handlers without booting unrelated features, a server or network requests.
class Element {
    listeners = new Map();
    attributes = new Map();
    dataset = {};
    style = {};
    hidden = false;
    inert = false;
    open = false;
    textContent = '';
    classes = new Set();
    classList = {
        add: (...names) => names.forEach((name) => this.classes.add(name)),
        remove: (...names) =>
            names.forEach((name) => this.classes.delete(name)),
        contains: (name) => this.classes.has(name),
        toggle: (name, force) => {
            const next = force ?? !this.classes.has(name);

            if (next) {
                this.classes.add(name);
            } else {
                this.classes.delete(name);
            }

            return next;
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
        this.dispatchEvent({ type: 'click', preventDefault() {} });
    }
    focus(options) {
        this.focused = true;
        this.focusOptions = options;
    }
    setAttribute(name, value) {
        this.attributes.set(name, value);
    }
    getAttribute(name) {
        return this.attributes.get(name) ?? null;
    }
    toggleAttribute(name, enabled) {
        if (enabled) {
            this.attributes.set(name, '');
        } else {
            this.attributes.delete(name);
        }
    }
    showModal() {
        this.open = true;
    }
    close() {
        this.open = false;
    }
    getBoundingClientRect() {
        return { left: 16, width: 288 };
    }
    contains(node) {
        return node === this;
    }
    querySelector() {
        return null;
    }
}

function timers() {
    const pending = new Map();
    let next = 0;

    return {
        setTimeout(callback) {
            pending.set(++next, callback);

            return next;
        },
        clearTimeout(id) {
            pending.delete(id);
        },
        flush() {
            for (const callback of pending.values()) {
                callback();
            }

            pending.clear();
        },
    };
}

for (const reduced of [false, true]) {
    test(`choose-dates focuses and opens the visible picker, repeated activation stays open and Escape restores focus (reduced=${reduced})`, async () => {
        const popup = new Element();
        popup.hidden = true;
        popup.id = 'date-picker';
        const calendar = new Element();
        popup.querySelector = (selector) =>
            selector === '[data-availability-calendar]' ? calendar : null;
        const start = new Element();
        start.id = 'starts-on';
        start.value = '';
        start.validity = { valid: true };
        const end = new Element();
        end.id = 'ends-on';
        end.value = '';
        end.validity = { valid: true };
        start.after = end.after = () => {};
        const wrapper = new Element();
        wrapper.querySelectorAll = () => [start, end];
        wrapper.querySelector = (selector) =>
            selector === '[data-date-popover]' ? popup : null;
        wrapper.scrollIntoView = (options) => {
            wrapper.scrollOptions = options;
        };
        const link = new Element();
        link.dataset.chooseDates = 'starts-on';
        const buttons = [];
        const clock = timers();
        const document = new Element();
        document.documentElement = new Element();
        document.querySelector = () => (popup.open ? popup : null);
        document.querySelectorAll = (selector) =>
            selector === '[data-date-picker]'
                ? [wrapper]
                : selector === '[data-choose-dates]'
                  ? [link]
                  : [];
        document.createElement = () => {
            const button = new Element();
            buttons.push(button);

            return button;
        };
        const source = (await read('datePicker.ts'))
            .replace(/^import[^\n]+\n/, '')
            .replace('export function', 'function');
        runInNewContext(
            `${stripTypeScriptTypes(source)}; setupDatePickers('en', key => key);`,
            {
                document,
                window: {
                    matchMedia: () => ({ matches: reduced }),
                    innerWidth: 390,
                    innerHeight: 900,
                    addEventListener() {},
                },
                Node: Element,
                Event,
                requestAnimationFrame: (callback) => callback(),
                setTimeout: clock.setTimeout,
                clearTimeout: clock.clearTimeout,
                calendarDateLabel: (value) => value,
            },
        );
        link.click();
        assert.equal(buttons[0].focused, true);
        assert.equal(buttons[0].focusOptions.preventScroll, true);
        assert.equal(
            wrapper.scrollOptions.behavior,
            reduced ? 'instant' : 'smooth',
        );
        assert.equal(popup.hidden, false);
        assert.equal(popup.open, true);
        assert.equal(
            document.documentElement.attributes.has('data-date-modal-open'),
            true,
        );
        assert.equal(popup.inert, false);
        assert.equal(buttons[0].getAttribute('aria-expanded'), 'true');
        link.click();
        assert.equal(popup.inert, false);
        wrapper.dispatchEvent({
            type: 'keydown',
            key: 'Escape',
            preventDefault() {},
            stopPropagation() {},
        });
        assert.equal(popup.inert, true);
        assert.equal(buttons[0].getAttribute('aria-expanded'), 'false');
        assert.equal(buttons[0].focused, true);
        clock.flush();
        assert.equal(popup.hidden, true);
        assert.equal(popup.open, false);
        assert.equal(
            document.documentElement.attributes.has('data-date-modal-open'),
            false,
        );
    });
}

for (const mobile of [false, true]) {
    test(`advanced filters preserve values while defaulting closed only on mobile (mobile=${mobile})`, async () => {
        const details = new Element();
        details.open = true;
        const summary = new Element();
        const filter = { value: 'Honda' };
        details.hasAttribute = (name) => name === 'data-catalog-advanced';
        details.querySelector = (selector) =>
            selector === 'summary' ? summary : null;
        details.querySelectorAll = () => [filter];
        const clock = timers();
        const source = await read('app.ts');
        const initializer = source.slice(
            source.indexOf('function setupDisclosures()'),
            source.indexOf('function setupMenu()'),
        );
        runInNewContext(
            `${stripTypeScriptTypes(initializer)}; setupDisclosures();`,
            {
                document: { querySelectorAll: () => [details] },
                window: { matchMedia: () => ({ matches: mobile }) },
                reduceMotion: { matches: true },
                requestAnimationFrame: (callback) => callback(),
                setTimeout: clock.setTimeout,
                clearTimeout: clock.clearTimeout,
            },
        );
        assert.equal(details.open, !mobile);
        assert.equal(filter.value, 'Honda');
        // Invalid fields must be exposed synchronously before browser validation focuses them.
        details.dispatchEvent({ type: 'invalid' });
        assert.equal(details.open, true);
        assert.equal(summary.getAttribute('aria-expanded'), 'true');
        assert.equal(details.classList.contains('is-visible'), true);
    });
}

async function catalogDisclosureFixture(initialMobile = true) {
    const outer = new Element();
    const inner = new Element();
    outer.classList.add('catalog-mobile-filter-shell');
    inner.classList.add('catalog-advanced');
    outer.open = inner.open = true;
    const outerSummary = new Element();
    const innerSummary = new Element();
    const date = new Element();
    date.value = '2026-11-10';
    const search = new Element();
    search.value = 'Synthetic scooter';
    const document = {
        activeElement: null,
        querySelectorAll: () => [outer, inner],
    };

    for (const node of [outerSummary, innerSummary, date, search]) {
        node.focus = () => {
            document.activeElement = node;
        };
    }

    for (const [details, summary] of [
        [outer, outerSummary],
        [inner, innerSummary],
    ]) {
        details.hasAttribute = (name) => name === 'data-catalog-advanced';
        details.closest = () => outer;
        details.querySelector = (selector) =>
            selector === 'summary'
                ? summary
                : selector.startsWith('button:')
                  ? date
                  : null;
        details.contains = (node) =>
            node === search ||
            (details === outer && [date, inner, innerSummary].includes(node));
    }

    const media = new Element();
    media.matches = initialMobile;
    media.resize = (mobile) => {
        media.matches = mobile;
        media.dispatchEvent({ type: 'change' });
    };
    const clock = timers();
    const source = await read('app.ts');
    const initializer = source.slice(
        source.indexOf('function setupDisclosures()'),
        source.indexOf('function setupMenu()'),
    );
    runInNewContext(
        `${stripTypeScriptTypes(initializer)}; setupDisclosures();`,
        {
            document,
            window: { matchMedia: () => media },
            reduceMotion: { matches: false },
            requestAnimationFrame: (callback) => callback(),
            setTimeout: clock.setTimeout,
            clearTimeout: clock.clearTimeout,
        },
    );

    return {
        outer,
        inner,
        outerSummary,
        innerSummary,
        date,
        search,
        document,
        media,
        clock,
    };
}

test('mobile-to-desktop opens both native filter layers and cancels a pending350ms close without losing values or focus', async () => {
    const f = await catalogDisclosureFixture();
    assert.equal(f.outer.open, false);
    assert.equal(f.inner.open, false);
    f.outerSummary.click();
    f.innerSummary.click();
    f.outerSummary.focus();
    f.outerSummary.click(); // Closing animation is still pending at the breakpoint.
    f.media.resize(false);
    f.clock.flush();

    for (const details of [f.outer, f.inner]) {
        assert.equal(details.open, true);
        assert.equal(details.classList.contains('is-visible'), true);
        assert.equal(
            details.querySelector('summary').getAttribute('aria-expanded'),
            'true',
        );
    }

    assert.equal(f.date.value, '2026-11-10');
    assert.equal(f.search.value, 'Synthetic scooter');
    assert.equal(
        f.document.activeElement,
        f.date,
        'A hidden mobile-only summary hands focus to a visible form control.',
    );
    f.search.focus();
    f.outer.dispatchEvent({ type: 'keydown', key: 'Escape' });
    f.clock.flush();
    assert.equal(f.outer.open, true);
    assert.equal(f.document.activeElement, f.search);
});

test('viewport round trips restore the mobile disclosure choice while keeping a focused input visible', async () => {
    const f = await catalogDisclosureFixture();
    f.media.resize(false);
    assert.equal(f.outer.open, true);
    assert.equal(f.inner.open, true);
    f.media.resize(true);
    assert.equal(f.outer.open, false);
    assert.equal(f.inner.open, false);
    f.outerSummary.click();
    f.innerSummary.click();
    f.search.focus();
    f.media.resize(false);
    f.media.resize(true);
    assert.equal(f.outer.open, true);
    assert.equal(f.inner.open, true);
    assert.equal(f.document.activeElement, f.search);
    assert.equal(f.search.value, 'Synthetic scooter');
});

// Native details.open changes before the opening RAF paints is-visible. Keep
// that interval observable; synchronous RAF mocks cannot exercise these races.
async function queuedDisclosureFixture() {
    const details = new Element();
    details.open = false;
    const summary = new Element();
    details.hasAttribute = () => false;
    details.querySelector = (selector) =>
        selector === 'summary' ? summary : null;
    const clock = timers();
    const frames = new Map();
    let nextFrame = 0,
        closeDelay;
    const source = await read('app.ts');
    const initializer = source.slice(
        source.indexOf('function setupDisclosures()'),
        source.indexOf('function setupMenu()'),
    );
    runInNewContext(
        `${stripTypeScriptTypes(initializer)}; setupDisclosures();`,
        {
            document: { querySelectorAll: () => [details] },
            window: { matchMedia: () => ({ matches: false }) },
            reduceMotion: { matches: false },
            requestAnimationFrame(callback) {
                frames.set(++nextFrame, callback);

                return nextFrame;
            },
            setTimeout(callback, delay) {
                closeDelay = delay;

                return clock.setTimeout(callback);
            },
            clearTimeout: clock.clearTimeout,
        },
    );

    return {
        details,
        summary,
        clock,
        get closeDelay() {
            return closeDelay;
        },
        paint() {
            const ready = [...frames.values()];
            frames.clear();
            ready.forEach((callback) => callback());
        },
        escape() {
            details.dispatchEvent({ type: 'keydown', key: 'Escape' });
        },
    };
}

function assertDisclosureState(fixture, open) {
    assert.equal(fixture.details.open, open);
    assert.equal(fixture.details.classList.contains('is-visible'), open);
    assert.equal(fixture.summary.getAttribute('aria-expanded'), String(open));
}

test('a second activation before opening RAF closes the disclosure instead of opening twice', async () => {
    const f = await queuedDisclosureFixture();
    f.summary.click();
    assert.equal(f.details.open, true);
    assert.equal(f.summary.getAttribute('aria-expanded'), 'true');
    assert.equal(f.details.classList.contains('is-visible'), false);
    f.summary.click();
    assert.equal(f.summary.getAttribute('aria-expanded'), 'false');
    assert.equal(f.closeDelay, 350);
    f.paint();
    assert.equal(f.details.classList.contains('is-visible'), false);
    f.clock.flush();
    assertDisclosureState(f, false);
});

test('Escape before opening RAF prevents a stale frame from making the disclosure visible', async () => {
    const f = await queuedDisclosureFixture();
    f.summary.click();
    f.escape();
    f.paint();
    assert.equal(f.details.classList.contains('is-visible'), false);
    assert.equal(f.closeDelay, 350);
    f.clock.flush();
    assertDisclosureState(f, false);
    assert.equal(f.summary.focused, true);
});

test('the first activation after an early Escape opens the disclosure without an ignored click', async () => {
    const f = await queuedDisclosureFixture();
    f.summary.click();
    f.escape();
    f.paint();
    f.clock.flush();
    f.summary.click();
    f.paint();
    assertDisclosureState(f, true);
});

test('reactivating during the350ms close cancels the old close and keeps open intent', async () => {
    const f = await queuedDisclosureFixture();
    f.summary.click();
    f.paint();
    f.summary.click();
    assert.equal(f.closeDelay, 350);
    f.summary.click();
    f.paint();
    f.clock.flush();
    assertDisclosureState(f, true);
});
