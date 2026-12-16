<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreatePartnerAdmin extends Command
{
    /** @var string */
    protected $signature = 'admin:partner {email} {--name=Partner} {--finance : Also open the private finance dashboard}';

    /** @var string */
    protected $description = 'Create a full administrator who cannot delete records and must turn on two-factor authentication';

    public function handle(): int
    {
        $emailArgument = $this->argument('email');
        $nameOption = $this->option('name');
        $email = is_string($emailArgument) ? $emailArgument : '';
        $name = is_string($nameOption) ? $nameOption : '';

        if (User::query()->where('email', $email)->exists()) {
            $this->error('An administrator with this email already exists; this command only creates new accounts.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (minimum 12 characters)');
        $validator = Validator::make([
            'email' => $email,
            'name' => $name,
            'password' => $password,
        ], [
            'email' => ['required', 'email:rfc,dns'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $admin = new User;
        // The flags are not mass assignable on purpose: only this command sets them.
        $admin->forceFill([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => $password,
            'role' => 'full_admin',
            'is_active' => true,
            'can_view_finance' => (bool) $this->option('finance'),
            'can_delete_records' => false,
            'requires_two_factor' => true,
        ])->save();

        $this->info("Partner administrator {$email} is ready.");
        $this->line('Deleting records: blocked. Finance dashboard: '.($admin->can_view_finance ? 'open' : 'closed').'.');
        $this->line('On first sign-in the admin area stays closed until two-factor authentication is turned on in Settings → Security.');

        return self::SUCCESS;
    }
}
