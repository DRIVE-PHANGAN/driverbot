<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class GrantFinanceAccess extends Command
{
    /** @var string */
    protected $signature = 'admin:finance-access {email} {--revoke : Remove the access instead of granting it}';

    /** @var string */
    protected $description = 'Grant or revoke access to the private finance dashboard for one administrator';

    public function handle(): int
    {
        $email = $this->argument('email');
        $admin = is_string($email) ? User::query()->where('email', $email)->first() : null;
        if ($admin === null) {
            $this->error('Administrator not found.');

            return self::FAILURE;
        }
        $grant = ! $this->option('revoke');
        if ($grant && $admin->role !== 'full_admin') {
            $this->error('Finance access requires the full administrator role.');

            return self::FAILURE;
        }
        // Not mass assignable on purpose: profile and account forms must never set it.
        $admin->forceFill(['can_view_finance' => $grant])->save();
        $this->info($grant ? "Finance access granted to {$admin->email}." : "Finance access revoked for {$admin->email}.");
        $holders = User::query()->where('can_view_finance', true)->orderBy('email')->pluck('email')->all();
        $this->line('Administrators with finance access: '.($holders === [] ? 'none' : implode(', ', $holders)));

        return self::SUCCESS;
    }
}
