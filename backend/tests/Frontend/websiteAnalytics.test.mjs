import test from 'node:test';
import assert from 'node:assert/strict';
import {
    analyticsEvent,
    setupAnalytics,
} from '../../resources/js/website/analytics.ts';

// No browser, Google script or network is loaded: head.append is a local spy.
function fixture({
    consent = true,
    config = true,
    href = 'https://rent.example.invalid/en/cars',
} = {}) {
    const events = new EventTarget();
    const scripts = [];
    let granted = consent;
    const listeners = [];
    const browser = { location: { href } };

    if (consent !== undefined && consent !== null) {
        browser.driveAnalyticsConsent = {
            isGranted: () => granted,
            subscribe: (listener) => {
                listeners.push(listener);

                return () => {};
            },
        };
    }

    const node = {
        nonce: 'synthetic-nonce',
        textContent: JSON.stringify({
            measurement_id: 'G-TEST1234',
            page_location: 'https://rent.example.invalid/en/cars',
            page_title: 'Drive Phangan - cars',
        }),
        getAttribute: () => 'synthetic-nonce',
    };
    const doc = {
        querySelector: (selector) =>
            selector === '[data-website-analytics]'
                ? config
                    ? node
                    : null
                : scripts.find((script) => !script.removed),
        createElement: () => ({
            remove() {
                this.removed = true;
            },
        }),
        head: { append: (script) => scripts.push(script) },
        addEventListener: (...args) => events.addEventListener(...args),
        removeEventListener: (...args) => events.removeEventListener(...args),
    };

    return {
        browser,
        doc,
        node,
        scripts,
        grant(value) {
            granted = value;
            listeners.forEach((listener) => listener());
        },
        event(detail) {
            const event = new Event('drive:analytics');
            event.detail = detail;
            events.dispatchEvent(event);
        },
        commands() {
            return (browser.dataLayer || []).map((args) => Array.from(args));
        },
    };
}

test('analytics rejects PII, arbitrary event fields and private funnel names', () => {
    const input = {
        event: 'vehicle_view',
        vehicle_id: 12,
        name: 'PRIVATE',
        phone: '+12025550123',
        email: 'private@example.invalid',
        token: 'SECRET',
        page_location: 'https://evil.invalid/?secret',
        query: 'PRIVATE',
        reference: 'PRIVATE',
    };
    assert.deepEqual(analyticsEvent(input), {
        event: 'vehicle_view',
        vehicle_id: 12,
    });
    assert.deepEqual(
        analyticsEvent({
            ...input,
            event: 'date_selection',
            starts_on: '2030-01-01',
        }),
        { event: 'date_selection' },
    );
    assert.deepEqual(
        analyticsEvent({ ...input, event: 'channel_click', channel: 'phone' }),
        { event: 'channel_click', channel: 'phone' },
    );
    assert.deepEqual(
        analyticsEvent({ event: 'channel_click', channel: '+12025550123' }),
        { event: 'channel_click' },
    );

    for (const event of [
        'booking_success',
        'booking_start',
        'page_view',
        'login',
        'PRIVATE',
    ]) {
        assert.equal(analyticsEvent({ event }), null);
    }

    for (const vehicle_id of [Infinity, -1, '12', 1.5]) {
        assert.deepEqual(
            analyticsEvent({ event: 'vehicle_view', vehicle_id }),
            { event: 'vehicle_view' },
        );
    }
});

test('off, missing consent, denied consent and private/token/query pages load nothing', () => {
    for (const options of [
        { config: false },
        { consent: null },
        { consent: false },
        ...[
            'http://rent.example.invalid/en/cars',
            'https://rent.example.invalid/en/account',
            'https://rent.example.invalid/en/book/12',
            'https://rent.example.invalid/en/requests/SECRET',
            'https://rent.example.invalid/website/preview',
            'https://rent.example.invalid/dashboard',
            'https://rent.example.invalid/en/cars?q=PRIVATE',
            'https://rent.example.invalid/en/cars#token',
        ].map((href) => ({ href })),
    ]) {
        const f = fixture(options);
        setupAnalytics(f.doc, f.browser);
        f.event({ event: 'vehicle_view', vehicle_id: 12 });
        assert.equal(f.scripts.length, 0);
        assert.deepEqual(f.commands(), []);
    }
});

test('consent starts exactly one transport, sanitizes events, never auto-pageviews', () => {
    const f = fixture({ consent: false });
    setupAnalytics(f.doc, f.browser);
    f.grant(true);
    f.grant(true);
    setupAnalytics(f.doc, f.browser);
    assert.equal(f.scripts.length, 1);
    assert.equal(f.scripts[0].referrerPolicy, 'no-referrer');
    assert.equal(f.scripts[0].nonce, 'synthetic-nonce');
    const config = f.commands()[1];
    assert.equal(config[0], 'config');
    assert.equal(config[2].send_page_view, false);
    assert.equal(config[2].allow_google_signals, false);
    assert.equal(config[2].allow_ad_personalization_signals, false);
    assert.equal(config[2].page_referrer, '');
    f.event({
        event: 'vehicle_view',
        vehicle_id: 12,
        phone: 'PRIVATE',
        page_location: 'PRIVATE',
        name: 'PRIVATE',
    });
    f.event({ event: 'booking_success', reference: 'SECRET' });
    assert.deepEqual(f.commands()[2], [
        'event',
        'vehicle_view',
        {
            vehicle_id: 12,
            send_to: 'G-TEST1234',
            page_location: 'https://rent.example.invalid/en/cars',
            page_referrer: '',
            page_title: 'Drive Phangan - cars',
        },
    ]);
    assert.equal(f.commands().length, 3);
    assert.doesNotMatch(JSON.stringify(f.commands()), /PRIVATE|SECRET/);
});

test('existing GTM or Google tag is never joined or installed twice, including deferred grant', () => {
    for (const key of ['gtag', 'dataLayer', 'google_tag_manager']) {
        const f = fixture();
        f.browser[key] = key === 'gtag' ? () => {} : [];
        setupAnalytics(f.doc, f.browser);
        assert.equal(f.scripts.length, 0);
    }

    const f = fixture({ consent: false });
    setupAnalytics(f.doc, f.browser);
    f.browser.gtag = () => {};
    f.browser.dataLayer = ['foreign-command'];
    f.grant(true);
    assert.equal(f.scripts.length, 0);
    assert.deepEqual(f.browser.dataLayer, ['foreign-command']);
    assert.equal(f.browser['ga-disable-G-TEST1234'], undefined);
});

test('revoke removes queue/listener/script, disables GA and never sends denied pings', () => {
    const f = fixture();
    setupAnalytics(f.doc, f.browser);
    f.grant(false);
    assert.equal(f.browser['ga-disable-G-TEST1234'], true);
    assert.equal(f.scripts[0].removed, true);
    f.event({ event: 'channel_click', channel: 'phone' });
    f.grant(true);
    assert.deepEqual(f.commands(), []);
    assert.equal(f.scripts.length, 1);
});

test('consent failures and navigation to private paths fail closed', () => {
    const f = fixture();
    f.browser.driveAnalyticsConsent.isGranted = () => {
        throw new Error('CMP unavailable');
    };
    setupAnalytics(f.doc, f.browser);
    assert.equal(f.scripts.length, 0);
    const g = fixture();
    setupAnalytics(g.doc, g.browser);
    g.browser.location.href = 'https://rent.example.invalid/en/account';
    g.event({ event: 'vehicle_view', vehicle_id: 12 });
    assert.equal(g.browser['ga-disable-G-TEST1234'], true);
    assert.deepEqual(g.commands(), []);
});
