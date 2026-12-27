import { setupCardGlow } from './cardGlow';
import { setupVehicleGalleries } from './gallery';
import { setupPhoneControls } from './phone';
import { setupDatePickers } from './datePicker';
import { setupPriceFilters } from './priceFilter';
import { setupAnalytics } from './analytics';
import { setupCustomerCancellation } from './cancellation';
import { setupInformationPages } from './pages';
import { setupCustomerBotLogin, setupAuthDisclosures } from './customerAuth';
import { calendarState, applyCalendarResponse } from './calendarState';
import { publicDayAvailability, dayUnavailable } from './dayAvailability';
import type { PublicDayAvailability } from './dayAvailability';
import {
    bangkokToday,
    bookingUrlWithDates,
    calendarDateLabel,
    calendarSeason,
    calendarKeyboardTarget,
    busyRange,
    isBusy,
    monthDays,
    moveCalendarDay,
    publicEvent,
    quoteParameters,
    rentalMinimumDays,
    selectCalendarDay,
    validDate,
    validPeriod,
} from './domain';
import type { BusyPeriod, Quote } from './domain';

const root = document.querySelector<HTMLElement>('[data-website]');
setupAnalytics(document, window);
document.documentElement.classList.add('website-enhanced');
const locale = root?.dataset.locale || 'en';
const earliestPickup =
    root?.dataset.earliestPickupDate || moveCalendarDay(bangkokToday(), 1);
const businessToday = root?.dataset.todayDate || bangkokToday();
const messageNode = document.querySelector('[data-website-messages]');
const messages: Record<string, string> = messageNode
    ? JSON.parse(messageNode.textContent || '{}')
    : {};
const translate = (key: string) => messages[key] || key;
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

function track(name: string, properties: Record<string, unknown> = {}) {
    const payload = publicEvent(name, properties);

    // Transport independently requires the visitor's explicit consent.
    if (root?.dataset.analyticsEnabled === 'true' && payload) {
        document.dispatchEvent(
            new CustomEvent('drive:analytics', { detail: payload }),
        );
    }
}

function setupDisclosures() {
    const catalogMobile = window.matchMedia('(max-width: 720px)');
    document
        .querySelectorAll<HTMLDetailsElement>('[data-disclosure]')
        .forEach((details) => {
            const summary = details.querySelector('summary')!;
            const mobileShell = details.classList.contains(
                'catalog-mobile-filter-shell',
            );
            const responsiveCatalog =
                mobileShell ||
                (details.classList.contains('catalog-advanced') &&
                    !!details.closest('.catalog-mobile-filter-shell'));
            const collapseOnMobile =
                details.hasAttribute('data-catalog-advanced') &&
                !details.querySelector('[aria-invalid="true"]');

            if (collapseOnMobile && catalogMobile.matches) {
                details.open = false;
            }

            if (details.open) {
                details.classList.add('is-visible');
            }

            let closing: ReturnType<typeof setTimeout> | undefined;
            let mobileOpen = collapseOnMobile ? false : details.open;
            let wasMobile = catalogMobile.matches;
            const setOpenImmediately = (open: boolean) => {
                clearTimeout(closing);
                details.open = open;
                details.classList.toggle('is-visible', open);
                summary.setAttribute('aria-expanded', String(open));
            };
            const close = () => {
                // The mobile-only outer trigger is hidden on desktop. Escape
                // from a nested field must never close that native container.
                if (mobileShell && !catalogMobile.matches) {
                    return;
                }

                if (responsiveCatalog && catalogMobile.matches) {
                    mobileOpen = false;
                }

                details.classList.remove('is-visible');
                summary.setAttribute('aria-expanded', 'false');
                clearTimeout(closing);
                closing = setTimeout(
                    () => {
                        details.open = false;
                    },
                    reduceMotion.matches ? 0 : 350,
                );
            };
            summary.setAttribute('aria-expanded', String(details.open));

            if (responsiveCatalog) {
                catalogMobile.addEventListener('change', () => {
                    if (!catalogMobile.matches) {
                        if (wasMobile) {
                            mobileOpen =
                                details.classList.contains('is-visible');
                        }

                        wasMobile = false;
                        // Both native details layers must be genuinely open;
                        // CSS visibility alone does not restore keyboard access.
                        setOpenImmediately(true);

                        if (mobileShell && document.activeElement === summary) {
                            details
                                .querySelector<HTMLElement>(
                                    'button:not([hidden]), input:not([type="hidden"]):not([hidden]):not([tabindex="-1"]), textarea',
                                )
                                ?.focus();
                        }
                    } else {
                        wasMobile = true;
                        const containsFocus =
                            document.activeElement !== summary &&
                            details.contains(document.activeElement);
                        mobileOpen = mobileOpen || containsFocus;
                        setOpenImmediately(mobileOpen);
                    }
                });
            }

            details.addEventListener('catalog:close', close);
            // Native validation must never leave an optional field hidden.
            details.addEventListener(
                'invalid',
                () => {
                    if (responsiveCatalog && catalogMobile.matches) {
                        mobileOpen = true;
                    }

                    setOpenImmediately(true);
                },
                true,
            );
            summary.addEventListener('click', (event) => {
                event.preventDefault();

                if (summary.getAttribute('aria-expanded') === 'true') {
                    close();
                } else {
                    if (details.hasAttribute('data-card-calendar')) {
                        document
                            .querySelectorAll<HTMLDetailsElement>(
                                '[data-card-calendar][open]',
                            )
                            .forEach((other) => {
                                if (other !== details) {
                                    other.dispatchEvent(
                                        new Event('catalog:close'),
                                    );
                                }
                            });
                    }

                    clearTimeout(closing);

                    if (responsiveCatalog && catalogMobile.matches) {
                        mobileOpen = true;
                    }

                    details.open = true;
                    summary.setAttribute('aria-expanded', 'true');
                    requestAnimationFrame(() => {
                        if (
                            details.open &&
                            summary.getAttribute('aria-expanded') === 'true'
                        ) {
                            details.classList.add('is-visible');
                        }
                    });
                }
            });
            details.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    if (mobileShell && !catalogMobile.matches) {
                        return;
                    }

                    close();
                    summary.focus();
                }
            });
        });
}

