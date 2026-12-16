<?php

namespace App\Domain\Finance\Enums;

/**
 * What an amount is for. The purchase price lives on the row itself (one place only),
 * so there is no "purchase" entry that could count it twice.
 */
enum FinanceCategory: string
{
    case Rental = 'rental';
    case RentalOffline = 'rental_offline';
    case Sale = 'sale';
    case DepositKept = 'deposit_kept';
    case OtherIncome = 'other_income';
    case Service = 'service';
    case Oil = 'oil';
    case Tires = 'tires';
    case Repair = 'repair';
    case Instalment = 'instalment';
    case InsuranceTax = 'insurance_tax';
    case Rent = 'rent';
    case Salary = 'salary';
    case Ads = 'ads';
    case OtherExpense = 'other_expense';

    public function direction(): FinanceDirection
    {
        return match ($this) {
            self::Rental, self::RentalOffline, self::Sale, self::DepositKept, self::OtherIncome => FinanceDirection::Income,
            default => FinanceDirection::Expense,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $category): string => $category->value, self::cases());
    }
}
