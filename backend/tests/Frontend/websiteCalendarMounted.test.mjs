import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { stripTypeScriptTypes } from 'node:module';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

// Explicit overrides allow root to run this same test against the retained before
// and candidate app without swapping any live source. Normal execution uses source.
const backend = process.env.C06_CALENDAR_SOURCE_ROOT
    ? pathToFileURL(`${resolve(process.env.C06_CALENDAR_SOURCE_ROOT)}/`)
    : new URL('../../', import.meta.url);
const modules = new URL('resources/js/website/', backend);
const appFile = process.env.C06_CALENDAR_APP_SOURCE
    ? pathToFileURL(resolve(process.env.C06_CALENDAR_APP_SOURCE))
    : new URL('app.ts', modules);
const domain = await import(new URL('domain.ts', modules));
const state = await import(new URL('calendarState.ts', modules));
const capabilities = await import(new URL('dayAvailability.ts', modules));
const appSource = await readFile(appFile, 'utf8');
const calendarSource = appSource.slice(
    appSource.indexOf('function initializeCalendar('),
    appSource.indexOf('\nsetupMenu();'),
);
const pickerSource = (
    await readFile(
        process.env.C06_DATE_PICKER_SOURCE
            ? pathToFileURL(resolve(process.env.C06_DATE_PICKER_SOURCE))
            : new URL('datePicker.ts', modules),
        'utf8',
    )
)
    .replace(/^import[^;]+;\s*/, '')
    .replace('export function', 'function');

// Mounted DOM boundary double, not browser acceptance. It models event bubbling,
// native button activation and the focus fallback when a focused node is removed.
// Production initializers, date logic, state cache and strict response parser run
// unchanged; deferred fetch is the only server boundary.
class BoundaryEvent {
    constructor(type, options = {}) {
        Object.assign(
            this,
            { type, bubbles: false, defaultPrevented: false },
            options,
        );
    }
    preventDefault() {
        this.defaultPrevented = true;
    }
    stopPropagation() {
        this.stopped = true;
    }
}
class Element {
    constructor(tag, document) {
        this.tagName = tag.toUpperCase();
        this.ownerDocument = document;
        this.children = [];
        this.dataset = {};
        this.style = {};
        this.attributes = new Map();
        this.listeners = new Map();
        this.classes = new Set();
        this.hidden = false;
        this.inert = false;
        this.open = false;
        this.disabled = false;
        this.tabIndex = -1;
        this.validity = { valid: true };
        this.value = '';
        this.textContent = '';
        this.classList = {
            add: (name) => this.classes.add(name),
            remove: (name) => this.classes.delete(name),
            contains: (name) => this.classes.has(name),
            toggle: (name, force) => {
                const on = force ?? !this.classes.has(name);

                if (on) {
                    this.classes.add(name);
                } else {
                    this.classes.delete(name);
                }

                return on;
            },
        };
    }
    set className(value) {
        this.classes = new Set(value.split(/\s+/).filter(Boolean));
    }
    get className() {
        return [...this.classes].join(' ');
    }
    setAttribute(name, value) {
        this.attributes.set(name, String(value));
    }
    getAttribute(name) {
        if (name === 'open') {
            return this.open ? '' : null;
        }

        if (name.startsWith('data-')) {
            return (
                this.dataset[
                    name
                        .slice(5)
                        .replace(/-([a-z])/g, (_, c) => c.toUpperCase())
                ] ?? null
            );
        }

        return this.attributes.get(name) ?? this[name] ?? null;
    }
    toggleAttribute(name, enabled) {
        if (enabled) {
            this.setAttribute(name, '');
        } else {
            this.removeAttribute(name);
        }
    }
    // Native dialog boundary only; real focus trapping/paint is browser QA.
    showModal() {
        assert.equal(this.tagName, 'DIALOG');
        this.open = true;
        this.querySelector('[data-date-close]')?.focus({ preventScroll: true });
    }
    close() {
        this.open = false;
    }
    hasAttribute(name) {
        return this.getAttribute(name) !== null;
    }
    removeAttribute(name) {
        this.attributes.delete(name);
    }
    matches(selector) {
        if (selector.includes(':not(:disabled)') && this.disabled) {
            return false;
        }

        selector = selector.replace(':not(:disabled)', '');
        const tag = selector.match(/^[a-z]+/i)?.[0];

        if (tag && this.tagName !== tag.toUpperCase()) {
            return false;
        }

        for (const [, name, value] of selector.matchAll(
            /\[([^=\]]+)(?:="([^"]*)")?\]/g,
        )) {
            const actual = this.getAttribute(name);

            if (actual === null || (value !== undefined && actual !== value)) {
                return false;
            }
        }

