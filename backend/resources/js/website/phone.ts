/** Country selection only. Parsing/normalization belongs to the server's libphonenumber metadata. */
export function setupPhoneControls(scope: ParentNode = document): void {
    scope
        .querySelectorAll<HTMLElement>('[data-phone-country]')
        .forEach((container) => {
            if (container.dataset.phoneReady) {
                return;
            }

            container.dataset.phoneReady = 'true';
            const trigger = container.querySelector<HTMLButtonElement>(
                '[data-phone-country-trigger]',
            )!;
            const panel = container.querySelector<HTMLElement>(
                '[data-phone-country-panel]',
            )!;
            const search = container.querySelector<HTMLInputElement>(
                '[data-phone-country-search]',
            )!;
            const value = container.querySelector<HTMLInputElement>(
                '[data-phone-country-value]',
            )!;
            const selected = container.querySelector<HTMLElement>(
                '[data-phone-country-selected]',
            )!;
            const selectedName = container.querySelector<HTMLElement>(
                '[data-phone-country-name]',
            )!;
            const empty = container.querySelector<HTMLElement>(
                '[data-phone-country-empty]',
            )!;
            const list = container.querySelector<HTMLElement>(
                '[data-phone-country-list]',
            )!;
            const options = [
                ...container.querySelectorAll<HTMLButtonElement>(
                    '[data-phone-country-option]',
                ),
            ];
            let opened = false;
            let active = -1;
            let closing: ReturnType<typeof setTimeout> | undefined;
            const positionPanel = () => {
                if (!opened) {
                    return;
                }

                const viewport = window.visualViewport;
                const height = viewport?.height ?? window.innerHeight;
                const width = viewport?.width ?? window.innerWidth;
                const top = viewport?.offsetTop ?? 0;
                const left = viewport?.offsetLeft ?? 0;
                const anchor = trigger.getBoundingClientRect();
                const panelWidth = Math.min(340, width - 32);
                panel.style.setProperty(
                    '--phone-popover-width',
                    `${panelWidth}px`,
                );
                panel.style.setProperty(
                    '--phone-list-height',
                    `${Math.max(0, height - 150)}px`,
                );
                const panelHeight = panel.getBoundingClientRect().height;
                const preferredTop =
                    anchor.bottom + 8 + panelHeight <= top + height - 16
                        ? anchor.bottom + 8
                        : anchor.top - panelHeight - 8;
                panel.style.setProperty(
                    '--phone-popover-left',
                    `${Math.max(left + 16, Math.min(anchor.left, left + width - panelWidth - 16))}px`,
                );
                panel.style.setProperty(
                    '--phone-popover-top',
                    `${Math.max(top + 16, Math.min(preferredTop, top + height - panelHeight - 16))}px`,
                );
            };
            const visible = () => options.filter((option) => !option.hidden);
            const activate = (index: number) => {
                const available = visible();
                active = available.length
                    ? (index + available.length) % available.length
                    : -1;
                options.forEach((option) =>
                    option.removeAttribute('data-active'),
                );
                const option = available[active];

                if (option) {
                    option.dataset.active = '';
                    search.setAttribute('aria-activedescendant', option.id);
                    const optionBounds = option.getBoundingClientRect();
                    const listBounds = list.getBoundingClientRect();

                    if (optionBounds.top < listBounds.top) {
                        list.scrollTop -= listBounds.top - optionBounds.top;
                    } else if (optionBounds.bottom > listBounds.bottom) {
                        list.scrollTop +=
                            optionBounds.bottom - listBounds.bottom;
                    }
                } else {
                    search.removeAttribute('aria-activedescendant');
                }
            };
            const filter = () => {
                const term = search.value.trim().toLocaleLowerCase();
                options.forEach((option) => {
                    option.hidden =
                        !`${option.dataset.countryLabel} ${option.dataset.country} ${option.dataset.dialCode}`
                            .toLocaleLowerCase()
                            .includes(term);
                });
                empty.hidden = visible().length > 0;
                activate(0);
            };
            const close = (restoreFocus = false) => {
                opened = false;
                trigger.setAttribute('aria-expanded', 'false');
                panel.removeAttribute('data-open');
                panel.inert = true;
                window.visualViewport?.removeEventListener(
                    'resize',
                    positionPanel,
                );
                window.visualViewport?.removeEventListener(
                    'scroll',
                    positionPanel,
                );
                window.removeEventListener('resize', positionPanel);
                window.removeEventListener('scroll', positionPanel, true);
                clearTimeout(closing);
                closing = setTimeout(
                    () => (panel.hidden = true),
                    window.matchMedia('(prefers-reduced-motion: reduce)')
                        .matches
                        ? 0
                        : 350,
                );

                if (restoreFocus) {
                    trigger.focus();
                }
            };
            const open = (last = false) => {
                clearTimeout(closing);
                opened = true;
                panel.hidden = false;
                panel.inert = false;
                trigger.setAttribute('aria-expanded', 'true');
                search.value = '';
                options.forEach((option) => (option.hidden = false));
                empty.hidden = true;
                positionPanel();
                window.visualViewport?.addEventListener(
                    'resize',
                    positionPanel,
                );
                window.visualViewport?.addEventListener(
                    'scroll',
                    positionPanel,
                );
                window.addEventListener('resize', positionPanel);
                window.addEventListener('scroll', positionPanel, true);
                search.focus({ preventScroll: true });
                const chosen = options.findIndex(
                    (option) => option.dataset.country === value.value,
                );
                activate(last ? options.length - 1 : Math.max(0, chosen));

                requestAnimationFrame(() => {
                    if (opened) {
                        panel.dataset.open = '';
                    }
                });
            };
            const choose = (option: HTMLButtonElement) => {
                value.value = option.dataset.country ?? '';
                selected.textContent = `${value.value} ${option.dataset.dialCode}`;
                selectedName.textContent = option.dataset.countryLabel ?? '';
                options.forEach((candidate) =>
                    candidate.setAttribute(
                        'aria-selected',
                        String(candidate === option),
                    ),
                );
                value.dispatchEvent(new Event('change', { bubbles: true }));
                close(true);
            };
            trigger.addEventListener('click', () =>
                opened ? close() : open(),
            );
            search.addEventListener('input', filter);
            options.forEach((option) =>
                option.addEventListener('click', () => choose(option)),
            );
            container.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && opened) {
                    event.preventDefault();
                    event.stopPropagation();
                    close(true);
                } else if (event.key === 'Tab' && opened) {
                    trigger.focus();
                    close();
                } else if (
                    ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)
                ) {
                    if (
                        event.target === search &&
                        ['Home', 'End'].includes(event.key)
                    ) {
                        return;
                    }

                    event.preventDefault();

                    if (!opened) {
                        open(event.key === 'End' || event.key === 'ArrowUp');
                    } else {
                        activate(
                            event.key === 'Home'
                                ? 0
                                : event.key === 'End'
                                  ? visible().length - 1
                                  : active +
                                    (event.key === 'ArrowDown' ? 1 : -1),
                        );
                    }
                } else if (event.key === 'Enter' && opened) {
                    event.preventDefault();
                    const option = visible()[active];

                    if (option) {
                        choose(option);
                    }
                } else if (
                    event.target === trigger &&
                    ['Enter', ' '].includes(event.key)
                ) {
                    event.preventDefault();

                    if (opened) {
                        close(true);
                    } else {
                        open();
                    }
                }
            });
            document.addEventListener('pointerdown', (event) => {
                if (
                    opened &&
                    event.target instanceof Node &&
                    !container.contains(event.target)
                ) {
                    close();
                }
            });
            container.addEventListener('focusout', (event) => {
                // Focus can be temporarily on BODY before the next control's
                // focusin. An internal transfer must not inert its click target.
                if (
                    event.relatedTarget instanceof Node &&
                    container.contains(event.relatedTarget)
                ) {
                    return;
                }

                queueMicrotask(() => {
                    if (opened && !container.contains(document.activeElement)) {
                        close();
                    }
                });
            });
        });

    scope
        .querySelectorAll<HTMLElement>('[data-booking-contacts]')
        .forEach((container) => {
            if (container.dataset.contactsReady) {
                return;
            }

            container.dataset.contactsReady = 'true';
            const updatePreferred = () => {
                const inputs = [
                    ...container.querySelectorAll<HTMLInputElement>(
                        'input[name="preferred_contact_channel"]',
                    ),
                ];
                inputs.forEach((radio) => {
                    const field = container.querySelector<HTMLInputElement>(
                        `input[name="${radio.value}"]`,
                    );
                    radio.disabled =
                        radio.value !== 'phone' && !field?.value.trim();
                });
                const checked = inputs.find((radio) => radio.checked);

                if (checked?.disabled) {
                    checked.checked = false;
                    const fallback = inputs.find(
                        (radio) => radio.value === 'phone',
                    );

                    if (fallback) {
                        fallback.checked = true;
                    }
                }
            };
            container.addEventListener('input', updatePreferred);
            updatePreferred();
        });
}
