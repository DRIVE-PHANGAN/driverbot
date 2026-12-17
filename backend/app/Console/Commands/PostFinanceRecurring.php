<?php

namespace App\Console\Commands;

use App\Domain\Finance\Services\FinanceLedger;
use Illuminate\Console\Command;

class PostFinanceRecurring extends Command
{
    protected $signature = 'finance:post-recurring';

    protected $description = 'Add the monthly finance payments (instalments and other repeats) that are due by today';

    public function handle(FinanceLedger $ledger): int
    {
        $posted = $ledger->postDueRecurring();
        $this->info("Monthly finance payments added: {$posted}");

        return self::SUCCESS;
    }
}