        return [...selector.matchAll(/\.([\w-]+)/g)].every(([, name]) =>
            this.classes.has(name),
        );
    }
    contains(node) {
        for (; node; node = node.parentElement) {
            if (node === this) {
                return true;
            }
        }

        return false;
    }
    closest(selector) {
        if (this.matches(selector)) {
            return this;
        }

        for (let node = this.parentElement; node; node = node.parentElement) {
            if (node.matches(selector)) {
                return node;
            }
        }

        return null;
    }
    querySelectorAll(selector) {
        const parts = selector.split(' ');
        const last = parts.pop();
        const result = [];
        const visit = (node) => {
            for (const child of node.children) {
                if (
                    child.matches(last) &&
                    (!parts.length ||
                        child.parentElement?.closest(parts.join(' ')))
                ) {
                    result.push(child);
                }

                visit(child);
            }
        };
        visit(this);

        return result;
    }
    querySelector(selector) {
        return this.querySelectorAll(selector)[0] ?? null;
    }
    append(...nodes) {
        for (const node of nodes) {
            node.parentElement = this;
            this.children.push(node);
        }
    }
    after(node) {
        const parent = this.parentElement;
        node.parentElement = parent;
        parent.children.splice(parent.children.indexOf(this) + 1, 0, node);
    }
    replaceChildren(...nodes) {
        if (
            this.contains(this.ownerDocument.activeElement) &&
            this.ownerDocument.activeElement !== this
        ) {
            this.ownerDocument.activeElement = this.ownerDocument.body;
        }

        for (const child of this.children) {
            child.parentElement = null;
        }

        this.children = [];
        this.append(...nodes);
    }
    addEventListener(type, callback) {
        this.listeners.set(type, [
            ...(this.listeners.get(type) ?? []),
            callback,
        ]);
    }
    dispatchEvent(event) {
        event.target ??= this;

        for (const callback of [...(this.listeners.get(event.type) ?? [])]) {
            callback(event);
        }

        for (
            let node =
                event.bubbles && !event.stopped ? this.parentElement : null;
            node;
            node = event.bubbles && !event.stopped ? node.parentElement : null
        ) {
            for (const callback of [
                ...(node.listeners.get(event.type) ?? []),
            ]) {
                callback(event);
            }
        }

        return !event.defaultPrevented;
    }
    focus(options) {
        if (this.disabled) {
            return;
        }

        if (this.hidden || this.inert) {
            return;
        }

        for (let node = this.parentElement; node; node = node.parentElement) {
            if (node.hidden || node.inert) {
                return;
            }
        }

        const old = this.ownerDocument.activeElement;

        if (old === this) {
            return;
        }

        this.ownerDocument.activeElement = this;
        this.focusOptions = options;
        old?.dispatchEvent(
            new BoundaryEvent('focusout', {
                bubbles: true,
                relatedTarget: this,
            }),
        );
    }
    click() {
        if (!this.disabled) {
            this.dispatchEvent(new BoundaryEvent('click', { bubbles: true }));
        }
    }
    setCustomValidity(value) {
        this.validationMessage = value;
        this.validity.valid = !value;
    }
    getBoundingClientRect() {
        return { left: 16, width: 320 };
    }
}
class Button extends Element {}
class Input extends Element {}

