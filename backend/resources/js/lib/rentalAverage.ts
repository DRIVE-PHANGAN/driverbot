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
