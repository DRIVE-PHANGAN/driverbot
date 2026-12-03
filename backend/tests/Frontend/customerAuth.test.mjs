import assert from 'node:assert/strict';
import test from 'node:test';
import {
    setupCustomerBotLogin,
    setupAuthDisclosures,
} from '../../resources/js/website/customerAuth.ts';

const flush = async () => {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
};

function fixture(fetch, blocked = false) {
    const doc = new EventTarget();
    doc.hidden = false;
    const button = {
        disabled: false,
        focused: false,
        focus() {
            this.focused = true;
        },
    };
    const form = new EventTarget();
    form.querySelector = () => button;
    form.setAttribute = () => {};
    form.removeAttribute = () => {};
    form.submissions = 0;
    form.requestSubmit = () => {
        if (blocked) {
            throw new Error('Navigation unavailable');
        }

        const event = new Event('submit', { cancelable: true });

        if (form.dispatchEvent(event)) {
            form.submissions++;
        }
    };
    const status = {};
    const root = {
        dataset: {
            expiresIn: '300',
            pollUrl: '/ru/account/telegram/poll',
            readyMessage: 'Confirmed',
            expiredMessage: 'Expired',
            state: 'waiting',
        },
        querySelector: (selector) =>
            selector === '[data-bot-status]' ? status : form,
    };
    doc.querySelector = () => root;
    const win = new EventTarget();
    win.fetch = fetch;
    win.location = { reload() {} };

    return { doc, win, button, form, root, status };
}

test('confirmed status automatically submits the existing CSRF form exactly once', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    let requests = 0;
    const f = fixture(async (_url, options) => {
        requests++;
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.cache, 'no-store');

        return { ok: true, json: async () => ({ data: { status: 'ready' } }) };
    });
    setupCustomerBotLogin(f.doc, f.win);
    assert.equal(f.form.hidden, true);
    t.mock.timers.tick(2000);
    await flush();
    assert.equal(f.form.submissions, 1);
    assert.equal(f.root.dataset.state, 'ready');
    f.doc.dispatchEvent(new Event('visibilitychange'));
    f.form.requestSubmit();
    t.mock.timers.tick(20000);
    await flush();
    assert.equal(f.form.submissions, 1);
    assert.equal(requests, 1);
});

test('hidden tab never consumes a challenge; returning checks immediately', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    let resolve;
    const f = fixture(
        () =>
            new Promise((done) => {
                resolve = done;
            }),
    );
    setupCustomerBotLogin(f.doc, f.win);
    t.mock.timers.tick(2000);
    f.doc.hidden = true;
    resolve({ ok: true, json: async () => ({ data: { status: 'ready' } }) });
    await flush();
    assert.equal(f.form.submissions, 0);
    f.doc.hidden = false;
    f.doc.dispatchEvent(new Event('visibilitychange'));
    resolve({ ok: true, json: async () => ({ data: { status: 'ready' } }) });
    await flush();
    assert.equal(f.form.submissions, 1);
});

test('blocked automatic navigation exposes and focuses a usable POST fallback', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const f = fixture(
        async () => ({
            ok: true,
            json: async () => ({ data: { status: 'ready' } }),
        }),
        true,
    );
    setupCustomerBotLogin(f.doc, f.win);
    t.mock.timers.tick(2000);
    await flush();
    assert.equal(f.form.hidden, false);
    assert.equal(f.button.disabled, false);
    assert.equal(f.button.focused, true);
});

test('expired and rejected challenges stop polling without submitting', async (t) => {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    const f = fixture(async () => ({ ok: false, status: 422 }));
    setupCustomerBotLogin(f.doc, f.win);
    t.mock.timers.tick(2000);
    await flush();
    assert.equal(f.status.textContent, 'Expired');
    assert.equal(f.root.dataset.state, 'expired');
    assert.equal(f.form.submissions, 0);
    assert.equal(f.button.disabled, true);
});

test('auth disclosures remove hidden controls from keyboard focus and respect reduced motion', () => {
    const summary = new EventTarget();
    summary.setAttribute = (_name, value) => {
        summary.expanded = value;
    };
    summary.getAttribute = () => summary.expanded;
    summary.focus = () => {
        summary.focused = true;
    };
    const content = { scrollHeight: 220, inert: false };
    const details = new EventTarget();
    details.open = false;
    details.style = { setProperty() {} };
    details.classList = { add() {}, remove() {} };
    details.contains = () => true;
    details.querySelector = (selector) =>
        selector === 'summary' ? summary : content;
    setupAuthDisclosures(
        { querySelectorAll: () => [details] },
        { matchMedia: () => ({ matches: true }), addEventListener() {} },
    );
    assert.equal(content.inert, true);
    summary.dispatchEvent(new Event('click', { cancelable: true }));
    assert.equal(details.open, true);
    assert.equal(content.inert, false);
    const escape = new Event('keydown');
    escape.key = 'Escape';
    details.dispatchEvent(escape);
    assert.equal(details.open, false);
    assert.equal(summary.expanded, 'false');
    assert.equal(content.inert, true);
    assert.equal(summary.focused, true);
});