async function mount(
    locale = 'en',
    reduced = false,
    initializeHidden = false,
    projectDay = (row) => row,
) {
    const document = new Element('document');
    document.ownerDocument = document;
    document.documentElement = new Element('html', document);
    document.body = new Element('body', document);
    document.append(document.body);
    document.activeElement = document.body;
    document.createElement = (tag) =>
        new (tag === 'button' ? Button : Element)(tag, document);
    const add = (parent, tag, data) => {
        const node =
            tag === 'input'
                ? new Input(tag, document)
                : document.createElement(tag);

        if (data) {
            node.dataset[data] = '';
        }

        parent.append(node);

        return node;
    };
    const wrapper = add(document.body, 'div', 'datePicker');
    wrapper.dataset.calendarScope = '';
    const fields = add(wrapper, 'div', 'dateFields');
    const start = add(fields, 'input', 'startDate');
    start.type = 'date';
    start.id = 'starts-on';
    const end = add(fields, 'input', 'endDate');
    end.type = 'date';
    end.id = 'ends-on';
    const popup = add(wrapper, 'dialog', 'datePopover');
    popup.id = 'date-picker';
    popup.hidden = true;
    add(popup, 'button', 'dateClose');
    const calendar = add(popup, 'section', 'availabilityCalendar');
    calendar.dataset.minimumRentalDays = '3';
    calendar.dataset.endpoint = `https://calendar.test/${locale}/vehicles/2/availability`;
    const controls = add(calendar, 'div', 'calendarControls');
    const previous = add(controls, 'button', 'calendarPrev');
    add(controls, 'strong', 'calendarMonth');
    const next = add(controls, 'button', 'calendarNext');
    const message = add(calendar, 'p', 'calendarMessage');
    const grid = add(calendar, 'div', 'calendarGrid');
    const retry = add(calendar, 'button', 'calendarRetry');
    retry.hidden = true;
    const clear = add(calendar, 'button', 'calendarClear');
    const outside = add(document.body, 'button');
    const pending = [];
    const closing = new Map();
    let timer = 0;
    const fetch = (href, options) =>
        new Promise((resolve) =>
            pending.push({
                url: new URL(href),
                signal: options.signal,
                resolve,
            }),
        );
    const key = (name) => {
        const target = document.activeElement;
        const event = new BoundaryEvent('keydown', {
            key: name,
            bubbles: true,
        });
        target.dispatchEvent(event);

        if (
            !event.defaultPrevented &&
            name === 'Enter' &&
            target instanceof Button
        ) {
            target.click();
        }

        return event;
    };
    const initialize = runInNewContext(
        `${stripTypeScriptTypes(pickerSource)}\n${stripTypeScriptTypes(calendarSource)}\nsetupDatePickers(locale, translate); setupCalendar(); initializeCalendar;`,
        {
            ...domain,
            ...state,
            ...capabilities,
            document,
            locale,
            calendar,
            translate: (key) => key,
            earliestPickup: '2026-11-07',
            businessToday: '2026-11-06',
            fetch,
            HTMLElement: Element,
            HTMLButtonElement: Button,
            HTMLInputElement: Input,
            HTMLDetailsElement: Element,
            Node: Element,
            Event: BoundaryEvent,
            CustomEvent: BoundaryEvent,
            AbortController,
            DOMException,
            URLSearchParams,
            window: {
                innerWidth: 390,
                innerHeight: 900,
                matchMedia: () => ({ matches: reduced }),
                addEventListener() {},
            },
            requestAnimationFrame: (callback) => callback(),
            setTimeout: (callback) => {
                closing.set(++timer, callback);

                return timer;
            },
            clearTimeout: (id) => closing.delete(id),
        },
    );
    const flush = async () => {
        for (let i = 0; i < 8; i++) {
            await Promise.resolve();
        }
    };
    const reply = async (request, ok = true) => {
        // Mirrors the documented HTTP boundary: only selected_starts_on is read.
        const selected = request.url.searchParams.get('selected_starts_on');
        const days = [];

        for (
            let date = request.url.searchParams.get('from');
            date <= request.url.searchParams.get('to');
            date = domain.moveCalendarDay(date, 1)
        ) {
            days.push(
                projectDay(
                    {
                        date,
                        state: date === '2026-11-10' ? 'partial' : 'free',
                        can_start: true,
                        can_end: selected
                            ? date >= domain.moveCalendarDay(selected, 3)
                            : null,
                    },
                    selected,
                ),
            );
        }

        request.resolve({
            ok,
            json: async () => ({
                data: {
                    busy: [],
                    seasons: {},
                    interval_semantics: 'half_open',
                    pickup_time: '12:00',
                    return_time: '12:00',
                    selected_starts_on: selected,
                    day_availability: days,
                },
            }),
        });
        await flush();
    };
    const triggers = fields.querySelectorAll('button');
    assert.equal(pending.length, 0, 'normal setup leaves a hidden picker lazy');

    if (initializeHidden) {
        initialize(calendar);
        await reply(pending[0]);

        return { document, popup, grid };
    }

    triggers[0].focus();
    key('Enter');
    assert.equal(pending.length, 1);
    await reply(pending[0]);
    assert.equal(document.activeElement.dataset.calendarDay, '2026-11-07');
    const chooseStart = () => {
        key('Enter');
        assert.equal(start.value, '2026-11-07');
        assert.equal(pending.length, 2);

        return pending[1];
    };

    return {
        document,
        start,
        end,
        calendar,
        popup,
        grid,
        retry,
        message,
        pending,
        outside,
        triggers,
        clear,
        previous,
        next,
        key,
        chooseStart,
        reply,
        finishClose: () => {
            for (const callback of closing.values()) {
                callback();
            }

            closing.clear();
        },
    };
}

