import { calendarDateLabel } from './domain';

/** Progressive enhancement: keep ISO date inputs/form contracts; expose no native popup when JS runs. */
export function setupDatePickers(
    locale: string,
    translate: (key: string) => string,
) {
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    document
        .querySelectorAll<HTMLElement>('[data-date-picker]')
        .forEach((wrapper) => {
            const popup = wrapper.querySelector<HTMLDialogElement>(
                '[data-date-popover]',
            );
            const calendar = popup?.querySelector<HTMLElement>(
                '[data-availability-calendar]',
            );
            const error =
                wrapper.querySelector<HTMLElement>('[data-date-error]');
            const inputs = [
                ...wrapper.querySelectorAll<HTMLInputElement>(
                    '[data-date-fields] input[type="date"]',
                ),
            ];

            if (!popup || !calendar || inputs.length !== 2) {
                return;
            }

            const buttons: HTMLButtonElement[] = [];
            let activeTrigger: HTMLButtonElement | undefined;
            let closing: ReturnType<typeof setTimeout> | undefined;
            let positionFrame: number | undefined;
            const position = () => {
                if (popup.hidden || popup.inert) {
                    return;
                }

                const viewport = window.visualViewport;
                const viewportLeft = viewport?.offsetLeft ?? 0;
                const viewportTop = viewport?.offsetTop ?? 0;
                const viewportWidth = viewport?.width ?? window.innerWidth;
                const viewportHeight = viewport?.height ?? window.innerHeight;
                const maxWidth = `${Math.max(0, viewportWidth - 32)}px`;
                const maxHeight = `${Math.max(0, viewportHeight - 32)}px`;

                if (popup.style.maxWidth !== maxWidth) {
                    popup.style.maxWidth = maxWidth;
                }

                if (popup.style.maxHeight !== maxHeight) {
                    popup.style.maxHeight = maxHeight;
                }

                // Top-layer modal stays centered in the visible viewport,
                // including mobile keyboard/toolbar changes. No transformed
                // rectangle is used as input to the next layout measurement.
                const left =
                    viewportLeft +
                    Math.max(16, (viewportWidth - popup.offsetWidth) / 2);
                const top =
                    viewportTop +
                    Math.max(16, (viewportHeight - popup.offsetHeight) / 2);
                popup.style.left = `${left}px`;
                popup.style.top = `${top}px`;
            };
            const schedulePosition = () => {
                if (
                    popup.hidden ||
                    popup.inert ||
                    positionFrame !== undefined
                ) {
                    return;
                }

                positionFrame = requestAnimationFrame(() => {
                    positionFrame = undefined;
                    position();
                });
            };
            const syncBodyLock = () => {
                document.documentElement.toggleAttribute(
                    'data-date-modal-open',
                    Boolean(
                        document.querySelector(
                            'dialog[data-date-popover][open]',
                        ),
                    ),
                );
            };
            const close = (restoreFocus = false) => {
                if (popup.hidden) {
                    return;
                }

                popup.classList.remove('is-visible');
                popup.inert = true;

                if (positionFrame !== undefined) {
                    cancelAnimationFrame(positionFrame);
                    positionFrame = undefined;
                }

                buttons.forEach((button) =>
                    button.setAttribute('aria-expanded', 'false'),
                );
                clearTimeout(closing);
                closing = setTimeout(
                    () => {
                        popup.close();
                        popup.hidden = true;
                        syncBodyLock();

                        if (restoreFocus) {
                            activeTrigger?.focus({ preventScroll: true });
                        }
                    },
                    reducedMotion.matches ? 0 : 350,
                );
            };
            inputs.forEach((input, index) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'date-trigger';
                button.dataset.dateTrigger = '';
                button.id = `${input.id}-trigger`;
                button.setAttribute('aria-haspopup', 'dialog');
                button.setAttribute('aria-expanded', 'false');
                button.setAttribute('aria-controls', popup.id);
                button.setAttribute(
                    'aria-describedby',
                    `${input.getAttribute('aria-describedby') || ''}`.trim(),
                );
                const label = wrapper.querySelector<HTMLLabelElement>(
                    `label[for="${input.id}"]`,
                );
                const labelText =
                    label?.textContent ||
                    translate(index === 0 ? 'starts_on' : 'ends_on');

                if (label) {
                    label.htmlFor = button.id;
                }

                const sync = () => {
                    button.textContent = input.value
                        ? calendarDateLabel(input.value, locale)
                        : translate('calendar_choose_date');
                    button.setAttribute(
                        'aria-label',
                        `${labelText}: ${input.value ? calendarDateLabel(input.value, locale) : button.textContent}`,
                    );
                    button.classList.toggle('has-value', Boolean(input.value));
                    button.setAttribute(
                        'aria-invalid',
                        String(Boolean(input.value) && !input.validity.valid),
                    );

                    if (
                        error &&
                        inputs.every(
                            (field) => !field.value || field.validity.valid,
                        )
                    ) {
                        error.hidden = true;
                    }
                };
                input.hidden = true;
                input.tabIndex = -1;
                input.setAttribute('aria-hidden', 'true');
                input.after(button);
                buttons.push(button);
                input.addEventListener('input', sync);
                input.addEventListener('change', sync);
                input.addEventListener('calendar:validity', sync);
                input.addEventListener('invalid', (event) => {
                    // Suppress OS/browser validation bubbles and focus the visible, localized date control.
                    event.preventDefault();

                    const firstInvalid = Math.max(
                        0,
                        inputs.findIndex((field) => !field.validity.valid),
                    );
                    const invalidInput = inputs[firstInvalid];

                    if (error) {
                        error.textContent = invalidInput.value
                            ? invalidInput.validationMessage
                            : translate(
                                  firstInvalid === 0
                                      ? 'calendar_pick_start'
                                      : 'calendar_pick_return',
                              );
                        error.hidden = false;
                    }

                    buttons[firstInvalid].setAttribute('aria-invalid', 'true');
                    buttons[firstInvalid].focus();
                });
                button.addEventListener('click', () => {
                    if (
                        !popup.hidden &&
                        !popup.inert &&
                        activeTrigger === button
                    ) {
                        return;
                    }

                    document
                        .querySelectorAll<HTMLElement>(
                            '[data-date-popover].is-visible',
                        )
                        .forEach((other) => {
                            if (other !== popup) {
                                other.dispatchEvent(
                                    new Event('date-picker:close'),
                                );
                            }
                        });
                    clearTimeout(closing);
                    activeTrigger = button;
                    // Mouse activation in WebKit need not focus the button.
                    // Own keyboard events before the asynchronous grid render.
                    button.focus({ preventScroll: true });
                    calendar.dataset.pick =
                        index === 1 && inputs[0].value ? 'end' : 'start';
                    popup.hidden = false;
                    popup.inert = false;

                    if (!popup.open) {
                        popup.showModal();
                    }

                    syncBodyLock();
                    position();
                    buttons.forEach((candidate) =>
                        candidate.setAttribute(
                            'aria-expanded',
                            String(candidate === button),
                        ),
                    );
                    requestAnimationFrame(() => {
                        if (popup.open && !popup.inert) {
                            popup.classList.add('is-visible');
                        }
                    });
                    calendar.dispatchEvent(new Event('calendar:open'));
                });
                sync();
            });
            popup
                .querySelector('[data-date-close]')
                ?.addEventListener('click', () => close(true));
            popup.addEventListener('date-picker:close', () => close());
            popup.addEventListener('cancel', (event) => {
                event.preventDefault();
                close(true);
            });
            popup.addEventListener('click', (event) => {
                if (event.target !== popup) {
                    return;
                }

                const bounds = popup.getBoundingClientRect();

                if (
                    event.clientX < bounds.left ||
                    event.clientX > bounds.right ||
                    event.clientY < bounds.top ||
                    event.clientY > bounds.bottom
                ) {
                    close(true);
                }
            });
            popup.addEventListener('calendar:period-selected', () =>
                close(true),
            );
            popup.addEventListener('focusin', (event) => {
                if (
                    popup.hidden ||
                    popup.inert ||
                    !(event.target instanceof HTMLElement)
                ) {
                    return;
                }

                // Fit newly rendered content before revealing its focused day.
                // Scroll only this panel; native focus must not move the page.
                position();
                const target = event.target.getBoundingClientRect();
                const top = popup.getBoundingClientRect().top + popup.clientTop;
                const bottom = top + popup.clientHeight;

                if (target.top < top) {
                    popup.scrollTop -= top - target.top;
                } else if (target.bottom > bottom) {
                    popup.scrollTop += target.bottom - bottom;
                }
            });
            wrapper.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    close(true);
                }
            });
            document
                .querySelectorAll<HTMLAnchorElement>('[data-choose-dates]')
                .forEach((link) => {
                    if (link.dataset.chooseDates !== inputs[0].id) {
                        return;
                    }

                    link.addEventListener('click', (event) => {
                        event.preventDefault();
                        wrapper.scrollIntoView({
                            behavior: reducedMotion.matches
                                ? 'instant'
                                : 'smooth',
                            block: 'start',
                        });
                        buttons[0].focus({ preventScroll: true });

                        if (
                            popup.hidden ||
                            popup.inert ||
                            activeTrigger !== buttons[0]
                        ) {
                            buttons[0].click();
                        }
                    });
                });
            window.addEventListener('resize', schedulePosition);
            window.addEventListener('scroll', schedulePosition, true);
            window.visualViewport?.addEventListener('resize', schedulePosition);
            window.visualViewport?.addEventListener('scroll', schedulePosition);

            if (typeof ResizeObserver !== 'undefined') {
                const observer = new ResizeObserver(schedulePosition);
                observer.observe(popup);
                observer.observe(calendar);
            }
        });
}