function setupMenu() {
    const toggle =
        document.querySelector<HTMLButtonElement>('[data-menu-toggle]');
    const menu = document.getElementById('site-navigation');

    if (!toggle || !menu) {
        return;
    }

    const close = () => {
        menu.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
    };
    toggle.addEventListener('click', () => {
        const open = menu.classList.toggle('is-open');
        toggle.setAttribute('aria-expanded', String(open));
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.classList.contains('is-open')) {
            close();
            toggle.focus();
        }
    });
    document.addEventListener('click', (event) => {
        if (
            event.target instanceof Node &&
            !menu.contains(event.target) &&
            !toggle.contains(event.target)
        ) {
            close();
        }
    });
    menu.querySelectorAll('a').forEach((link) =>
        link.addEventListener('click', close),
    );
}

function setupSelects() {
    document
        .querySelectorAll<HTMLElement>('[data-custom-select]')
        .forEach((container) => {
            const details = container.querySelector('details')!;
            const trigger = container.querySelector<HTMLElement>('summary')!;
            const value = container.querySelector<HTMLElement>(
                '[data-select-value]',
            )!;
            const options = [
                ...container.querySelectorAll<HTMLElement>(
                    '[data-select-option]',
                ),
            ];
            const list =
                container.querySelector<HTMLElement>('[role="listbox"]')!;
            let closeTimer: ReturnType<typeof setTimeout> | undefined;
            let isOpen = false;
            let search = '';
            let searchTimer: ReturnType<typeof setTimeout> | undefined;
            options.forEach((option, index) => {
                option.tabIndex = -1;
                option.id = `${list.id}-${index}`;
                option.querySelector('input')!.tabIndex = -1;
            });
            const close = (restoreFocus = false) => {
                isOpen = false;
                trigger.setAttribute('aria-expanded', 'false');
                details.classList.add('is-closing');
                list.inert = true;

                if (restoreFocus) {
                    trigger.focus();
                }

                clearTimeout(closeTimer);
                closeTimer = setTimeout(
                    () => {
                        details.open = false;
                        details.classList.remove('is-closing');
                        list.inert = false;
                    },
                    reduceMotion.matches ? 0 : 350,
                );
            };
            const open = (last = false) => {
                clearTimeout(closeTimer);
                details.classList.remove('is-closing');
                list.inert = false;
                details.open = true;
                isOpen = true;
                trigger.setAttribute('aria-expanded', 'true');
                const selected = options.find(
                    (option) =>
                        option.querySelector<HTMLInputElement>('input')!
                            .checked,
                );
                (selected || options[last ? options.length - 1 : 0])?.focus();
            };
            const choose = (option: HTMLElement) => {
                const input = option.querySelector<HTMLInputElement>('input')!;
                input.checked = true;
                options.forEach((candidate) =>
                    candidate.setAttribute(
                        'aria-selected',
                        String(candidate === option),
                    ),
                );
                value.textContent = option.querySelector('span')!.textContent;
                input.dispatchEvent(new Event('change', { bubbles: true }));
                close(true);
            };
            trigger.addEventListener('click', (event) => {
                event.preventDefault();

                if (isOpen) {
                    close();
                } else {
                    open();
                }
            });
            container.addEventListener('keydown', (event) => {
                const current = options.indexOf(
                    document.activeElement as HTMLElement,
                );

                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    close(true);
                } else if (event.key === 'Tab') {
                    // Do not trap Tab or restore trigger focus when advancing.
                    // Start native Tab navigation at the combobox, not an inert option.
                    trigger.focus();
                    close();
                } else if (
                    ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)
                ) {
                    event.preventDefault();

                    if (!isOpen) {
                        open(event.key === 'ArrowUp' || event.key === 'End');
                    } else {
                        const next =
                            event.key === 'Home'
                                ? 0
                                : event.key === 'End'
                                  ? options.length - 1
                                  : (current +
                                        (event.key === 'ArrowDown' ? 1 : -1) +
                                        options.length) %
                                    options.length;
                        options[next]?.focus();
                    }
                } else if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();

                    if (isOpen && current >= 0) {
                        choose(options[current]);
                    } else {
                        open();
                    }
                } else if (
                    isOpen &&
                    event.key.length === 1 &&
                    !event.ctrlKey &&
                    !event.metaKey &&
                    !event.altKey
                ) {
                    search += event.key.toLocaleLowerCase(locale);
                    clearTimeout(searchTimer);
                    searchTimer = setTimeout(() => {
                        search = '';
                    }, 700);
                    options
                        .find((option) =>
                            option.textContent
                                ?.trim()
                                .toLocaleLowerCase(locale)
                                .startsWith(search),
                        )
                        ?.focus();
                }
            });
            options.forEach((option) =>
                option.addEventListener('click', (event) => {
                    event.preventDefault();
                    choose(option);
                }),
            );
            document.addEventListener('pointerdown', (event) => {
                if (
                    isOpen &&
                    event.target instanceof Node &&
                    !container.contains(event.target)
                ) {
                    close();
                }
            });
            container.addEventListener('focusout', (event) => {
                if (
                    isOpen &&
                    event.relatedTarget instanceof Node &&
                    !container.contains(event.relatedTarget)
                ) {
                    close();
                }
            });
        });
}

