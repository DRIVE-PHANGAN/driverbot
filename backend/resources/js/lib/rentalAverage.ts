/** Display only: show a valid entered manual total without changing the quote. */
export function rentalPreviewTotal(
    automaticTotal: number | null | undefined,
    manual: boolean,
    manualTotal: number | string | null | undefined,
): number | null {
    if (!manual) {
        return automaticTotal ?? null;
    }

    if (manualTotal === null || manualTotal === undefined) {
        return null;
    }

    const text = String(manualTotal).trim();

    if (!/^\d+$/.test(text)) {
        return null;
    }

    const amount = Number(text);

    return Number.isSafeInteger(amount) && amount <= 99999999 ? amount : null;
}

/** Display only: divide the actual rental total, never deposits or tariff anchors. */
export function averageRentalRate(
    total: number | string | null | undefined,
    days: number,
): number | null {
    if (total === null || total === undefined || String(total).trim() === '') {
        return null;
    }

    const amount = Number(total);

    return Number.isFinite(amount) &&
        amount >= 0 &&
        Number.isSafeInteger(days) &&
        days > 0
        ? amount / days
        : null;
}

/** Rental days between two YYYY-MM-DD dates (at least 1), or null. */
export function rentalDaysBetween(
    startsOn: string | null | undefined,
    endsOn: string | null | undefined,
): number | null {
    if (!startsOn || !endsOn) {
        return null;
    }

    const start = Date.parse(`${startsOn.slice(0, 10)}T00:00:00Z`);
    const end = Date.parse(`${endsOn.slice(0, 10)}T00:00:00Z`);

    if (!Number.isFinite(start) || !Number.isFinite(end)) {
        return null;
    }

    return Math.max(1, Math.round((end - start) / 86400000));
}

/** Total → { days, perDay } (rounded), or null when it cannot be split. */
export function dailySplit(
    total: number | string | null | undefined,
    days: number | null | undefined,
): { days: number; perDay: number } | null {
    const amount = Number(total);

    if (
        total === null ||
        total === undefined ||
        !Number.isFinite(amount) ||
        !days ||
        days < 1
    ) {
        return null;
    }

    return { days, perDay: Math.round(amount / days) };
}
