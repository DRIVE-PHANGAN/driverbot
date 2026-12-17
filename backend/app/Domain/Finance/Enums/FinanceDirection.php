<?php

namespace App\Domain\Finance\Enums;

enum FinanceDirection: string
{
    case Income = 'income';
    case Expense = 'expense';
}
