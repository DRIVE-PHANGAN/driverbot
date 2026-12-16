// Number formatting and spreadsheet keyboard rules shared by the private finance screens.

export type FinanceLocale = 'en' | 'ru';

function numberFormat(locale: FinanceLocale): Intl.NumberFormat {
    return new Intl.NumberFormat(locale === 'ru' ? 'ru-RU' : 'en-US', {
        maximumFractionDigits: 0,
    });
}

/** Whole baht with the sign in front: "−฿1 200". */
export function financeMoney(value: number, locale: FinanceLocale): string {
    return `${value < 0 ? '−' : ''}฿${numberFormat(locale).format(Math.abs(value))}`;
}

/** A plain whole number with thousands separators. */
export function financePlain(value: number, locale: FinanceLocale): string {
    return numberFormat(locale).format(value);
}

/** A spreadsheet cell shows nothing for zero, like an empty cell in the owner's workbook. */
export function financeCell(value: number, locale: FinanceLocale): string {
    return value === 0 ? '' : financePlain(value, locale);
}

export type GridPosition = { row: number; col: number };

/**
 * Where focus goes inside a rows × cols grid after a key press, or null when the key is
 * not a grid movement. Movement stops at the edges instead of wrapping around.
 */
export function moveInGrid(
    key: string,
    from: GridPosition,
    size: { rows: number; cols: number },
): GridPosition | null {
    if (size.rows <= 0 || size.cols <= 0) {
        return null;
    }

    const clamp = (value: number, max: number): number =>
        Math.max(0, Math.min(max - 1, value));
    const moves: Record<string, GridPosition> = {
        ArrowUp: { row: from.row - 1, col: from.col },
        ArrowDown: { row: from.row + 1, col: from.col },
        ArrowLeft: { row: from.row, col: from.col - 1 },
        ArrowRight: { row: from.row, col: from.col + 1 },
        Home: { row: from.row, col: 0 },
        End: { row: from.row, col: size.cols - 1 },
    };
    const target = moves[key];

    if (target === undefined) {
        return null;
    }

    return {
        row: clamp(target.row, size.rows),
        col: clamp(target.col, size.cols),
    };
}

/** English names of the finance categories; the screens translate them with t(). */
export const financeCategoryLabels: Record<string, string> = {
    rental: 'Rental',
    rental_offline: 'Rental outside the system',
    sale: 'Sale',
    deposit_kept: 'Deposit kept',
    other_income: 'Other income',
    service: 'Service',
    oil: 'Oil change',
    tires: 'Tyres',
    repair: 'Repair',
    instalment: 'Instalment',
    insurance_tax: 'Insurance and tax',
    rent: 'Rent',
    salary: 'Salary',
    ads: 'Advertising',
    other_expense: 'Other expense',
    purchase: 'Purchase',
};

export const financeIncomeCategories = [
    'rental',
    'rental_offline',
    'sale',
    'deposit_kept',
    'other_income',
] as const;

export const financeExpenseCategories = [
    'service',
    'oil',
    'tires',
    'repair',
    'instalment',
    'insurance_tax',
    'rent',
    'salary',
    'ads',
    'other_expense',
] as const;

/**
 * A whole positive amount typed into a cell, or null when it is not one. Thousands separators
 * ("12 500", "12,500", "12.500") are accepted; zero and anything else are ignored.
 */
export function parseTypedAmount(text: string): number | null {
    const digits = text.trim().replace(/[\s,._]/g, '');

    if (!/^\d{1,9}$/.test(digits) || Number(digits) === 0) {
        return null;
    }

    return Number(digits);
}
