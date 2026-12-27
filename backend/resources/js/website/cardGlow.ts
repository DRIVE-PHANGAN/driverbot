/**
 * Pointer light for panels, cards and buttons across the website, like the
 * admin dashboard panels: a glow that runs along the edge under the mouse.
 *
 * Every lit element under the pointer (a button and the panel around it)
 * gets --glow-x / --glow-y (pixels inside it) and .is-lit. Elements other
 * than vehicle card faces (those draw their own light) get one decorative
 * <fx-edge> child, added on first hover; the look lives in card-bevel.css.
 */
export const GLOW_TARGETS = [
    // Panels and cards
    '.catalog-card-face',
    '.catalog-dates-card',
    '.catalog-advanced-content',
    '.v2-dates-card',
    '.v2-about-card',
    '.v2-stats > li',
    '.home-review-summary',
    '.home-review-card',
    '.car-card-v2',
    '.guide-spot',
    '.guide-map-panel',
    '.vehicle-detail-visual',
    '.vehicle-booking-disclosure',
    '.calendar-panel',
    '.quote-result',
    '.calendar-legend > span',
    '.calendar-season-legend > span',
    '.vehicle-included',
    '.vehicle-included li',
    '.detail-specs > div',
    '.vehicle-source-rates > div',
    '.card-specs > div',
    '.preview-rates > div',
    '.information-faq > details',
    '.how-steps > li',
    '.guide-routes > article',
    '.guide-safety > li',
    '.guide-map-panel li a',
    // Contact and Rental terms pages
    '.v2-tp-lead',
    '.v2-terms-doc h2 + p',
    '.v2-tp-rows',
    '.v2-tp-rows > li',
    '.v2-tc-card',
    '.v2-tc-place',
    '.v2-tc-builder',
    '.v2-tc-news',
    '.v2-tc-sos',
    '.v2-tp-item',
    '.contact-optional-disclosure',
    '.v2-terms-doc section > div > ul > li',
    '.v2-terms-doc section > div > div:not(.cms-faq)',
    // Buttons
    '.button',
    '.v2-btn',
    '.v2-lang-toggle',
    '.v2-menu-btn',
    '.date-trigger',
    '.select-trigger',
    '.car-card-button',
    '.car-card-price',
    '.car-card-chips > div',
    '.v2-tp-btn',
    '.v2-tc-mini',
    '.v2-tc-topic',
    '.v2-tc-map',
].join(',');

const OWN_LIGHT = '.catalog-card-face';

function litChain(target: EventTarget | null): HTMLElement[] {
    const chain: HTMLElement[] = [];
    let node =
        target instanceof Element
            ? target.closest<HTMLElement>(GLOW_TARGETS)
            : null;

    while (node) {
        if (hasVisibleBox(node)) {
            chain.push(node);
        }

        node = node.parentElement?.closest<HTMLElement>(GLOW_TARGETS) ?? null;
    }

    return chain;
}

// A plain wrapper (no border, no fill) has no edge to light.
function hasVisibleBox(element: HTMLElement): boolean {
    const style = getComputedStyle(element);

    return (
        parseFloat(style.borderTopWidth) > 0 ||
        style.backgroundColor !== 'rgba(0, 0, 0, 0)' ||
        style.backgroundImage !== 'none'
    );
}

// The light follows the element's own corners. border-radius: inherit is not
// enough: a <details> passes styles to its content through an internal slot.
function edgeRadius(style: CSSStyleDeclaration, offset: number): string | null {
    const corners = [
        style.borderTopLeftRadius,
        style.borderTopRightRadius,
        style.borderBottomRightRadius,
        style.borderBottomLeftRadius,
    ];

    if (corners.some((corner) => corner.includes('%'))) {
        return null;
    }

    return corners
        .map((corner) => `${Math.max(0, (parseFloat(corner) || 0) + offset)}px`)
        .join(' ');
}

function ensureEdge(element: HTMLElement): void {
    if (
        element.matches(OWN_LIGHT) ||
        element.querySelector(':scope > fx-edge, :scope > summary > fx-edge')
    ) {
        return;
    }

    const style = getComputedStyle(element);

    if (style.position === 'static') {
        element.style.position = 'relative';
    }

    // A closed <details> renders only its <summary>, so the light lives there,
    // still placed against the <details> box when the summary is not positioned.
    const summary =
        element instanceof HTMLDetailsElement
            ? element.querySelector<HTMLElement>(':scope > summary')
            : null;
    const host =
        summary && getComputedStyle(summary).position === 'static'
            ? summary
            : element;

    const edge = document.createElement('fx-edge');
    edge.setAttribute('aria-hidden', 'true');
    // Sit on the border itself, unless the element clips its overflow.
    const border = parseFloat(style.borderTopWidth) || 0;
    const clips = style.overflow !== 'visible';
    edge.style.setProperty('--fx-inset', clips ? '0px' : `${-border}px`);
    const radius = edgeRadius(style, clips ? -border : border);

    if (radius) {
        edge.style.borderRadius = radius;
    }

    // In a <summary> the edge goes between the first and the other children, so
    // rules such as "summary > span:first-child / :last-child" keep matching.
    if (host === summary && summary.firstElementChild) {
        summary.firstElementChild.after(edge);
    } else {
        host.append(edge);
    }
}

export function setupCardGlow(): void {
    if (
        !window.matchMedia('(hover: hover) and (pointer: fine)').matches ||
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
        return;
    }

    let frame = 0;
    let lit: HTMLElement[] = [];
    let lastEvent: PointerEvent | null = null;

    const paint = () => {
        frame = 0;

        if (!lastEvent) {
            return;
        }

        const event = lastEvent;
        const chain = litChain(event.target);

        lit.filter((element) => !chain.includes(element)).forEach((element) =>
            element.classList.remove('is-lit'),
        );

        for (const element of chain) {
            ensureEdge(element);
            const box = element.getBoundingClientRect();
            element.style.setProperty(
                '--glow-x',
                `${Math.round(event.clientX - box.left)}px`,
            );
            element.style.setProperty(
                '--glow-y',
                `${Math.round(event.clientY - box.top)}px`,
            );
            element.classList.add('is-lit');
        }

        lit = chain;
    };

    document.addEventListener(
        'pointermove',
        (event) => {
            lastEvent = event;

            if (!frame) {
                frame = requestAnimationFrame(paint);
            }
        },
        { passive: true },
    );
    document.documentElement.addEventListener('pointerleave', () => {
        lit.forEach((element) => element.classList.remove('is-lit'));
        lit = [];
        lastEvent = null;
    });
}
