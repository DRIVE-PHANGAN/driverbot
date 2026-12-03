<?php

namespace App\Domain\Website;

use App\Domain\Bookings\Services\CustomerCancellationPolicy;

/** Stateless preparation only: no persistence, notifications or HTTP transport. */
class WebsiteContactDraft
{
    /** @param array{name:string,starts_on:?string,ends_on:?string,message:string} $fields
     * @return array{text:string,telegram_url:?string,requires_user_send:true}
     */
    public function prepare(array $fields, string $locale): array
    {
        $lines = [__('website.contact_draft_name', [], $locale).': '.$fields['name']];
        foreach (['starts_on' => 'start', 'ends_on' => 'end'] as $field => $label) {
            if (! empty($fields[$field])) {
                $lines[] = __('website.contact_draft_'.$label, [], $locale).': '.$fields[$field];
            }
        }
        $lines[] = __('website.contact_draft_message', [], $locale).': '.$fields['message'];
        $text = implode("\n", $lines);
        // Telegram's public username link opens a chat draft, not a sent message.
        $url = app(CustomerCancellationPolicy::class)->support()['support_url'];

        return ['text' => $text, 'telegram_url' => $url === null ? null : $url.'?'.http_build_query(['text' => $text], '', '&', PHP_QUERY_RFC3986),
            'requires_user_send' => true];
    }
}
