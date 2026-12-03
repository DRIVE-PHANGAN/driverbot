import assert from 'node:assert/strict';
import test from 'node:test';
import { setupInformationPages } from '../../resources/js/website/pages.ts';

function scope(guides = [], drafts = []) {
    return {
        querySelectorAll: (selector) =>
            selector === '[data-guide]'
                ? guides
                : selector === '[data-contact-draft]'
                  ? drafts
                  : [],
    };
}

// Executes the real initializer with a controllable animation clock. These are
// scheduling/state tests, not proof of browser rendering or native Tab behavior.
function withGuideClock(run) {
    const previousWindow = globalThis.window;
    let now = 0,
        nextId = 0,
        latestCallback;
    const frames = new Map(),
        mediaListeners = new Map();
    const motion = {
        matches: false,
        addEventListener: (name, listener) =>
            mediaListeners.set(name, listener),
    };
    const clock = {
        get pending() {
            return frames.size;
        },
        get latestCallback() {
            return latestCallback;
        },
        advance(milliseconds) {
            now += milliseconds;
            const ready = [...frames.values()];
            frames.clear();
            ready.forEach((callback) => callback(now));
        },
        reduce(matches) {
            motion.matches = matches;
            mediaListeners.get('change')?.({ matches });
        },
    };
    globalThis.window = {
        matchMedia: () => motion,
        performance: { now: () => now },
        requestAnimationFrame(callback) {
            latestCallback = callback;
            frames.set(++nextId, callback);

            return nextId;
        },
        cancelAnimationFrame: (id) => frames.delete(id),
    };

    try {
        return run(clock);
    } finally {
        if (previousWindow === undefined) {
            delete globalThis.window;
        } else {
            globalThis.window = previousWindow;
        }
    }
}

function guideScrollFixture() {
    const interactions = new Map();
    const controls = {
        hidden: true,
        isConnected: true,
        scrollWidth: 520,
        clientWidth: 288,
        clientLeft: 1,
        scrollLeft: 40,
        scrollTop: 7,
        getBoundingClientRect: () => ({ left: 16 }),
        addEventListener: (name, listener, options) =>
            interactions.set(name, { listener, options }),
        scrollTo() {
            throw new Error('Native scrollTo intentionally unavailable');
        },
    };
    const makeButton = (contentLeft, width) => {
        const listeners = new Map();

        return {
            listeners,
            isConnected: true,
            dataset: { guideFilter: 'fixture' },
            addEventListener: (name, listener) => listeners.set(name, listener),
            getBoundingClientRect: () => ({
                left: 17 + contentLeft - controls.scrollLeft,
                right: 17 + contentLeft + width - controls.scrollLeft,
            }),
        };
    };
    const buttons = {
        right: makeButton(303, 110),
        left: makeButton(0, 80),
        visible: makeButton(100, 80),
        far: makeButton(1000, 80),
    };
    const guide = {
        querySelectorAll: (selector) =>
            selector === '[data-guide-filter]' ? Object.values(buttons) : [],
        querySelector: (selector) =>
            selector === '[data-guide-controls]' ? controls : null,
    };
    setupInformationPages(scope([guide]), undefined);
    let active;

    return {
        controls,
        interactions,
        focus(name) {
            active?.listeners.get('blur')();
            active = buttons[name];
            active.listeners.get('focus')();
        },
        blur() {
            active?.listeners.get('blur')();
            active = undefined;
        },
    };
}

test('guide filters reveal only after binding and retain every original place when All is restored', () =>
    withGuideClock(() => {
        const cards = [
            'beaches',
            'beaches',
            'beaches',
            'nature',
            'viewpoints',
            'food',
        ].map((category) => ({ dataset: { category }, hidden: false }));
        const controls = { hidden: true, addEventListener() {} },
            count = {
                dataset: { countLabel: 'Місць: :count' },
                textContent: '',
            };
        const buttons = ['all', 'beaches', 'nature', 'food', 'viewpoints'].map(
            (category) => ({
                dataset: { guideFilter: category },
                attributes: {},
                addEventListener(name, listener) {
                    this[name] = listener;
                },
                setAttribute(name, value) {
                    this.attributes[name] = value;
                },
            }),
        );
        const guide = {
            querySelectorAll: (selector) =>
                selector === '[data-guide-filter]' ? buttons : cards,
            querySelector: (selector) =>
                selector === '[data-guide-count]' ? count : controls,
        };
        setupInformationPages(scope([guide]), undefined);
        assert.equal(controls.hidden, false);
        buttons[1].click();
        assert.deepEqual(
            cards.map((card) => card.hidden),
            [false, false, false, true, true, true],
        );
        assert.equal(count.textContent, 'Місць: 3');
        assert.equal(buttons[1].attributes['aria-pressed'], 'true');
        assert.equal(buttons[0].attributes['aria-pressed'], 'false');
        buttons[2].click();
        assert.equal(cards.filter((card) => !card.hidden).length, 1);
        buttons[0].click();
        assert.equal(cards.filter((card) => !card.hidden).length, 6);
        assert.equal(count.textContent, 'Місць: 6');
    }));