function setupDates() {
    document
        .querySelectorAll<HTMLElement>('[data-date-fields]')
        .forEach((fields) => {
            const minimumDays = rentalMinimumDays(
                fields.dataset.minimumRentalDays,
            );
            const start =
                fields.querySelector<HTMLInputElement>('[data-start-date]')!;
            start.min = earliestPickup;
            const end =
                fields.querySelector<HTMLInputElement>('[data-end-date]')!;
            const validate = () => {
                start.setCustomValidity(
                    start.value && start.value < earliestPickup
                        ? start.dataset.minimumMessage || ''
                        : '',
                );
                const invalid =
                    start.value &&
                    end.value &&
                    !validPeriod(start.value, end.value, minimumDays);
                end.setCustomValidity(
                    invalid
                        ? translate('minimum_days').replace(
                              ':count',
                              String(minimumDays),
                          )
                        : '',
                );
                const startDay = new Date(`${start.value}T00:00:00Z`);

                if (!Number.isNaN(startDay.getTime())) {
                    startDay.setUTCDate(startDay.getUTCDate() + minimumDays);
                    const selectedMinimum = startDay.toISOString().slice(0, 10);
                    const allowedMinimum = moveCalendarDay(
                        earliestPickup,
                        minimumDays,
                    );
                    end.min =
                        selectedMinimum > allowedMinimum
                            ? selectedMinimum
                            : allowedMinimum;
                } else {
                    end.min = moveCalendarDay(earliestPickup, minimumDays);
                }
            };
            start.addEventListener('input', validate);
            end.addEventListener('input', validate);
            fields.addEventListener('change', () => track('date_selection'));
            validate();
        });
}

function renderQuote(target: HTMLElement, quote: Quote) {
    for (const paymentType of ['prepayment', 'deposit'] as const) {
        const paymentNode = document.querySelector<HTMLElement>(
            `[data-payment="${paymentType}"]`,
        );
        const payment = quote.payments?.[paymentType];

        if (paymentNode) {
            paymentNode.textContent =
                payment?.amount != null
                    ? `${new Intl.NumberFormat(locale).format(Number(payment.amount))} ${payment.currency || quote.currency}`
                    : translate('confirm_with_team');
        }
    }

    target.replaceChildren();
    const available = document.createElement('p');
    available.className = 'availability-state';
    available.textContent = translate('available');
    const list = document.createElement('dl');
    list.className = 'quote-breakdown';

    for (const [label, amount, primary] of [
        [translate('period_total'), quote.final_total, true],
        [translate('daily_average'), quote.average_daily, false],
    ] as const) {
        const row = document.createElement('div');
        const term = document.createElement('dt');
        const description = document.createElement('dd');
        term.textContent = label;
        description.textContent = `${new Intl.NumberFormat(locale, { maximumFractionDigits: 0 }).format(amount)} ${quote.currency}`;

        if (primary) {
            description.className = 'quote-total';
        }

        row.append(term, description);
        list.append(row);
    }

    const days = document.createElement('p');
    days.className = 'field-help';
    days.textContent = translate(
        locale === 'en' && quote.total_days === 1 ? 'days_one' : 'days',
    ).replace(':count', String(quote.total_days));
    target.append(available, list, days);

    if (quote.calculation?.blocks?.length) {
        const periods = document.createElement('dl');
        periods.className = 'quote-breakdown';

        for (const [index, block] of quote.calculation.blocks.entries()) {
            const row = document.createElement('div');
            row.dataset.quotePriceBlock = String(index);
            const term = document.createElement('dt');
            const description = document.createElement('dd');
            term.textContent = `${quote.calculation.total_override != null ? translate('pricing_automatic_basis') + ' · ' : ''}${calendarDateLabel(block.start_date, locale)} – ${calendarDateLabel(block.end_date, locale)} · ${translate(block.months === 1 ? 'pricing_month' : 'pricing_additional_days')} · ${translate(locale === 'en' && block.days === 1 ? 'days_one' : 'days').replace(':count', String(block.days))} · ${translate(`calendar_season_${block.season}`)}`;
            description.textContent = `${new Intl.NumberFormat(locale).format(block.subtotal)} ${quote.currency}`;
            row.append(term, description);
            periods.append(row);
        }

        target.append(periods);

        if (quote.calculation.total_override != null) {
            const override = document.createElement('p');
            override.className = 'field-help';
            override.textContent = `${translate('pricing_total_override')}: ${new Intl.NumberFormat(locale).format(quote.calculation.total_override)} ${quote.currency}`;
            target.append(override);
        }
    }
}

