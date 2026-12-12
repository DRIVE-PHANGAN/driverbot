import {
    normalizeTheme,
    PREVIEW_MESSAGE,
    themeEffects,
    themeFontsUrl,
    themeVariables,
} from '@/lib/websiteTheme';
import type { WebsiteTheme } from '@/lib/websiteTheme';

// Behaviour of the new public design (WEBSITE_DESIGN=v2), ported from the owner's mockup.
// Language switching is done by real links (/en, /ru, /uk), so there is no client-side dictionary.

const WHATSAPP_URL = 'https://wa.me/66971819946';

function setupLanguages(): void {
    const box = document.querySelector<HTMLElement>('[data-v2-langs]');
    const toggle = box?.querySelector<HTMLButtonElement>(
        '[data-v2-lang-toggle]',
    );
    const menu = box?.querySelector<HTMLElement>('.v2-lang-menu');

    if (!box || !toggle || !menu) {
        return;
    }

    const open = (state: boolean) => {
        menu.hidden = !state;
        toggle.setAttribute('aria-expanded', String(state));
    };
    toggle.addEventListener('click', (event) => {
        event.stopPropagation();
        open(menu.hidden);
    });
    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Node) || !box.contains(event.target)) {
            open(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !menu.hidden) {
            open(false);
            toggle.focus();
        }
    });
}

