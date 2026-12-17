<?php

namespace App\Domain\Finance\Enums;

/** A sheet row is a vehicle (in the fleet or sold) or a general row such as EXTRA. */
enum FinanceAssetKind: string
{
    case Vehicle = 'vehicle';
    case General = 'general';
}
