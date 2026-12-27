// Pointer glow for the dark admin design styles (see admin-styles.css,
// section 4). While a design style other than "classic" is active, this
// writes the pointer position, relative to each glowing element under the
// pointer, into --admin-mx / --admin-my. CSS draws the light from them; in
// the classic style nothing reads these variables.

const GLOW_TARGETS = [
    "[data-slot='card']",
    "[data-slot='button']",
    "[data-sidebar='menu-button']",
    '.timeline-occupancy',
    "[data-slot='sidebar-inset'] :is(article, section, div):is(.rounded-md, .rounded-lg, .rounded-xl).border",
    "[data-slot='sidebar-inset'] .divide-y > *",
    "[data-slot='sidebar-inset'] tbody tr",
].join(', ');

let started = false;
let frame = 0;
let lastEvent: PointerEvent | null = null;

function paint(): void {
    frame = 0;

    const event = lastEvent;

    if (!event || !document.documentElement.dataset.adminStyle) {
        return;
    }

    let element =
        event.target instanceof Element
            ? event.target.closest(GLOW_TARGETS)
            : null;

    // Panels around the timeline grid are skipped: a custom property set on
    // them is inherited by every grid cell, and the style recalculation on
    // each pointer move made the timeline lag.
    const grid = document.querySelector('.timeline-grid-panel');

    // Nested targets (a button inside a panel) all follow the pointer.
    while (element instanceof HTMLElement) {
        if (grid && element.contains(grid)) {
            break;
        }

        const box = element.getBoundingClientRect();
        element.style.setProperty(
            '--admin-mx',
            `${Math.round(event.clientX - box.left)}px`,
        );
        element.style.setProperty(
            '--admin-my',
            `${Math.round(event.clientY - box.top)}px`,
        );
        element = element.parentElement?.closest(GLOW_TARGETS) ?? null;
    }
}

export function initializePointerGlow(): void {
    if (
        started ||
        typeof window === 'undefined' ||
        !window.matchMedia('(hover: hover)').matches
    ) {
        return;
    }

    started = true;

    document.addEventListener(
        'pointermove',
        (event) => {
            lastEvent = event;

            if (frame === 0) {
                frame = window.requestAnimationFrame(paint);
            }
        },
        { passive: true },
    );
}
