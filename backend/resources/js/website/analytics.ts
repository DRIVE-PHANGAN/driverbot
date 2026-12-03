export type AnalyticsConsent = {
    // Must represent this visitor's current analytics choice, not owner approval.
    isGranted: () => boolean;
    subscribe: (listener: () => void) => () => void;
};
declare global {
    interface Window {
        driveAnalyticsConsent?: AnalyticsConsent;
    }
}
type AnalyticsConfig = {
    measurement_id: string;
    page_location: string;
    page_title: string;
};
type AnalyticsWindow = Window & {
    driveAnalyticsConsent?: AnalyticsConsent;
    dataLayer?: unknown[];
    gtag?: (...args: unknown[]) => void;
    google_tag_manager?: unknown;
    driveAnalyticsInstalled?: boolean;
    [key: `ga-disable-${string}`]: unknown;
};

export function analyticsEvent(
    input: unknown,
): Record<string, string | number> | null {
    if (!input || typeof input !== 'object') {
        return null;
    }

    const value = input as Record<string, unknown>;

    if (
        !['vehicle_view', 'date_selection', 'channel_click'].includes(
            String(value.event),
        )
    ) {
        return null;
    }

    const safe: Record<string, string | number> = {
        event: String(value.event),
    };

    if (
        value.event === 'vehicle_view' &&
        typeof value.vehicle_id === 'number' &&
        Number.isSafeInteger(value.vehicle_id) &&
        value.vehicle_id > 0
    ) {
        safe.vehicle_id = value.vehicle_id;
    }

    if (
        value.event === 'channel_click' &&
        typeof value.channel === 'string' &&
        ['telegram', 'whatsapp', 'email', 'phone', 'maps'].includes(
            value.channel,
        )
    ) {
        safe.channel = value.channel;
    }

    return safe;
}

export function setupAnalytics(doc: Document, runtimeWindow: Window): void {
    const browser = runtimeWindow as AnalyticsWindow;
    const node = doc.querySelector('[data-website-analytics]');
    const consent = browser.driveAnalyticsConsent;

    // No CMP is installed by this adapter. Missing/invalid consent means no load.
    if (
        !node ||
        !consent ||
        typeof consent.isGranted !== 'function' ||
        typeof consent.subscribe !== 'function' ||
        browser.driveAnalyticsInstalled ||
        browser.gtag ||
        browser.dataLayer ||
        browser.google_tag_manager ||
        doc.querySelector('script[src*="googletagmanager.com/"]')
    ) {
        return;
    }

    let config: AnalyticsConfig;

    try {
        config = JSON.parse(node.textContent || 'null');

        if (
            !config ||
            !/^G-[A-Z0-9]{4,20}$/.test(config.measurement_id) ||
            !/^Drive Phangan - (home|cars|scooters|vehicles|terms|privacy|contact)$/.test(
                config.page_title,
            )
        ) {
            return;
        }

        const safeLocation = new URL(config.page_location);
        const current = new URL(browser.location.href);

        if (
            safeLocation.origin !== current.origin ||
            current.protocol !== 'https:' ||
            current.search ||
            current.hash ||
            safeLocation.search ||
            safeLocation.hash ||
            safeLocation.username ||
            safeLocation.password ||
            !/^\/(en|ru|uk)(?:\/(cars|scooters|vehicles|terms|privacy|contact))?$/.test(
                safeLocation.pathname,
            ) ||
            !/^\/(en|ru|uk)(?:\/(cars|scooters)|\/vehicles\/[0-9]+-[^/]+|\/policies\/(terms|privacy|contact))?$/.test(
                current.pathname,
            )
        ) {
            return;
        }
    } catch {
        return;
    }

    browser.driveAnalyticsInstalled = true;
    let started = false;
    let revoked = false;
    let script: HTMLScriptElement | undefined;
    const granted = () => {
        try {
            return consent.isGranted() === true;
        } catch {
            return false;
        }
    };
    const publicLocation = () => {
        const current = new URL(browser.location.href);

        return (
            current.origin === new URL(config.page_location).origin &&
            !current.search &&
            !current.hash &&
            /^\/(en|ru|uk)(?:\/(cars|scooters)|\/vehicles\/[0-9]+-[^/]+|\/policies\/(terms|privacy|contact))?$/.test(
                current.pathname,
            )
        );
    };
    const stop = () => {
        revoked = true;

        // Never alter a foreign tag/queue discovered while waiting for consent.
        if (started) {
            browser[`ga-disable-${config.measurement_id}`] = true;
            browser.dataLayer?.splice(0);
            script?.remove();
        }

        doc.removeEventListener('drive:analytics', send);
        // Do not send a denied-consent ping. Re-grant requires a fresh page.
    };
    const send = (event: Event) => {
        if (revoked || !granted() || !publicLocation()) {
            stop();

            return;
        }

        const payload = analyticsEvent((event as CustomEvent).detail);

        if (payload) {
            const { event: name, ...properties } = payload;
            browser.gtag?.('event', name, {
                ...properties,
                send_to: config.measurement_id,
                page_location: config.page_location,
                page_referrer: '',
                page_title: config.page_title,
            });
        }
    };
    const update = () => {
        if (revoked) {
            return;
        }

        if (!granted()) {
            if (started) {
                stop();
            }

            return;
        }

        if (started) {
            return;
        }

        if (
            !publicLocation() ||
            browser.gtag ||
            browser.dataLayer ||
            browser.google_tag_manager ||
            doc.querySelector('script[src*="googletagmanager.com/"]')
        ) {
            stop();

            return;
        }

        started = true;
        browser.dataLayer = [];
        browser.gtag = function () {
            // Google's dataLayer command queue expects an Arguments object.
            // eslint-disable-next-line prefer-rest-params
            browser.dataLayer!.push(arguments);
        };
        browser.gtag('js', new Date());
        browser.gtag('config', config.measurement_id, {
            send_page_view: false,
            allow_google_signals: false,
            allow_ad_personalization_signals: false,
            page_location: config.page_location,
            page_referrer: '',
            page_title: config.page_title,
        });
        script = doc.createElement('script');
        script.async = true;
        script.src = `https://www.googletagmanager.com/gtag/js?id=${config.measurement_id}`;
        script.referrerPolicy = 'no-referrer';
        script.nonce = (node as HTMLElement).nonce || '';
        doc.head.append(script);
        doc.addEventListener('drive:analytics', send);
    };

    try {
        consent.subscribe(update);
        update();
    } catch {
        stop();
    }
}
