// Rental duration is a date difference; timeline occupancy cells stay inclusive.
export function rentalDayCount(startsOn: string, endsOn: string): number {
    const start = Date.parse(`${startsOn}T00:00:00Z`);
    const end = Date.parse(`${endsOn}T00:00:00Z`);

    if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) {
        return 0;
    }

    if (
        new Date(start).toISOString().slice(0, 10) !== startsOn ||
        new Date(end).toISOString().slice(0, 10) !== endsOn
    ) {
        return 0;
    }

    return Math.max(1, Math.floor((end - start) / 86_400_000));
}

// Mirrors the server rule for admin entries: a start before "now" in
// Asia/Bangkok (UTC+7, no DST) must be recorded as an already-started rental.
export function rentalStartHasPassed(
    startsOn: string,
    pickupTime: string,
    now: Date = new Date(),
): boolean {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(startsOn)) {
        return false;
    }

    const bangkok = new Date(now.getTime() + 7 * 3_600_000)
        .toISOString()
        .slice(0, 16);
    const today = bangkok.slice(0, 10);

    if (!/^\d{2}:\d{2}$/.test(pickupTime)) {
        return startsOn < today;
    }

    return `${startsOn}T${pickupTime}` < bangkok;
}