function setupCatalogFilters() {
    const form = document.querySelector<HTMLFormElement>('[data-filter-form]');

    if (!form) {
        return;
    }

    const start = form.querySelector<HTMLInputElement>('[data-start-date]')!;
    const end = form.querySelector<HTMLInputElement>('[data-end-date]')!;
    const notice = form.querySelector<HTMLElement>('[data-catalog-pending]')!;
    const snapshot = () =>
        new URLSearchParams(
            Array.from(
                new FormData(form),
                ([key, value]) => [key, String(value)] as [string, string],
            ),
        ).toString();
    const applied = snapshot();
    const update = () => {
        // "Only free" is on by default, so it alone no longer demands dates.
        const needsDates = Boolean(start.value || end.value);
        start.required = needsDates;
        end.required = needsDates;
        notice.hidden = snapshot() === applied;
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    // The hidden only_available=0 only matters when the box is unticked.
    form.addEventListener('formdata', (event) => {
        if (event.formData.getAll('only_available').includes('1')) {
            event.formData.set('only_available', '1');
        }
    });
    // Both dates picked: show the result at once, no extra "Check dates" tap.
    form.addEventListener('calendar:period-selected', () => {
        setTimeout(() => {
            if (start.value && end.value && form.checkValidity()) {
                form.requestSubmit();
            }
        }, 380);
    });
    update();
}

function setupHomeDates() {
    const form = document.querySelector<HTMLFormElement>('[data-home-dates]');

    if (!form) {
        return;
    }

    // Both dates picked: point the visitor at the next step (scooters or cars).
    form.addEventListener('calendar:period-selected', () => {
        setTimeout(() => {
            const next = form.querySelector<HTMLButtonElement>(
                'button[type="submit"]',
            );
            form.classList.add('is-ready');
            next?.focus({ preventScroll: true });
            next?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }, 380);
    });
}

function setupQuotes() {
    const form = document.querySelector<HTMLFormElement>(
        '[data-quote-form], [data-booking-form]',
    );
    const target = document.querySelector<HTMLElement>('[data-quote-result]');

    if (!form || !target) {
        return;
    }

    const inlineQuote = document.querySelector<HTMLElement>(
        '[data-inline-quote]',
    );

    if (inlineQuote) {
        const syncInlineQuote = () =>
            inlineQuote.replaceChildren(
                ...[...target.childNodes].map((node) => node.cloneNode(true)),
            );
        new MutationObserver(syncInlineQuote).observe(target, {
            childList: true,
            subtree: true,
            characterData: true,
        });
        syncInlineQuote();
    }

    const button = form.querySelector<HTMLButtonElement>(
        '[data-quote-button], [data-booking-quote]',
    )!;
    const bookingLink = document.querySelector<HTMLAnchorElement>(
        '[data-booking-link]',
    );
    const buttonText = button.textContent;
    let currentRequest: AbortController | undefined;
    const startInput =
        form.querySelector<HTMLInputElement>('[data-start-date]')!;
    const endInput = form.querySelector<HTMLInputElement>('[data-end-date]')!;
    const clearStaleQuote = () => {
        currentRequest?.abort();
        currentRequest = undefined;
        button.disabled = false;
        button.textContent = buttonText;
        target.removeAttribute('aria-busy');
        const notice = document.createElement('p');
        notice.className = 'muted';
        notice.textContent = translate('choose_dates');
        target.replaceChildren(notice);
        document
            .querySelectorAll<HTMLElement>('[data-payment]')
            .forEach((payment) => {
                payment.textContent = translate('confirm_with_team');
            });

        if (
            bookingLink &&
            startInput.value >= earliestPickup &&
            validPeriod(
                startInput.value,
                endInput.value,
                rentalMinimumDays(
                    startInput.closest<HTMLElement>('[data-date-fields]')
                        ?.dataset.minimumRentalDays,
                ),
            )
        ) {
            bookingLink.href = bookingUrlWithDates(
                form.dataset.bookingUrl!,
                startInput.value,
                endInput.value,
            );
            bookingLink.removeAttribute('aria-disabled');
            bookingLink.removeAttribute('tabindex');
        } else if (bookingLink) {
            bookingLink.removeAttribute('href');
            bookingLink.setAttribute('aria-disabled', 'true');
            bookingLink.tabIndex = -1;
        }
    };
    startInput.addEventListener('input', clearStaleQuote);
    endInput.addEventListener('input', clearStaleQuote);
    endInput.addEventListener('calendar:validity', () => {
        if (!endInput.validity.valid && bookingLink) {
            bookingLink.removeAttribute('href');
            bookingLink.setAttribute('aria-disabled', 'true');
            bookingLink.tabIndex = -1;
        }
    });
    const check = async () => {
        const start =
            form.querySelector<HTMLInputElement>('[data-start-date]')!;
        const end = form.querySelector<HTMLInputElement>('[data-end-date]')!;

        if (
            !start.reportValidity() ||
            !end.reportValidity() ||
            !validPeriod(
                start.value,
                end.value,
                rentalMinimumDays(
                    start.closest<HTMLElement>('[data-date-fields]')?.dataset
                        .minimumRentalDays,
                ),
            )
        ) {
            return;
        }

        currentRequest?.abort();
        currentRequest = new AbortController();
        const request = currentRequest;
        button.disabled = true;
        button.textContent = translate('checking');
        target.setAttribute('aria-busy', 'true');
        const parameters = quoteParameters(start.value, end.value);

        try {
            const endpoint =
                form.dataset.endpoint || form.dataset.quoteEndpoint!;
            const response = await fetch(`${endpoint}?${parameters}`, {
                signal: request.signal,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            const payload = await response.json();

            if (request !== currentRequest) {
                return;
            }

            if (
                !response.ok ||
                !payload.data?.available ||
                !payload.data?.quote
            ) {
                const error = document.createElement('p');
                error.className = 'field-error';
                error.textContent = translate(
                    response.status === 409 ? 'unavailable' : 'quote_error',
                );
                target.replaceChildren(error);

                if (bookingLink && response.status === 409) {
                    bookingLink.removeAttribute('href');
                    bookingLink.setAttribute('aria-disabled', 'true');
                    bookingLink.tabIndex = -1;
                }
            } else {
                renderQuote(target, payload.data.quote);

                if (bookingLink) {
                    bookingLink.href = bookingUrlWithDates(
                        form.dataset.bookingUrl!,
                        start.value,
                        end.value,
                    );
                    bookingLink.removeAttribute('aria-disabled');
                    bookingLink.removeAttribute('tabindex');
                }

                if (form.hasAttribute('data-quote-form')) {
                    const url = new URL(window.location.href);
                    url.searchParams.set('starts_on', start.value);
                    url.searchParams.set('ends_on', end.value);
                    history.replaceState(null, '', url);
                }
            }
        } catch (error) {
            if (currentRequest !== request) {
                return;
            }

            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }

            const notice = document.createElement('p');
            notice.className = 'field-error';
            notice.textContent = translate('network_error');
            target.replaceChildren(notice);
        } finally {
            if (request === currentRequest) {
                button.disabled = false;
                button.textContent = buttonText;
                target.removeAttribute('aria-busy');
            }
        }
    };

    if (form.hasAttribute('data-quote-form')) {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void check();
        });
    } else {
        button.addEventListener('click', () => {
            void check();
        });
        let started = false;
        form.addEventListener('focusin', () => {
            if (!started) {
                track('booking_start');
                started = true;
            }
        });
        form.addEventListener('submit', () => {
            const submit = form.querySelector<HTMLButtonElement>(
                '[data-submit-request]',
            )!;
            submit.dataset.originalText = submit.textContent || '';
            submit.disabled = true;
            submit.textContent = translate('sending');
            form.setAttribute('aria-busy', 'true');
        });
    }

    window.addEventListener('pageshow', () => {
        const submit = form.querySelector<HTMLButtonElement>(
            '[data-submit-request]',
        );

        if (submit) {
            submit.disabled = false;
            submit.textContent =
                submit.dataset.originalText || submit.textContent;
        }

        form.removeAttribute('aria-busy');
    });
}

