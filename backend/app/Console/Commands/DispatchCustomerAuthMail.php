<?php

namespace App\Console\Commands;

use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use App\Jobs\SendCustomerAuthMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DispatchCustomerAuthMail extends Command
{
    protected $signature = 'customer-auth:dispatch-mail';

    protected $description = 'Dispatch due encrypted customer authentication mail outbox IDs';

    public function handle(): int
    {
        if (app(CustomerEmailAuth::class)->enabled()) {
            DB::table('customer_auth_mail_outbox')->whereNull('delivered_at')->whereNotNull('token_ciphertext')
                ->where('next_attempt_at', '<=', now())->orderBy('id')->limit(100)->pluck('id')
                ->each(static fn ($id) => SendCustomerAuthMail::dispatch((int) $id));
        }

        return self::SUCCESS;
    }
}
