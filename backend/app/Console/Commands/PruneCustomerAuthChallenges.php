<?php

namespace App\Console\Commands;

use App\Models\CustomerAuthChallenge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneCustomerAuthChallenges extends Command
{
    protected $signature = 'customer-auth:prune';

    protected $description = 'Delete expired customer sign-in challenges older than one day';

    public function handle(): int
    {
        $deleted = CustomerAuthChallenge::query()->where('expires_at', '<', now()->subDay())->delete();
        $deleted += DB::table('customer_email_tokens')->where('expires_at', '<', now()->subDay())->delete();
        $deleted += DB::table('customer_bot_login_challenges')->where('expires_at', '<', now()->subDay())->delete();
        $this->info('Expired customer authentication challenges removed: '.$deleted);

        return self::SUCCESS;
    }
}