function initializeCalendar(calendar: HTMLElement) {
    const minimumDays = rentalMinimumDays(calendar.dataset.minimumRentalDays);
    const scope =
        calendar.closest<HTMLElement>('[data-calendar-scope]') || document;
    const start = scope.querySelector<HTMLInputElement>('[data-start-date]')!;
    const end = scope.querySelector<HTMLInputElement>('[data-end-date]')!;

    if (!start || !end) {
        return;
    }

    const retry = calendar.querySelector<HTMLButtonElement>(
        '[data-calendar-retry]',
    )!;
    const detailsLink = scope.querySelector<HTMLAnchorElement>(
        '[data-calendar-details-link]',
    );
    const detailsUrl = detailsLink?.href;
    const syncDetailsLink = () => {
        if (detailsLink && detailsUrl) {
            if (
                start.value >= earliestPickup &&
                validPeriod(start.value, end.value, minimumDays) &&
                end.validity.valid
            ) {
                detailsLink.href = bookingUrlWithDates(
                    detailsUrl,
                    start.value,
                    end.value,
                );
                detailsLink.removeAttribute('aria-disabled');
                detailsLink.removeAttribute('tabindex');
            } else {
                detailsLink.removeAttribute('href');
                detailsLink.setAttribute('aria-disabled', 'true');
                detailsLink.tabIndex = -1;
            }
        }
    };
    start.addEventListener('input', syncDetailsLink);
    end.addEventListener('input', syncDetailsLink);
    const minimumPickup = earliestPickup;
    const initial = new Date(
        `${validDate(start.value) && start.value >= minimumPickup ? start.value : minimumPickup}T00:00:00Z`,
    );
    let year = initial.getUTCFullYear();
    let month = initial.getUTCMonth();
    const sharedState = calendarState(start);
    let busy = sharedState.busy;
    const seasons = sharedState.seasons;
    const neutral = calendar.dataset.neutral === 'true';
    let dayCapabilities = new Map<string, PublicDayAvailability>();
    let busySelectionError = false;
    let internalChange = false;
    let focusDay = start.value || minimumPickup;
    const maximum = new Date(`${businessToday}T00:00:00Z`);
    maximum.setUTCFullYear(maximum.getUTCFullYear() + 2);
    const maximumDay = maximum.toISOString().slice(0, 10);
    const grid = calendar.querySelector<HTMLElement>('[data-calendar-grid]')!;
    const message = calendar.querySelector<HTMLElement>(
        '[data-calendar-message]',
    )!;
    const heading = calendar.querySelector<HTMLElement>(
        '[data-calendar-month]',
    )!;
    let currentRequest: AbortController | undefined;
    const previousButton = calendar.querySelector<HTMLButtonElement>(
        '[data-calendar-prev]',
    )!;
    const nextButton = calendar.querySelector<HTMLButtonElement>(
        '[data-calendar-next]',
    )!;
    const focusCalendarAction = (button: HTMLElement) => {
        // WebKit mouse activation may leave focus on BODY. Own keyboard events
        // before a user action starts loading or hides its initiating control.
        button.focus({
            preventScroll: Boolean(calendar.closest('[data-date-popover]')),
        });
    };
    const instruction = () => {
        if (
            (calendar.dataset.pick === 'start' ||
                calendar.dataset.pick === 'end') &&
            !(
                validPeriod(start.value, end.value, minimumDays) &&
                busyRange(start.value, end.value, busy)
            )
        ) {
            message.textContent = translate(
                calendar.dataset.pick === 'start'
                    ? 'calendar_pick_start'
                    : 'calendar_pick_return',
            );

            return;
        }

        message.textContent =
            validPeriod(start.value, end.value, minimumDays) &&
            busyRange(start.value, end.value, busy)
                ? translate('calendar_range_busy')
                : validPeriod(start.value, end.value, minimumDays)
                  ? translate(
                        scope instanceof HTMLElement
                            ? 'catalog_calendar_selected'
                            : 'calendar_selected',
                    )
                        .replace(
                            ':start',
                            calendarDateLabel(start.value, locale),
                        )
                        .replace(':end', calendarDateLabel(end.value, locale))
                  : start.value && end.value
                    ? translate('minimum_days').replace(
                          ':count',
                          String(minimumDays),
                      )
                    : translate(
                          start.value
                              ? 'calendar_pick_return'
                              : 'calendar_pick_start',
                      );
    };
    const isPickingEnd = () =>
        calendar.dataset.pick === 'end' ||
        (!calendar.dataset.pick && Boolean(start.value) && !end.value);
    // While choosing the return date, hovering a day previews the whole rental.
    const clearPreview = () =>
        grid
            .querySelectorAll('.is-preview, .is-preview-end')
            .forEach((day) =>
                day.classList.remove('is-preview', 'is-preview-end'),
            );
    grid.addEventListener('pointerover', (event) => {
        clearPreview();
        const target =
            event.target instanceof HTMLElement
                ? event.target.closest<HTMLButtonElement>('[data-calendar-day]')
                : null;

        if (
            !target ||
            target.disabled ||
            event.pointerType === 'touch' ||
            !start.value ||
            !isPickingEnd() ||
            target.dataset.calendarDay! <= start.value
        ) {
            return;
        }

        const hovered = target.dataset.calendarDay!;
        grid.querySelectorAll<HTMLButtonElement>('[data-calendar-day]').forEach(
            (day) => {
                const value = day.dataset.calendarDay!;

                if (value > start.value && value < hovered) {
                    day.classList.add('is-preview');
                }
            },
        );
        target.classList.add('is-preview-end');
    });
    grid.addEventListener('pointerleave', clearPreview);
    const paintSelection = () => {
        const pickingEnd = isPickingEnd();
        const blockedSelection =
            validPeriod(start.value, end.value, minimumDays) &&
            busyRange(start.value, end.value, busy);

        if (blockedSelection) {
            end.setCustomValidity(translate('calendar_range_busy'));
            busySelectionError = true;
        } else if (busySelectionError) {
            if (end.validationMessage === translate('calendar_range_busy')) {
                end.setCustomValidity('');
            }

            busySelectionError = false;
        }

        end.dispatchEvent(new Event('calendar:validity'));
        syncDetailsLink();
        grid.querySelectorAll<HTMLButtonElement>('[data-calendar-day]').forEach(
            (button) => {
                const day = button.dataset.calendarDay!;
                const past = day < businessToday;
                const beforePickup = day < earliestPickup;
                const unavailable = isBusy(day, busy);
                const beforeMinimumReturn = Boolean(
                    pickingEnd &&
                    start.value &&
                    day > start.value &&
                    day < moveCalendarDay(start.value, minimumDays),
                );
                const selectedStart = day === start.value;
                const selectedEnd = day === end.value;
                const inRange = Boolean(
                    start.value &&
                    end.value &&
                    day > start.value &&
                    day < end.value,
                );
                const capability = dayCapabilities.get(day);
                const intervalUnavailable =
                    !neutral && dayUnavailable(capability, pickingEnd);
                button.dataset.partial = String(
                    capability?.state === 'partial',
                );
                button.textContent =
                    String(Number(day.slice(-2))) +
                    (capability?.state === 'partial' ? ' ·' : '');
                button.disabled =
                    intervalUnavailable ||
                    beforePickup ||
                    unavailable ||
                    beforeMinimumReturn ||
                    day > maximumDay;
                button.className = `calendar-day${unavailable ? ' is-busy' : ''}${beforePickup ? ' is-past' : ''}${day === businessToday ? ' is-today' : ''}${selectedStart ? ' is-start' : ''}${selectedEnd ? ' is-end' : ''}${inRange ? ' is-range' : ''}`;
                const season = calendarSeason(seasons[day]);

                if (!neutral) {
                    button.dataset.season = season || 'unknown';
                }

                button.setAttribute(
                    'aria-pressed',
                    String(selectedStart || selectedEnd),
                );
                const state = beforePickup
                    ? past
                        ? 'calendar_past'
                        : 'calendar_pickup_unavailable'
                    : unavailable
                      ? 'busy'
                      : selectedStart
                        ? 'starts_on'
                        : selectedEnd
                          ? 'ends_on'
                          : 'free';
                button.setAttribute(
                    'aria-label',
                    `${new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${day}T00:00:00Z`))}: ${capability?.state === 'partial' ? translate('calendar_partial') + ', ' : ''}${intervalUnavailable && !beforeMinimumReturn && !beforePickup ? translate('unavailable') : beforeMinimumReturn ? translate('minimum_days').replace(':count', String(minimumDays)) : neutral && state === 'free' ? '' : translate(state)}${neutral ? '' : `, ${translate(season ? `calendar_season_${season}` : 'calendar_season_unknown')}`}`,
                );
                button.tabIndex = !button.disabled && day === focusDay ? 0 : -1;
            },
        );
        const enabled = [
            ...grid.querySelectorAll<HTMLButtonElement>(
                '[data-calendar-day]:not(:disabled)',
            ),
        ];

        if (
            enabled.length &&
            !enabled.some((button) => button.tabIndex === 0)
        ) {
            enabled[0].tabIndex = 0;
        }

        instruction();
    };
    // Keep keyboard events inside the picker while its focused day is replaced.
    const holdGridFocus = (fromDisabledNavigation = false) => {
        if (
            (grid.contains(document.activeElement) || fromDisabledNavigation) &&
            document.activeElement !== grid
        ) {
            grid.tabIndex = -1;
            grid.focus({ preventScroll: true });
        }
    };
    const updateInputs = (next: { start: string; end: string }) => {
        const previousStart = start.value;
        const refresh = !neutral && previousStart !== next.start;
        const restoreGridFocus = grid.contains(document.activeElement);

        if (refresh) {
            holdGridFocus();
        }

        internalChange = true;
        start.value = next.start;
        end.value = next.end;
        start.dispatchEvent(new Event('input', { bubbles: true }));
        end.dispatchEvent(new Event('input', { bubbles: true }));
        end.dispatchEvent(new Event('change', { bubbles: true }));
        internalChange = false;
        paintSelection();

        if (refresh) {
            void render(restoreGridFocus);
        }
    };
    const render = async (restoreFocus = false, direction = 1) => {
        currentRequest?.abort();
        currentRequest = new AbortController();
        const request = currentRequest;
        const days = monthDays(year, month);
        const disablePrevious =
            days[0].slice(0, 7) <= minimumPickup.slice(0, 7);
        const disableNext = days[0].slice(0, 7) >= maximumDay.slice(0, 7);
        const retiringNavigation =
            (disablePrevious && document.activeElement === previousButton) ||
            (disableNext && document.activeElement === nextButton);
        const retiringControl =
            retiringNavigation || document.activeElement === retry;
        holdGridFocus(retiringControl);
        const focusOwner = document.activeElement;
        const popup = calendar.closest<HTMLElement>('[data-date-popover]');
        const focusScope =
            popup?.closest<HTMLElement>('[data-date-picker]') || calendar;
        const shouldRestoreFocus =
            (restoreFocus || retiringControl) &&
            focusScope.contains(focusOwner);
        const revision = ++sharedState.revision;
        previousButton.disabled = disablePrevious;
        nextButton.disabled = disableNext;
        heading.textContent = new Intl.DateTimeFormat(locale, {
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC',
        }).format(new Date(`${days[0]}T00:00:00Z`));
        grid.replaceChildren();
        grid.setAttribute('aria-busy', 'true');
        retry.hidden = true;
        message.textContent = translate('calendar_loading');
        let from = days[0];

        // Load the known gap as well when selecting a return in another month.
        // Longer periods are still validated by the authoritative quote endpoint.
        if (start.value && !end.value && start.value < from) {
            from = start.value;
        }

        try {
            const loaded: BusyPeriod[] = [];
            const loadedSeasons: Record<string, unknown> = {};
            const requestedStart = validDate(start.value) ? start.value : null;
            const loadedCapabilities = new Map<string, PublicDayAvailability>();

            if (!neutral) {
                const to = days[days.length - 1];

                // Each public request stays bounded even when selecting a long cross-month period.
                for (let chunkFrom = from; chunkFrom <= to;) {
                    const chunkTo =
                        moveCalendarDay(chunkFrom, 365) < to
                            ? moveCalendarDay(chunkFrom, 365)
                            : to;
                    const response = await fetch(
                        `${calendar.dataset.endpoint}?${new URLSearchParams({
                            from: chunkFrom,
                            to: chunkTo,
                            ...(requestedStart
                                ? { selected_starts_on: requestedStart }
                                : {}),
                        })}`,
                        {
                            signal: request.signal,
                            credentials: 'same-origin',
                            headers: { Accept: 'application/json' },
                        },
                    );

                    if (!response.ok) {
                        throw new Error('availability');
                    }

                    const data = (await response.json()).data;

                    for (const [date, capability] of publicDayAvailability(
                        data,
                        requestedStart,
                    )) {
                        loadedCapabilities.set(date, capability);
                    }

                    if (!Array.isArray(data.busy)) {
                        throw new Error('availability');
                    }

                    loaded.push(...data.busy);
                    Object.assign(
                        loadedSeasons,
                        data.seasons && typeof data.seasons === 'object'
                            ? data.seasons
                            : {},
                    );
                    chunkFrom = moveCalendarDay(chunkTo, 1);
                }
            }

            if (currentRequest !== request) {
                return;
            }

            if (!neutral) {
                dayCapabilities = loadedCapabilities;
            }

            applyCalendarResponse(
                sharedState,
                from,
                days[days.length - 1],
                loaded,
                loadedSeasons,
                revision,
            );
            busy = sharedState.busy;
        } catch (error) {
            if (currentRequest !== request) {
                return;
            }

            if (error instanceof DOMException && error.name === 'AbortError') {
                return;
            }

            message.textContent = translate('calendar_error');
            grid.removeAttribute('aria-busy');
            retry.hidden = false;

            return;
        }

        for (let weekday = 0; weekday < 7; weekday++) {
            const cell = document.createElement('span');
            cell.className = 'calendar-weekday';
            cell.textContent = new Intl.DateTimeFormat(locale, {
                weekday: 'short',
                timeZone: 'UTC',
            }).format(new Date(Date.UTC(2026, 5, 1 + weekday)));
            grid.append(cell);
        }

        const offset = (new Date(`${days[0]}T00:00:00Z`).getUTCDay() + 6) % 7;

        for (let index = 0; index < offset; index++) {
            const spacer = document.createElement('span');
            spacer.setAttribute('aria-hidden', 'true');
            grid.append(spacer);
        }

        for (const day of days) {
            const cell = document.createElement('button');
            cell.type = 'button';
            cell.dataset.calendarDay = day;
            cell.textContent = String(Number(day.slice(-2)));
            cell.addEventListener('click', () => {
                const result = selectCalendarDay(
                    {
                        start:
                            calendar.dataset.pick === 'start'
                                ? ''
                                : start.value,
                        end: calendar.dataset.pick ? '' : end.value,
                    },
                    day,
                    minimumPickup,
                    busy,
                    minimumDays,
                );

                if (result.error) {
                    message.textContent =
                        result.error === 'minimum'
                            ? translate('minimum_days').replace(
                                  ':count',
                                  String(minimumDays),
                              )
                            : translate(
                                  result.error === 'busy'
                                      ? 'calendar_range_busy'
                                      : 'calendar_past',
                              );

                    return;
                }

                focusDay = day;

                if (calendar.closest('[data-date-popover]')) {
                    calendar.dataset.pick = result.selection.end ? '' : 'end';
                }

                updateInputs(result.selection);

                if (result.selection.end) {
                    calendar.dispatchEvent(
                        new CustomEvent('calendar:period-selected', {
                            bubbles: true,
                        }),
                    );
                }
            });

            if (day === businessToday) {
                cell.setAttribute('aria-current', 'date');
            }

            grid.append(cell);
        }

        paintSelection();
        grid.removeAttribute('aria-busy');

        if (
            shouldRestoreFocus &&
            document.activeElement === focusOwner &&
            (!popup || (!popup.hidden && !popup.inert))
        ) {
            const enabled = [
                ...grid.querySelectorAll<HTMLButtonElement>(
                    '[data-calendar-day]:not(:disabled)',
                ),
            ];
            const desired =
                enabled.find(
                    (button) => button.dataset.calendarDay === focusDay,
                ) ||
                (direction > 0
                    ? enabled.find(
                          (button) => button.dataset.calendarDay! >= focusDay,
                      ) || enabled[0]
                    : [...enabled]
                          .reverse()
                          .find(
                              (button) =>
                                  button.dataset.calendarDay! <= focusDay,
                          ) || enabled.at(-1));
            desired?.focus({ preventScroll: Boolean(popup) });
        }
    };
    calendar.querySelector<HTMLElement>('[data-calendar-controls]')!.hidden =
        false;
    previousButton.addEventListener('click', () => {
        focusCalendarAction(previousButton);
        const previous = new Date(Date.UTC(year, month - 1));
        year = previous.getUTCFullYear();
        month = previous.getUTCMonth();
        void render();
    });
    nextButton.addEventListener('click', () => {
        focusCalendarAction(nextButton);
        const next = new Date(Date.UTC(year, month + 1));
        year = next.getUTCFullYear();
        month = next.getUTCMonth();
        void render();
    });
    grid.addEventListener('keydown', (event) => {
        const target = event.target;

        if (
            !(target instanceof HTMLButtonElement) ||
            !target.dataset.calendarDay
        ) {
            return;
        }

        const navigation = calendarKeyboardTarget(
            target.dataset.calendarDay,
            event.key,
        );

        if (!navigation) {
            return;
        }

        event.preventDefault();
        let desired = navigation.day;

        if (
            event.key === 'Home' &&
            desired < minimumPickup &&
            minimumPickup <= moveCalendarDay(desired, 6)
        ) {
            desired = minimumPickup;
        }

        while (
            desired >= minimumPickup &&
            desired <= maximumDay &&
            (isBusy(desired, busy) ||
                Boolean(
                    isPickingEnd() &&
                    start.value &&
                    desired > start.value &&
                    desired < moveCalendarDay(start.value, minimumDays),
                ) ||
                grid.querySelector<HTMLButtonElement>(
                    `[data-calendar-day="${desired}"]`,
                )?.disabled)
        ) {
            desired = moveCalendarDay(desired, navigation.direction);
        }

        if (desired < minimumPickup || desired > maximumDay) {
            return;
        }

        focusDay = desired;
        const sameMonth = grid.querySelector<HTMLButtonElement>(
            `[data-calendar-day="${desired}"]`,
        );

        if (sameMonth) {
            grid.querySelectorAll<HTMLButtonElement>(
                '[data-calendar-day]',
            ).forEach((button) => {
                button.tabIndex = button === sameMonth ? 0 : -1;
            });
            sameMonth.focus({
                preventScroll: Boolean(calendar.closest('[data-date-popover]')),
            });
        } else {
            const next = new Date(`${desired}T00:00:00Z`);
            year = next.getUTCFullYear();
            month = next.getUTCMonth();
            void render(true, navigation.direction);
        }
    });
    start.addEventListener('input', () => {
        if (internalChange) {
            return;
        }

        if (
            validDate(start.value) &&
            start.value >= minimumPickup &&
            start.value <= maximumDay
        ) {
            const next = new Date(`${start.value}T00:00:00Z`);
            focusDay = start.value;

            if (
                next.getUTCFullYear() !== year ||
                next.getUTCMonth() !== month
            ) {
                year = next.getUTCFullYear();
                month = next.getUTCMonth();
                void render();

                return;
            }
        }

        paintSelection();
    });
    end.addEventListener('input', () => {
        if (!internalChange) {
            paintSelection();

            if (
                validPeriod(start.value, end.value, minimumDays) &&
                busyRange(start.value, end.value, busy)
            ) {
                message.textContent = translate('calendar_range_busy');
            }
        }
    });
    const clearButton = calendar.querySelector<HTMLElement>(
        '[data-calendar-clear]',
    )!;
    clearButton.addEventListener('click', () => {
        focusCalendarAction(clearButton);
        updateInputs({ start: '', end: '' });
    });
    retry.addEventListener('click', () => {
        focusCalendarAction(retry);
        void render();
    });
    syncDetailsLink();
    sharedState.subscribers.add(() => {
        busy = sharedState.busy;

        if (
            grid.querySelector('[data-calendar-day]') &&
            !grid.hasAttribute('aria-busy')
        ) {
            paintSelection();
        }
    });
    calendar.addEventListener('calendar:open', () => {
        void render(true);
    });
    void render(Boolean(calendar.closest('[data-date-popover]')));
}

function setupCalendar() {
    document
        .querySelectorAll<HTMLElement>('[data-availability-calendar]')
        .forEach((calendar) => {
            const disclosure = calendar.closest<HTMLDetailsElement>(
                '[data-card-calendar]',
            );
            const popup = calendar.closest<HTMLElement>('[data-date-popover]');
            let initialized = false;
            const initialize = () => {
                if (
                    !initialized &&
                    (!popup || !popup.hidden) &&
                    (!disclosure || disclosure.open)
                ) {
                    initialized = true;
                    initializeCalendar(calendar);
                }
            };
            disclosure?.addEventListener('toggle', initialize);
            calendar.addEventListener('calendar:open', initialize);
            initialize();
        });
}

setupMenu();
setupDisclosures();
setupSelects();
setupPhoneControls();
setupDates();
setupDatePickers(locale, translate);
setupPriceFilters(locale);
setupCatalogFilters();
setupHomeDates();
setupQuotes();
setupCalendar();
setupVehicleGalleries();
setupCardGlow();
setupCustomerCancellation();
setupInformationPages();
setupCustomerBotLogin();
setupAuthDisclosures();
document.querySelector<HTMLElement>('[data-error-summary]')?.focus();
document
    .querySelectorAll<HTMLElement>('[data-contact-channel]')
    .forEach((link) =>
        link.addEventListener('click', () =>
            track('channel_click', { channel: link.dataset.contactChannel }),
        ),
    );
const vehicle = document.querySelector<HTMLElement>('[data-vehicle-id]');

if (vehicle) {
    track('vehicle_view', { vehicle_id: Number(vehicle.dataset.vehicleId) });
}
