<?php

namespace App\Console\Commands;

use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Explicit operator-only delivery probe; never toggles public auth or readiness. */
class ProbeCustomerAuthMail extends Command
{
    protected $signature = 'customer-auth:probe-mail {--send : Explicitly send one diagnostic email} {--recipient-file= : Private local file containing only the authorized recipient address}';

    protected $description = 'Send one authorized mail transport probe while public email sign-in remains disabled';

    public function handle(): int
    {
        $file = $this->option('recipient-file');
        if (! $this->option('send') || ! is_string($file) || ! is_file($file) || filesize($file) > 300
            || ! app(CustomerEmailAuth::class)->safeMailTransport() || config('website.block_outbound')
            || config('website.demo') || config('website.preview.enabled')) {
            $this->error('Mail probe refused: explicit authorized recipient file and a safe outbound transport are required.');

            return self::FAILURE;
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            $this->error('Mail probe refused: recipient file could not be read.');

            return self::FAILURE;
        }
        $address = trim($contents);
        if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Mail probe refused: invalid recipient file.');

            return self::FAILURE;
        }
        try {
            Mail::raw('Drive Phangan email delivery test. Please confirm receipt to the operator. No sign-in action is required.',
                static fn ($message) => $message->to($address)->subject('Drive Phangan email delivery test'));
        } catch (\Throwable) {
            $this->error('Mail transport did not accept the probe. No readiness flag was changed.');

            return self::FAILURE;
        }
        $this->info('Mail transport accepted one probe. Actual receipt still requires confirmation. No readiness flag was changed.');

        return self::SUCCESS;
    }
}
