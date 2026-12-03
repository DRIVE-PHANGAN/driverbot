<?php

namespace App\Jobs;

use App\Domain\CustomerAuth\Services\CustomerAuthContext;
use App\Domain\CustomerAuth\Services\CustomerEmailAuth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Queue payload contains an outbox ID only. Secrets stay encrypted in the outbox. */
class SendCustomerAuthMail implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $outboxId) {}

    public function handle(): void
    {
        if (! app(CustomerEmailAuth::class)->enabled() || config('website.block_outbound')
            || config('website.preview.enabled') || config('website.demo')) {
            return;
        }
        $row = DB::transaction(function () {
            $outbox = DB::table('customer_auth_mail_outbox')->where('id', $this->outboxId)->lockForUpdate()->first();
            if ($outbox === null || $outbox->delivered_at !== null || $outbox->token_ciphertext === null
                || now()->lt($outbox->next_attempt_at)) {
                return null;
            }
            $token = DB::table('customer_email_tokens')->where('id', $outbox->customer_email_token_id)->first();
            if ($token === null || $token->consumed_at !== null || now()->gte($token->expires_at) || $outbox->attempts >= 3) {
                DB::table('customer_auth_mail_outbox')->where('id', $this->outboxId)->update(['token_ciphertext' => null]);

                return null;
            }
            DB::table('customer_auth_mail_outbox')->where('id', $this->outboxId)->update([
                'attempts' => $outbox->attempts + 1, 'next_attempt_at' => now()->addMinutes(2), 'updated_at' => now(),
            ]);

            return [$outbox, $token];
        });
        if ($row === null) {
            return;
        }
        [$outbox, $token] = $row;
        try {
            $url = app(CustomerAuthContext::class)->origin().'/'.$token->locale.'/account/email/token/'.Crypt::decryptString($outbox->token_ciphertext);
            $subject = __('customer_auth.mail_subject', [], $token->locale);
            $body = __('customer_auth.mail_body', ['url' => $url], $token->locale);
            Mail::raw($body, static fn ($message) => $message->to(Crypt::decryptString($token->email_ciphertext))->subject($subject));
            DB::table('customer_auth_mail_outbox')->where('id', $this->outboxId)->update([
                'delivered_at' => now(), 'token_ciphertext' => null, 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            // No mail body, address, provider error or token goes to application logs.
            // Durable dispatcher retries at most three times, before the token expires.
            if ($outbox->attempts + 1 >= 3) {
                DB::table('customer_auth_mail_outbox')->where('id', $this->outboxId)->update(['token_ciphertext' => null]);
                DB::table('customer_email_tokens')->where('id', $token->id)->update(['consumed_at' => now()]);
            }
        }
    }
}