test('guide reveal advances without native smooth scroll and finishes at350ms without changing vertical scroll', () =>
    withGuideClock((clock) => {
        const { controls, focus } = guideScrollFixture();
        focus('right');
        assert.equal(clock.pending, 1);
        assert.equal(controls.scrollLeft, 40);
        clock.advance(175);
        assert(controls.scrollLeft > 40 && controls.scrollLeft < 125);
        clock.advance(175);
        assert.equal(controls.scrollLeft, 125);
        assert.equal(clock.pending, 0);
        assert.equal(controls.scrollTop, 7);
    }));

test('rapid guide focus reverses from current position and rejects stale animation callbacks', () =>
    withGuideClock((clock) => {
        const { controls, focus } = guideScrollFixture();
        focus('right');
        const stale = clock.latestCallback;
        clock.advance(100);
        const intermediate = controls.scrollLeft;
        focus('left');
        stale(350); // Simulate an already-queued callback after cancellation.
        assert.equal(controls.scrollLeft, intermediate);
        assert.equal(clock.pending, 1);
        clock.advance(350);
        assert.equal(controls.scrollLeft, 0);
        focus('right');
        clock.advance(50);
        const beforeVisibleFocus = controls.scrollLeft;
        focus('visible');
        assert.equal(clock.pending, 0);
        clock.advance(500);
        assert.equal(controls.scrollLeft, beforeVisibleFocus);
        assert.equal(controls.scrollTop, 7);
    }));

test('guide clamps both boundaries, respects resize and completes immediately when reduced motion changes', () =>
    withGuideClock((clock) => {
        const { controls, focus } = guideScrollFixture();
        clock.reduce(true);
        focus('far');
        assert.equal(controls.scrollLeft, 232);
        focus('left');
        assert.equal(controls.scrollLeft, 0);
        assert.equal(clock.pending, 0);
        clock.reduce(false);
        focus('far');
        clock.advance(100);
        controls.clientWidth = 500;
        clock.advance(250);
        assert.equal(controls.scrollLeft, 20);
        controls.clientWidth = 288;
        focus('right');
        clock.advance(50);
        const stale = clock.latestCallback;
        clock.reduce(true);
        assert.equal(controls.scrollLeft, 125);
        assert.equal(clock.pending, 0);
        stale(1000);
        assert.equal(controls.scrollLeft, 125);
        controls.clientWidth = controls.scrollWidth;
        focus('right');
        assert.equal(clock.pending, 0);
        assert.equal(controls.scrollTop, 7);
    }));

test('passive user interaction and blur cancel guide reveal without fighting the user', () =>
    withGuideClock((clock) => {
        const { controls, focus, blur, interactions } = guideScrollFixture();

        for (const name of ['pointerdown', 'wheel']) {
            focus('right');
            clock.advance(50);
            const before = controls.scrollLeft;
            assert.equal(interactions.get(name).options.passive, true);
            interactions.get(name).listener();
            assert.equal(clock.pending, 0);
            clock.advance(500);
            assert.equal(controls.scrollLeft, before);
        }

        focus('right');
        blur();
        assert.equal(clock.pending, 0);
        assert.equal(controls.scrollTop, 7);
    }));

function draftFixture() {
    const button = {
        hidden: true,
        dataset: {
            copySuccess: 'Copied',
            copyFailure: 'Select and copy manually',
        },
        addEventListener(name, listener) {
            this[name] = listener;
        },
    };
    const text = {
        value: 'Name: Synthetic\nMessage: Read-only inquiry',
        focused: false,
        selected: false,
        focus() {
            this.focused = true;
        },
        select() {
            this.selected = true;
        },
    };
    const status = { textContent: '' };
    const draft = {
        querySelector: (selector) =>
            ({
                '[data-contact-draft-copy]': button,
                '[data-contact-draft-text]': text,
                '[data-contact-copy-status]': status,
            })[selector] || null,
    };

    return { button, text, status, draft };
}

test('copy claims success only after the actual clipboard operation resolves', async () => {
    const fixture = draftFixture();
    let finish, copied;
    setupInformationPages(scope([], [fixture.draft]), {
        writeText: (value) => {
            copied = value;

            return new Promise((resolve) => {
                finish = resolve;
            });
        },
    });
    assert.equal(fixture.button.hidden, false);
    const pending = fixture.button.click();
    assert.equal(copied, fixture.text.value);
    assert.equal(fixture.status.textContent, '');
    finish();
    await pending;
    assert.equal(fixture.status.textContent, 'Copied');
    assert.equal(fixture.text.selected, false);
});

test('denied clipboard access selects the real draft without a false success or sent status', async () => {
    const fixture = draftFixture();
    setupInformationPages(scope([], [fixture.draft]), {
        writeText: async () => {
            throw new Error('Permission denied');
        },
    });
    await fixture.button.click();
    assert.equal(fixture.status.textContent, 'Select and copy manually');
    assert.equal(fixture.text.focused, true);
    assert.equal(fixture.text.selected, true);
    assert.equal(
        fixture.text.value,
        'Name: Synthetic\nMessage: Read-only inquiry',
    );
});
