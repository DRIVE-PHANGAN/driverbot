type Side = 'min' | 'max';
export type PriceBudget = { min: string; max: string };
export type PriceDateState =
    'empty' | 'partial' | 'invalid' | 'pending' | 'applied';
export type PriceSlider = {
    min: number;
    max: number;
    low: number;
    high: number;
    lowPercent: number;
    highPercent: number;
};

/** Decimal transport only, not a rental-price calculation. */
export function priceToCents(value: string): number | null {
    if (!/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/.test(value)) {
        return null;
    }

    const [whole, fraction = ''] = value.split('.');

    return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
}

export function priceFromCents(value: number): string {
    if (!Number.isSafeInteger(value) || value < 0 || value > 99999999999) {
        throw new RangeError('Invalid price cents');
    }

    return `${Math.floor(value / 100)}.${String(value % 100).padStart(2, '0')}`;
}

export function validPriceBudget(budget: PriceBudget): boolean {
    const min = priceToCents(budget.min);
    const max = priceToCents(budget.max);

    return (
        (budget.min === '' || min !== null) &&
        (budget.max === '' || max !== null) &&
        (min === null || max === null || min <= max)
    );
}

export function priceSubmission(budget: PriceBudget, datesUsable: boolean) {
    const valid = validPriceBudget(budget);

    return {
        valid,
        min:
            datesUsable && valid && budget.min !== ''
                ? priceFromCents(priceToCents(budget.min)!)
                : null,
        max:
            datesUsable && valid && budget.max !== ''
                ? priceFromCents(priceToCents(budget.max)!)
                : null,
    };
}

export function priceDateState(
    start: string,
    end: string,
    nativeValid: boolean,
    appliedStart: string,
    appliedEnd: string,
    serverEnabled: boolean,
): PriceDateState {
    if (!start && !end) {
        return 'empty';
    }

    if (!start || !end) {
        return 'partial';
    }

    if (!nativeValid) {
        return 'invalid';
    }

    return serverEnabled && start === appliedStart && end === appliedEnd
        ? 'applied'
        : 'pending';
}

export function priceBudgetForDates(
    budget: PriceBudget,
    state: PriceDateState,
): PriceBudget {
    return state === 'empty' || state === 'invalid'
        ? { min: '', max: '' }
        : budget;
}

export function priceSlider(
    rangeMin: string,
    rangeMax: string,
    budget: PriceBudget,
): PriceSlider | null {
    const dataMin = priceToCents(rangeMin);
    const dataMax = priceToCents(rangeMax);

    if (
        dataMin === null ||
        dataMax === null ||
        dataMin > dataMax ||
        !validPriceBudget(budget)
    ) {
        return null;
    }

    const lower = priceToCents(budget.min);
    const upper = priceToCents(budget.max);
    // Only actual data and explicit budget extend the visual domain. The data
    // range label remains server-owned; this union never invents priced rows.
    const values = [
        dataMin,
        dataMax,
        ...[lower, upper].filter((v): v is number => v !== null),
    ];
    const min = Math.min(...values);
    const max = Math.max(...values);
    const low = lower ?? min;
    const high = upper ?? max;

    return {
        min,
        max,
        low,
        high,
        lowPercent: max === min ? 50 : ((low - min) / (max - min)) * 100,
        highPercent: max === min ? 50 : ((high - min) / (max - min)) * 100,
    };
}

export function movePriceThumb(
    side: Side,
    value: number,
    slider: PriceSlider,
): number {
    if (!Number.isFinite(value)) {
        return side === 'min' ? slider.low : slider.high;
    }

    const bounded = Math.max(
        slider.min,
        Math.min(slider.max, Math.round(value)),
    );

    return side === 'min'
        ? Math.min(bounded, slider.high)
        : Math.max(bounded, slider.low);
}