for (const locale of ['en', 'ru', 'uk']) {
    test(`actual calendar request and strict parser retain partial return days and Escape focus (${locale})`, async () => {
        const ui = await mount(locale);
        const request = ui.chooseStart();
        assert.equal(
            request.url.searchParams.get('selected_starts_on'),
            '2026-11-07',
        );
        assert.equal(request.url.searchParams.has('starts_on'), false);
        assert.equal(
            ui.document.activeElement === ui.grid,
            true,
            'loading keeps focus on a stable picker node',
        );
        assert.equal(ui.grid.getAttribute('aria-busy'), 'true');
        await ui.reply(request);
        assert.equal(ui.retry.hidden, true);
        assert.notEqual(ui.message.textContent, 'calendar_error');
        const partial = ui.grid.querySelector(
            '[data-calendar-day="2026-11-10"]',
        );
        assert.equal(partial.dataset.partial, 'true');
        assert.equal(partial.disabled, false);
        assert.equal(ui.document.activeElement === partial, true);
        assert.equal(ui.key('Escape').defaultPrevented, true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
        assert.equal(ui.document.activeElement === ui.triggers[0], true);
        assert.equal(ui.popup.hidden, true);
    });
}

// This boundary replay models the captured WebKit mouse activation: focus falls
// to BODY before click. Production handlers must establish the keyboard owner;
// keyboard assertions below bubble from that actual owner, never a chosen node.
function unfocusedMouseClick(ui, button) {
    ui.document.activeElement = ui.document.body;
    button.click();
}

async function keyboardDecember(ui) {
    ui.next.focus();
    ui.key('Enter');
    await ui.reply(ui.pending.at(-1));
    assert.equal(ui.pending.at(-1).url.searchParams.get('to'), '2026-12-31');
}

for (const reduced of [false, true]) {
    test(`unfocused next/previous mouse actions keep enabled controls owned and hand off the minimum boundary (reduced=${reduced})`, async () => {
        const ui = await mount('en', reduced);
        unfocusedMouseClick(ui, ui.next);
        assert.equal(ui.document.activeElement === ui.next, true);
        assert.equal(ui.next.focusOptions?.preventScroll, true);
        assert.equal(ui.grid.getAttribute('aria-busy'), 'true');
        await ui.reply(ui.pending.at(-1));
        assert.equal(ui.document.activeElement === ui.next, true);

        unfocusedMouseClick(ui, ui.next);
        await ui.reply(ui.pending.at(-1));
        unfocusedMouseClick(ui, ui.previous);
        assert.equal(ui.previous.disabled, false);
        assert.equal(ui.document.activeElement === ui.previous, true);
        assert.equal(ui.previous.focusOptions?.preventScroll, true);
        await ui.reply(ui.pending.at(-1));
        assert.equal(ui.document.activeElement === ui.previous, true);

        unfocusedMouseClick(ui, ui.previous);
        assert.equal(ui.previous.disabled, true);
        assert.equal(ui.document.activeElement === ui.grid, true);
        assert.equal(ui.grid.focusOptions?.preventScroll, true);
        await ui.reply(ui.pending.at(-1));
        assert.equal(
            ui.document.activeElement.dataset.calendarDay,
            '2026-11-07',
        );
        assert.equal(ui.key('Escape').defaultPrevented, true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
        assert.equal(ui.document.activeElement === ui.triggers[0], true);
    });

    for (const ok of [true, false]) {
        test(`maximum month retires an unfocused next control before disabling it (ok=${ok}, reduced=${reduced})`, async () => {
            const ui = await mount('en', reduced);
            // Use the real input listener to reach the last adjacent month,
            // rather than replacing the initializer's bounds or internal state.
            ui.start.value = '2028-10-01';
            ui.start.dispatchEvent(
                new BoundaryEvent('input', { bubbles: true }),
            );
            await ui.reply(ui.pending.at(-1));
            unfocusedMouseClick(ui, ui.next);
            assert.equal(ui.next.disabled, true);
            assert.equal(ui.document.activeElement === ui.grid, true);
            assert.equal(ui.grid.getAttribute('aria-busy'), 'true');
            await ui.reply(ui.pending.at(-1), ok);
            assert.equal(ui.retry.hidden, ok);
            assert.equal(
                ok
                    ? ui.document.activeElement.dataset.calendarDay ===
                          '2028-11-01'
                    : ui.document.activeElement === ui.grid,
                true,
            );
            assert.equal(ui.key('Escape').defaultPrevented, true);
            assert.equal(ui.popup.inert, true);
            ui.finishClose();
            assert.equal(ui.document.activeElement === ui.triggers[0], true);
        });

        test(`unfocused retry and clear keep keyboard ownership through async completion (ok=${ok}, reduced=${reduced})`, async () => {
            const ui = await mount('en', reduced);
            await ui.reply(ui.chooseStart(), false);
            assert.equal(ui.retry.hidden, false);
            unfocusedMouseClick(ui, ui.retry);
            assert.equal(ui.retry.hidden, true);
            assert.equal(ui.document.activeElement === ui.grid, true);
            assert.equal(ui.grid.focusOptions?.preventScroll, true);
            await ui.reply(ui.pending.at(-1), ok);
            assert.equal(ui.retry.hidden, ok);
            assert.equal(
                ok
                    ? ui.document.activeElement.dataset.calendarDay ===
                          '2026-11-10'
                    : ui.document.activeElement === ui.grid,
                true,
            );

            unfocusedMouseClick(ui, ui.clear);
            assert.equal(ui.start.value, '');
            assert.equal(ui.end.value, '');
            assert.equal(ui.document.activeElement === ui.clear, true);
            assert.equal(ui.clear.focusOptions?.preventScroll, true);
            await ui.reply(ui.pending.at(-1), ok);
            assert.equal(ui.document.activeElement === ui.clear, true);
            assert.equal(ui.key('Escape').defaultPrevented, true);
            assert.equal(ui.popup.inert, true);
            ui.finishClose();
            assert.equal(ui.document.activeElement === ui.triggers[0], true);
        });
    }

    test(`failed next and minimum-boundary previous retain an Escape path (reduced=${reduced})`, async () => {
        const ui = await mount('en', reduced);
        await keyboardDecember(ui);
        unfocusedMouseClick(ui, ui.previous);
        assert.equal(ui.previous.disabled, true);
        assert.equal(ui.document.activeElement === ui.grid, true);
        await ui.reply(ui.pending.at(-1), false);
        assert.equal(ui.document.activeElement === ui.grid, true);
        assert.equal(ui.retry.hidden, false);
        assert.equal(ui.key('Escape').defaultPrevented, true);
        ui.finishClose();

        ui.triggers[0].click();
        await ui.reply(ui.pending.at(-1));
        unfocusedMouseClick(ui, ui.next);
        await ui.reply(ui.pending.at(-1), false);
        assert.equal(ui.document.activeElement === ui.next, true);
        assert.equal(ui.retry.hidden, false);
        assert.equal(ui.key('Escape').defaultPrevented, true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
    });

    test(`PageDown/PageUp success and failure preserve grid-owned keyboard navigation (reduced=${reduced})`, async () => {
        const ui = await mount('en', reduced);
        ui.key('PageDown');
        assert.equal(ui.document.activeElement === ui.grid, true);
        await ui.reply(ui.pending.at(-1));
        assert.equal(
            ui.document.activeElement.dataset.calendarDay,
            '2026-12-07',
        );
        ui.key('PageUp');
        assert.equal(ui.document.activeElement === ui.grid, true);
        await ui.reply(ui.pending.at(-1), false);
        assert.equal(ui.document.activeElement === ui.grid, true);
        assert.equal(ui.key('Escape').defaultPrevented, true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
    });
}

test('rapid next/previous mouse requests cannot let the stale response take focus', async () => {
    const ui = await mount();
    unfocusedMouseClick(ui, ui.next);
    const obsolete = ui.pending.at(-1);
    unfocusedMouseClick(ui, ui.previous);
    const current = ui.pending.at(-1);
    assert.equal(obsolete.signal.aborted, true);
    assert.equal(ui.document.activeElement === ui.grid, true);
    await ui.reply(current);
    const owner = ui.document.activeElement;
    await ui.reply(obsolete);
    assert.equal(ui.document.activeElement === owner, true);
    assert.equal(owner.dataset.calendarDay, '2026-11-07');
    assert.equal(ui.key('Escape').defaultPrevented, true);
});

for (const leave of ['Escape', 'outside']) {
    test(`late month result cannot steal focus after ${leave}`, async () => {
        const ui = await mount();
        unfocusedMouseClick(ui, ui.next);
        const request = ui.pending.at(-1);
        assert.equal(ui.document.activeElement === ui.next, true);

        if (leave === 'Escape') {
            assert.equal(ui.key('Escape').defaultPrevented, true);
            ui.finishClose();
        } else {
            ui.popup.dispatchEvent(
                new BoundaryEvent('click', {
                    target: ui.popup,
                    clientX: 0,
                    clientY: 0,
                }),
            );
            ui.finishClose();
            ui.outside.focus();
        }

        const owner = ui.document.activeElement;
        await ui.reply(request);
        assert.equal(ui.document.activeElement === owner, true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
    });
}

test('inline month mouse activation retains native scrolling semantics', async () => {
    const ui = await mount();
    delete ui.popup.dataset.datePopover;
    unfocusedMouseClick(ui, ui.next);
    assert.equal(ui.document.activeElement === ui.next, true);
    assert.equal(ui.next.focusOptions?.preventScroll, false);
    await ui.reply(ui.pending.at(-1));
    assert.equal(ui.document.activeElement === ui.next, true);
});

test('pickup arrows skip rendered server-disabled partial periods without losing the enabled tab stop', async () => {
    // Occupancy10Nov noon→11Nov noon:7→10 touches safely;8/9/10 cannot
    // start a three-day period;11 is partial but a valid noon pickup.
    const projectDay = (row, selected) => ({
        ...row,
        state: ['2026-11-10', '2026-11-11'].includes(row.date)
            ? 'partial'
            : 'free',
        can_start: !['2026-11-08', '2026-11-09', '2026-11-10'].includes(
            row.date,
        ),
        can_end:
            selected === '2026-11-07' ? row.date === '2026-11-10' : row.can_end,
    });
    const ui = await mount('en', false, false, projectDay);
    await ui.reply(ui.chooseStart());
    ui.key('Escape');
    ui.finishClose();
    ui.key('Enter');
    await ui.reply(ui.pending[2]);
    assert.equal(
        ui.grid.querySelector('[data-calendar-day="2026-11-08"]').disabled,
        true,
    );
    assert.equal(
        ui.grid.querySelector('[data-calendar-day="2026-11-11"]').disabled,
        false,
    );
    ui.key('ArrowRight');
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-11-11');
    assert.deepEqual(
        ui.grid
            .querySelectorAll('[data-calendar-day]:not(:disabled)')
            .filter((button) => button.tabIndex === 0)
            .map((button) => button.dataset.calendarDay),
        ['2026-11-11'],
    );
    ui.key('Enter');
    assert.equal(ui.start.value, '2026-11-11');
    assert.equal(
        ui.pending[3].url.searchParams.get('selected_starts_on'),
        '2026-11-11',
    );
    await ui.reply(ui.pending[3]);
    assert.equal(ui.retry.hidden, true);
});

test('pickup arrows load an unrendered month instead of treating unknown capabilities as blocked', async () => {
    const ui = await mount();
    ui.key('PageDown');
    assert.equal(ui.pending.length, 2, 'one next-month request begins');
    assert.equal(ui.pending[1].url.searchParams.get('to'), '2026-12-31');
    await ui.reply(ui.pending[1]);
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-12-07');
});

for (const reduced of [false, true]) {
    test(`Escape while the selected-start request is pending stays closed after its response (reduced=${reduced})`, async () => {
        const ui = await mount('en', reduced);
        const request = ui.chooseStart();
        assert.equal(ui.document.activeElement === ui.grid, true);
        ui.key('Escape');
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
        assert.equal(ui.document.activeElement === ui.triggers[0], true);
        assert.equal(ui.popup.hidden, true);
        await ui.reply(request);
        assert.equal(ui.document.activeElement === ui.triggers[0], true);
        assert.equal(ui.popup.inert, true);
        ui.finishClose();
        assert.equal(ui.popup.hidden, true);
    });
}

test('an async response does not steal focus after outside dismisses the modal', async () => {
    const ui = await mount();
    const request = ui.chooseStart();
    ui.popup.dispatchEvent(
        new BoundaryEvent('click', {
            target: ui.popup,
            clientX: 0,
            clientY: 0,
        }),
    );
    ui.finishClose();
    ui.outside.focus();
    assert.equal(ui.popup.inert, true);
    await ui.reply(request);
    assert.equal(ui.document.activeElement === ui.outside, true);
    assert.equal(ui.popup.inert, true);
    ui.finishClose();
});
test('an async response preserves focus moved to another control inside the open picker', async () => {
    const ui = await mount();
    const request = ui.chooseStart();
    ui.clear.focus();
    assert.equal(ui.popup.inert, false);
    await ui.reply(request);
    assert.equal(ui.retry.hidden, true);
    assert.equal(ui.document.activeElement === ui.clear, true);
});
test('month navigation keeps enabled controls focused and hands off a boundary control before disabling it', async () => {
    const ui = await mount();
    ui.next.focus();
    ui.key('Enter');
    await ui.reply(ui.pending[1]);
    assert.equal(ui.document.activeElement === ui.next, true);
    ui.previous.focus();
    ui.key('Enter');
    assert.equal(ui.previous.disabled, true);
    assert.equal(ui.document.activeElement === ui.grid, true);
    await ui.reply(ui.pending[2]);
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-11-07');
    ui.key('Escape');
    ui.finishClose();
    assert.equal(ui.document.activeElement === ui.triggers[0], true);
});
test('a hidden initial calendar render never captures focus', async () => {
    const ui = await mount('en', false, true);
    assert.equal(ui.popup.hidden, true);
    assert.equal(ui.document.activeElement === ui.document.body, true);
});

test('popup opening, keyboard navigation and refreshed focus never request page scrolling', async () => {
    const ui = await mount();
    assert.equal(ui.document.activeElement.focusOptions?.preventScroll, true);
    ui.key('ArrowRight');
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-11-08');
    assert.equal(ui.document.activeElement.focusOptions?.preventScroll, true);
    ui.key('Enter');
    await ui.reply(ui.pending[1]);
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-11-11');
    assert.equal(ui.document.activeElement.focusOptions?.preventScroll, true);
    ui.key('PageDown');
    await ui.reply(ui.pending[2]);
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-12-11');
    assert.equal(ui.document.activeElement.focusOptions?.preventScroll, true);
});

test('the same calendar initializer retains native scrolling for inline keyboard focus', async () => {
    const ui = await mount();
    // Remove only the popup boundary marker: the actual calendar initializer's
    // nearest-popup predicate now follows its inline-calendar branch.
    delete ui.popup.dataset.datePopover;
    ui.key('ArrowRight');
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-11-08');
    assert.equal(
        Boolean(ui.document.activeElement.focusOptions?.preventScroll),
        false,
    );
    ui.key('PageDown');
    await ui.reply(ui.pending[1]);
    assert.equal(ui.document.activeElement.dataset.calendarDay, '2026-12-08');
    assert.equal(
        Boolean(ui.document.activeElement.focusOptions?.preventScroll),
        false,
    );
});
test('a genuine availability failure retains a focusable Escape path and retry', async () => {
    const ui = await mount();
    const request = ui.chooseStart();
    await ui.reply(request, false);
    assert.equal(ui.message.textContent, 'calendar_error');
    assert.equal(ui.retry.hidden, false);
    assert.equal(ui.document.activeElement === ui.grid, true);
    ui.key('Escape');
    assert.equal(ui.popup.inert, true);
    ui.finishClose();
    assert.equal(ui.document.activeElement === ui.triggers[0], true);
});

for (const locale of ['en', 'ru', 'uk']) {
    test(`reopening pickup allows the next day while the new return still needs three days (${locale})`, async () => {
        const ui = await mount(locale);
        await ui.reply(ui.chooseStart());
        ui.key('Escape');
        ui.finishClose();
        ui.key('Enter');
        await ui.reply(ui.pending[2]);
        assert.equal(ui.calendar.dataset.pick, 'start');
        assert.equal(
            ui.document.activeElement.dataset.calendarDay,
            '2026-11-07',
        );
        assert.equal(
            ui.grid.querySelector('[data-calendar-day="2026-11-08"]').disabled,
            false,
        );
        assert.equal(
            ui.grid.querySelector('[data-calendar-day="2026-11-09"]').disabled,
            false,
        );
        ui.key('ArrowRight');
        assert.equal(
            ui.document.activeElement.dataset.calendarDay,
            '2026-11-08',
        );
        ui.key('Enter');
        assert.equal(ui.start.value, '2026-11-08');
        const refreshed = ui.pending[3];
        assert.equal(
            refreshed.url.searchParams.get('selected_starts_on'),
            '2026-11-08',
        );
        await ui.reply(refreshed);
        assert.equal(ui.calendar.dataset.pick, 'end');
        assert.equal(ui.retry.hidden, true);
        assert.equal(
            ui.grid.querySelector('[data-calendar-day="2026-11-10"]').disabled,
            true,
        );
        assert.equal(
            ui.grid.querySelector('[data-calendar-day="2026-11-11"]').disabled,
            false,
        );
        assert.equal(
            ui.document.activeElement.dataset.calendarDay,
            '2026-11-11',
        );
        ui.key('Enter');
        assert.equal(ui.end.value, '2026-11-11');
    });
}
