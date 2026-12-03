@php
    $requestContactLinks = [];
    foreach (['telegram' => ['t.me', 'telegram.me'], 'whatsapp' => ['wa.me', 'api.whatsapp.com', 'www.whatsapp.com']] as $channel => $hosts) {
        $url = $website['contacts'][$channel] ?? null;
        $parts = is_string($url) ? parse_url($url) : false;
        if (is_array($parts) && ($parts['scheme'] ?? '') === 'https' && in_array(strtolower($parts['host'] ?? ''), $hosts, true) && !isset($parts['user']) && !isset($parts['pass']) && !preg_match('/[\x00-\x20]/', $url)) {
            $requestContactLinks[$channel] = $url;
        }
    }
@endphp
<section class="notice-panel request-contact-recommendation" aria-labelledby="request-contact-heading">
    <h2 id="request-contact-heading">{{ $t('request_contact_heading') }}</h2>
    @if($requestContactLinks)
        <p>{{ $t('request_contact_recommendation', ['channels' => implode(' '.$t('request_contact_or').' ', array_map(fn ($channel) => $channel === 'telegram' ? 'Telegram' : 'WhatsApp', array_keys($requestContactLinks)))]) }}</p>
        <div class="contact-links">
            @foreach($requestContactLinks as $channel => $url)
                <a class="button button-outline" href="{{ $url }}" rel="noopener noreferrer" data-contact-channel="{{ $channel }}">{{ $t('request_contact_'.$channel) }}</a>
            @endforeach
        </div>
    @else
        <p>{{ $t('request_contact_unavailable') }}</p>
    @endif
</section>