export function withoutPriceBounds(href: string, base: string): string {
    if (href.startsWith('#')) {
        return href;
    }

    try {
        const url = new URL(href, base);

        if (
            url.origin !== new URL(base).origin ||
            !['price_min', 'price_max'].some((key) => url.searchParams.has(key))
        ) {
            return href;
        }

        url.searchParams.delete('price_min');
        url.searchParams.delete('price_max');

        return `${url.pathname}${url.search}${url.hash}`;
    } catch {
        return href;
    }
}

export function setupPriceFilters(locale: string): void {
    document
        .querySelectorAll<HTMLElement>('[data-price-filter]')
        .forEach((root) => {
            if (root.dataset.priceReady === 'true') {
                return;
            }

            const form = root.closest<HTMLFormElement>('[data-filter-form]');
            const start =
                form?.querySelector<HTMLInputElement>('[data-start-date]');
            const end =
                form?.querySelector<HTMLInputElement>('[data-end-date]');
            const amounts = {
                min: root.querySelector<HTMLInputElement>(
                    '[data-price-amount="min"]',
                ),
                max: root.querySelector<HTMLInputElement>(
                    '[data-price-amount="max"]',
                ),
            };
            const submits = {
                min: root.querySelector<HTMLInputElement>(
                    '[data-price-submit="min"]',
                ),
                max: root.querySelector<HTMLInputElement>(
                    '[data-price-submit="max"]',
                ),
            };

            if (
                !form ||
                !start ||
                !end ||
                !amounts.min ||
                !amounts.max ||
                !submits.min ||
                !submits.max
            ) {
                return;
            }

            root.dataset.priceReady = 'true';
            const minAmount = amounts.min;
            const maxAmount = amounts.max;
            const minSubmit = submits.min;
            const maxSubmit = submits.max;
            const thumbs = {
                min: root.querySelector<HTMLInputElement>(
                    '[data-price-thumb="min"]',
                ),
                max: root.querySelector<HTMLInputElement>(
                    '[data-price-thumb="max"]',
                ),
            };
            const track = root.querySelector<HTMLElement>('[data-price-track]');
            const message = root.querySelector<HTMLElement>(
                '[data-price-message]',
            );
            const reduced = window.matchMedia(
                '(prefers-reduced-motion: reduce)',
            );
            const numberLocale =
                locale === 'uk' ? 'uk-UA' : locale === 'ru' ? 'ru-RU' : 'en-US';
            const formatter = new Intl.NumberFormat(numberLocale, {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            });
            const budget = (): PriceBudget => ({
                min: minAmount.value,
                max: maxAmount.value,
            });
            const datesUsable = () =>
                Boolean(
                    start.value &&
                    end.value &&
                    start.validity.valid &&
                    end.validity.valid,
                );
            // Hidden fields are the only successful budget controls, including when
            // disabled stale visual controls preserve a valid pending-date budget.
            minAmount.removeAttribute('name');
            maxAmount.removeAttribute('name');
            const sync = () => {
                const usable = datesUsable();
                const state = priceDateState(
                    start.value,
                    end.value,
                    usable,
                    root.dataset.startsOn || '',
                    root.dataset.endsOn || '',
                    root.dataset.enabled === 'true',
                );

                // Calendar selection sets both values before dispatching events. An
                // empty return during a new range is a draft, not an explicit reset.
                if (state === 'empty' || state === 'invalid') {
                    const cleared = priceBudgetForDates(budget(), state);
                    minAmount.value = cleared.min;
                    maxAmount.value = cleared.max;
                    document
                        .querySelectorAll<HTMLAnchorElement>('a[href]')
                        .forEach((link) => {
                            const href = link.getAttribute('href')!;
                            const clean = withoutPriceBounds(
                                href,
                                window.location.href,
                            );

                            if (clean !== href) {
                                link.setAttribute('href', clean);
                            }
                        });
                }

                const current = budget();
                const badInput =
                    minAmount.validity.badInput || maxAmount.validity.badInput;
                const valid = validPriceBudget(current) && !badInput;
                const submission = priceSubmission(current, usable && valid);
                const samePeriod = state === 'applied';
                const range = priceSlider(
                    root.dataset.rangeMin || '',
                    root.dataset.rangeMax || '',
                    valid ? current : { min: '', max: '' },
                );
                const editable = usable && samePeriod && range !== null;

                for (const side of ['min', 'max'] as const) {
                    const amount = side === 'min' ? minAmount : maxAmount;
                    const hidden = side === 'min' ? minSubmit : maxSubmit;
                    amount.disabled = !editable;
                    amount.setCustomValidity(
                        valid ? '' : root.dataset.invalidMessage || '',
                    );
                    amount.setAttribute('aria-invalid', String(!valid));
                    const value = submission[side];
                    hidden.disabled = value === null;
                    hidden.value = value ?? '';

                    if (value === null) {
                        hidden.removeAttribute('name');
                    } else {
                        hidden.name = `price_${side}`;
                    }

                    const thumb = thumbs[side];

                    if (thumb) {
                        thumb.disabled = !editable || !valid;

                        if (range) {
                            const cents =
                                side === 'min' ? range.low : range.high;
                            thumb.min = String(range.min);
                            thumb.max = String(range.max);
                            thumb.value = String(cents);
                            thumb.setAttribute(
                                'aria-valuemin',
                                String(range.min),
                            );
                            thumb.setAttribute(
                                'aria-valuemax',
                                String(range.max),
                            );
                            thumb.setAttribute('aria-valuenow', String(cents));
                            thumb.setAttribute(
                                'aria-valuetext',
                                `${formatter.format(cents / 100)} ${root.dataset.currency || ''}`.trim(),
                            );
                        }
                    }
                }

                if (range && track) {
                    track.style.setProperty(
                        '--price-low',
                        `${range.lowPercent}%`,
                    );
                    track.style.setProperty(
                        '--price-high',
                        `${range.highPercent}%`,
                    );
                }

                const fill =
                    track?.querySelector<HTMLElement>('.price-slider-fill');

                if (fill) {
                    fill.style.transition = reduced.matches
                        ? 'none'
                        : 'left 350ms ease, width 350ms ease';
                }

                if (message) {
                    message.textContent =
                        state === 'empty' || state === 'invalid'
                            ? root.dataset.chooseMessage || ''
                            : !valid
                              ? root.dataset.invalidMessage || ''
                              : !samePeriod
                                ? root.dataset.refreshMessage || ''
                                : !range
                                  ? root.dataset.emptyMessage || ''
                                  : '';
                }
            };

            for (const side of ['min', 'max'] as const) {
                const amount = side === 'min' ? minAmount : maxAmount;
                amount.addEventListener('change', () => {
                    const cents = priceToCents(amount.value);

                    if (cents !== null) {
                        amount.value = priceFromCents(cents);
                    }

                    sync();
                });
                thumbs[side]?.addEventListener('input', () => {
                    const range = priceSlider(
                        root.dataset.rangeMin || '',
                        root.dataset.rangeMax || '',
                        budget(),
                    );

                    if (!range || !datesUsable()) {
                        return;
                    }

                    amount.value = priceFromCents(
                        movePriceThumb(
                            side,
                            Number(thumbs[side]!.value),
                            range,
                        ),
                    );
                    sync();
                });
            }

            form.addEventListener('input', sync);
            form.addEventListener('change', sync);
            form.addEventListener('submit', (event) => {
                sync();

                if (
                    datesUsable() &&
                    (!validPriceBudget(budget()) ||
                        minAmount.validity.badInput ||
                        maxAmount.validity.badInput)
                ) {
                    event.preventDefault();

                    if (!minAmount.disabled) {
                        minAmount.reportValidity();
                    }
                }
            });
            reduced.addEventListener('change', sync);
            window.addEventListener('pageshow', sync);
            sync();
        });
}