function setupMobileMenu(): void {
    const header = document.querySelector<HTMLElement>('[data-v2-header]');
    const button = document.querySelector<HTMLButtonElement>(
        '[data-v2-menu-toggle]',
    );
    const menu = document.getElementById('v2-mnav');

    if (!header || !button || !menu) {
        return;
    }

    const place = () => {
        menu.style.top = `${header.getBoundingClientRect().bottom + 8}px`;
    };
    const open = (state: boolean) => {
        if (state) {
            place();
        }

        menu.hidden = !state;
        button.setAttribute('aria-expanded', String(state));
    };
    button.addEventListener('click', (event) => {
        event.stopPropagation();
        open(menu.hidden);
    });
    menu.querySelectorAll('a').forEach((link) =>
        link.addEventListener('click', () => open(false)),
    );
    document.addEventListener('click', (event) => {
        if (
            !menu.hidden &&
            event.target instanceof Node &&
            !menu.contains(event.target)
        ) {
            open(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !menu.hidden) {
            open(false);
            button.focus();
        }
    });
    window.addEventListener(
        'scroll',
        () => {
            if (!menu.hidden) {
                place();
            }
        },
        { passive: true },
    );
    window.addEventListener('resize', () => {
        if (window.innerWidth > 1080) {
            open(false);
        }
    });
}

// Phone: each slogan phrase fits on one line.
function fitHeroTitle(): void {
    const title = document.querySelector<HTMLElement>('.v2-hero .v2-h1');

    if (!title) {
        return;
    }

    title.style.fontSize = '';
    const base = parseFloat(getComputedStyle(title).fontSize);
    const width = title.clientWidth;
    let widest = 0;
    title.querySelectorAll('span').forEach((span) => {
        const range = document.createRange();
        range.selectNodeContents(span);
        widest = Math.max(widest, range.getBoundingClientRect().width);
    });

    if (widest > 0) {
        const limit = window.innerWidth > 760 ? base : 64;
        title.style.fontSize = `${Math.min(limit, Math.floor(((base * width) / widest) * 0.98))}px`;
    }
}

// Phone: footer menu and address stay on one line, shrinking the text if needed.
function fitFooter(): void {
    document
        .querySelectorAll<HTMLElement>('.v2-ftr nav, .v2-ftr address')
        .forEach((element) => {
            element.style.fontSize = '';

            if (window.innerWidth > 760) {
                return;
            }

            let size = parseFloat(getComputedStyle(element).fontSize);

            while (element.scrollWidth > element.clientWidth + 1 && size > 8) {
                size -= 0.5;
                element.style.fontSize = `${size}px`;
            }
        });
}

// Ride picker: touching a car or a scooter lights it up; a second tap opens its page.
function setupRidePicker(): void {
    const rides = document.querySelector<HTMLElement>('[data-v2-rides]');
    const picker = rides?.querySelector<HTMLElement>('.v2-rp');

    if (!rides || !picker) {
        return;
    }

    const noHover = window.matchMedia('(hover: none)');
    let litBeforeTouch: string | null = null;
    const zoneAt = (touch: Touch): string | null => {
        const element = document.elementFromPoint(touch.clientX, touch.clientY);
        const zone = element?.closest<HTMLElement | SVGElement>('[data-zone]');

        return zone && picker.contains(zone)
            ? (zone.dataset.zone ?? null)
            : null;
    };
    const light = (event: TouchEvent) => {
        const zone = event.touches[0] ? zoneAt(event.touches[0]) : null;

        if (zone) {
            rides.dataset.active = zone;
        }
    };
    picker.addEventListener(
        'touchstart',
        (event) => {
            litBeforeTouch = rides.dataset.active ?? null;
            light(event);
        },
        { passive: true },
    );
    picker.addEventListener('touchmove', light, { passive: true });
    picker
        .querySelectorAll<HTMLElement | SVGElement>('[data-zone]')
        .forEach((link) =>
            link.addEventListener('click', (event) => {
                if (!noHover.matches) {
                    return;
                }

                const zone = link.dataset.zone ?? null;

                if (litBeforeTouch !== zone) {
                    event.preventDefault();
                    rides.dataset.active = zone ?? '';
                    litBeforeTouch = zone;
                }
            }),
        );
    document.addEventListener('click', (event) => {
        if (
            !(event.target instanceof Element) ||
            !event.target.closest('.v2-rp [data-zone]')
        ) {
            delete rides.dataset.active;
        }
    });
}

function copyText(text: string): Promise<boolean> {
    try {
        return navigator.clipboard.writeText(text).then(
            () => true,
            () => false,
        );
    } catch {
        return Promise.resolve(false);
    }
}

const flashTimers = new WeakMap<HTMLElement, number>();

function flash(button: HTMLElement, ok: boolean): void {
    if (!ok) {
        return;
    }

    const label = button.dataset.label ?? button.innerHTML;
    button.dataset.label = label;
    button.classList.add('v2-is-done');
    button.textContent = button.dataset.done ?? '';
    window.clearTimeout(flashTimers.get(button));
    flashTimers.set(
        button,
        window.setTimeout(() => {
            button.innerHTML = label;
            button.classList.remove('v2-is-done');
        }, 2200),
    );
}

// Contacts: open/closed badge in Koh Phangan time (Mon–Sat 10:00–18:00), copy buttons, message builder.
function setupContacts(): void {
    const statuses = document.querySelectorAll<HTMLElement>('[data-status]');
    const hours = document.querySelectorAll<HTMLElement>('[data-hours] li');

    if (statuses.length > 0 || hours.length > 0) {
        const render = () => {
            const now = new Date(Date.now() + 7 * 3600e3);
            const day = now.getUTCDay();
            const minute = now.getUTCHours() * 60 + now.getUTCMinutes();
            const workday = day >= 1 && day <= 6;
            const open = workday && minute >= 600 && minute < 1080;
            let key = 'open';

            if (!open) {
                key =
                    workday && minute < 600
                        ? 'today'
                        : day >= 1 && day <= 5
                          ? 'tomorrow'
                          : 'monday';
            }

            statuses.forEach((element) => {
                element.textContent = element.dataset[key] ?? '';
                element.classList.toggle('v2-is-open', open);
            });
            hours.forEach((row) => {
                const today = row.dataset.days === '0' ? day === 0 : workday;
                row.classList.toggle('v2-tc-today', today);
            });
        };
        render();
        window.setInterval(render, 60e3);
    }

    document.querySelectorAll<HTMLElement>('[data-copy]').forEach((button) =>
        button.addEventListener('click', () => {
            void copyText(button.dataset.copy ?? '').then((ok) =>
                flash(button, ok),
            );
        }),
    );

    document.querySelectorAll<HTMLElement>('[data-builder]').forEach((box) => {
        const area = box.querySelector<HTMLTextAreaElement>('[data-msg-box]');
        const whatsapp = box.querySelector<HTMLAnchorElement>('[data-wa]');
        const telegram = box.querySelector<HTMLAnchorElement>('[data-tg]');
        const topics = [
            ...box.querySelectorAll<HTMLButtonElement>('.v2-tc-topic'),
        ];

        if (!area || !whatsapp || !telegram || topics.length === 0) {
            return;
        }

        const sync = () => {
            whatsapp.href = `${WHATSAPP_URL}?text=${encodeURIComponent(area.value.trim())}`;
        };
        const pick = (topic: HTMLButtonElement) => {
            topics.forEach((item) =>
                item.setAttribute('aria-pressed', String(item === topic)),
            );
            area.value = topic.dataset.msg ?? '';
            sync();
        };
        topics.forEach((topic) =>
            topic.addEventListener('click', () => pick(topic)),
        );
        area.addEventListener('input', sync);
        // The link still opens Telegram; the text is copied so it can be pasted there.
        telegram.addEventListener('click', () => {
            void copyText(area.value.trim()).then((ok) => flash(telegram, ok));
        });
        pick(
            topics.find(
                (topic) => topic.getAttribute('aria-pressed') === 'true',
            ) ?? topics[0],
        );
    });
}

// Live preview inside the admin "Website design" page: the unsaved theme arrives by postMessage
// from the admin origin only; values are re-checked before they touch the page.
function setupThemePreview(): void {
    const origin = document.body.dataset.designPreviewOrigin;

    if (!origin || window.parent === window) {
        return;
    }

    const mobile = window.matchMedia('(max-width: 760px)');
    let current: WebsiteTheme | null = null;
    const apply = () => {
        if (!current) {
            return;
        }

        const vars = themeVariables(current);
        vars['--tp-h1-size'] =
            `${mobile.matches ? Math.round(current.h1 * 0.7) : current.h1}px`;
        const targets = [
            document.documentElement,
            ...document.querySelectorAll<HTMLElement>('.v2-tp'),
        ];

        for (const target of targets) {
            for (const [name, value] of Object.entries(vars)) {
                target.style.setProperty(name, value);
            }
        }

        const root = document.documentElement;

        for (const name of root.getAttributeNames()) {
            if (
                name.startsWith('data-fx-') ||
                name === 'data-panel-fx' ||
                name === 'data-card-hover'
            ) {
                root.removeAttribute(name);
            }
        }

        for (const [name, value] of Object.entries(
            themeEffects(current).attributes,
        )) {
            root.setAttribute(name, value);
        }

        const fonts = themeFontsUrl(current);
        const link = document.querySelector<HTMLLinkElement>(
            'link[data-theme-preview-fonts]',
        );

        if (fonts && link?.href !== fonts) {
            link?.remove();
            const next = document.createElement('link');
            next.rel = 'stylesheet';
            next.href = fonts;
            next.dataset.themePreviewFonts = '';
            document.head.append(next);
        }

        void document.fonts?.ready.then(() => {
            fitHeroTitle();
            fitFooter();
        });
    };
    window.addEventListener('message', (event) => {
        const data = event.data as { type?: unknown; theme?: unknown } | null;

        if (
            event.origin !== origin ||
            event.source !== window.parent ||
            data?.type !== PREVIEW_MESSAGE
        ) {
            return;
        }

        current = normalizeTheme(data.theme);
        apply();
    });
    mobile.addEventListener('change', apply);
    setupPreviewPicker(origin);
    // Keep the next pages inside the preview frame too.
    document.addEventListener('click', (event) => {
        const link = (
            event.target as Element | null
        )?.closest<HTMLAnchorElement>('a[href]');

        if (!link || link.origin !== window.location.origin) {
            return;
        }

        const url = new URL(link.href);
        url.searchParams.set('design-preview', '1');
        link.href = url.toString();
    });
    window.parent.postMessage(
        { type: `${PREVIEW_MESSAGE}:ready`, path: window.location.pathname },
        origin,
    );
}

/** Parts of the page the admin can click in the preview, most specific first. */
const PICK_TARGETS: [selector: string, target: string][] = [
    [
        '.car-card-head h3, .vehicle-grid-scooters .vehicle-card-heading h3',
        'cardTitle',
    ],
    ['.car-card-price, .vehicle-grid-scooters .preview-rates > div', 'cardBox'],
    [
        '.car-card-chips > div, .vehicle-grid-scooters .card-specs > div',
        'cardChip',
    ],
    ['.car-card-button, .v2-btn, .button', 'button'],
    [
        '.car-card-features, .car-card-offer, .vehicle-grid-scooters .card-offer',
        'cardStrip',
    ],
    ['.car-card-image, .vehicle-grid-scooters .vehicle-visual', 'cardImage'],
    ['.car-card-v2, .source-catalog-card', 'card'],
    [
        '.v2-tc-card, .v2-tc-builder, .v2-tc-place, .v2-ride, .v2-tp-item, .v2-tp-cta-card',
        'panel',
    ],
    ['.v2-ftr-bar', 'footer'],
    ['.v2-h1, .v2-tp-h1, h1', 'h1'],
    ['.v2-h2, .v2-reviews-band h2, h2', 'h2'],
    ['body', 'text'],
];

function pickTarget(
    element: Element | null,
): { element: Element; target: string } | null {
    for (const [selector, target] of PICK_TARGETS) {
        const match = element?.closest(selector);

        if (match) {
            return { element: match, target };
        }
    }

    return null;
}

/**
 * "Pick an element" in the admin design editor: while it is on, a click in the preview does
 * not follow links but tells the editor which part was clicked, so it can open its settings.
 */
function setupPreviewPicker(origin: string): void {
    let picking = false;
    const outline = document.createElement('div');
    outline.setAttribute('aria-hidden', 'true');
    outline.style.cssText =
        'position:fixed;z-index:2147483647;pointer-events:none;display:none;border:2px dashed #ff7a1a;border-radius:8px;box-shadow:0 0 0 9999px rgb(0 0 0 / 15%)';
    document.body.append(outline);
    const hide = () => {
        outline.style.display = 'none';
    };

    window.addEventListener('message', (event) => {
        const data = event.data as { type?: unknown; on?: unknown } | null;

        if (
            event.origin === origin &&
            event.source === window.parent &&
            data?.type === `${PREVIEW_MESSAGE}:pick`
        ) {
            picking = data.on === true;
            document.documentElement.style.cursor = picking ? 'crosshair' : '';

            if (!picking) {
                hide();
            }
        }
    });
    document.addEventListener('mousemove', (event) => {
        const picked = picking
            ? pickTarget(event.target as Element | null)
            : null;

        if (!picked || picked.target === 'text') {
            hide();

            return;
        }

        const box = picked.element.getBoundingClientRect();
        Object.assign(outline.style, {
            display: 'block',
            left: `${box.left - 3}px`,
            top: `${box.top - 3}px`,
            width: `${box.width + 6}px`,
            height: `${box.height + 6}px`,
        });
    });
    document.addEventListener(
        'click',
        (event) => {
            if (!picking) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            const picked = pickTarget(event.target as Element | null);

            if (picked) {
                window.parent.postMessage(
                    {
                        type: `${PREVIEW_MESSAGE}:picked`,
                        target: picked.target,
                    },
                    origin,
                );
            }
        },
        true,
    );
}

if (document.body.dataset.design === 'v2') {
    setupThemePreview();
    setupLanguages();
    setupMobileMenu();
    setupRidePicker();
    setupContacts();
    fitHeroTitle();
    fitFooter();
    window.addEventListener('resize', () => {
        fitHeroTitle();
        fitFooter();
    });
    void document.fonts?.ready.then(() => {
        fitHeroTitle();
        fitFooter();
    });
}
