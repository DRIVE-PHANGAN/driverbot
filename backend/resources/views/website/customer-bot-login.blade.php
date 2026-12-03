@extends('website.layout')
@php($a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale))
@section('no-contact', '1')
@section('content')
<section class="container customer-auth-page">
    <h1 class="page-title">{{ $a('bot_login') }}</h1>
    <div class="customer-auth-panel" data-customer-bot-login>
        <p>{{ $a('bot_code_help') }}</p>
        <p><strong data-confirmation-code>{{ $botChallenge['confirmation_code'] }}</strong></p>
        <a class="button button-primary" href="{{ $botChallenge['deep_link'] }}" target="_blank" rel="noopener noreferrer">{{ $a('open_bot') }}</a>
        <p class="field-help">{{ $a('bot_return_help') }}</p>
        <p role="status" aria-live="polite" data-bot-status>{{ $a('bot_waiting') }}</p>
        <form method="post" action="{{ $botConsumeUrl }}" data-bot-consume>@csrf<button class="button button-outline" type="submit">{{ $a('bot_continue') }}</button></form>
        <a href="/{{ $locale }}/account/login">{{ $a('back_to_login') }}</a>
    </div>
</section>
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    const root = document.querySelector('[data-customer-bot-login]');
    const status = root.querySelector('[data-bot-status]');
    const button = root.querySelector('[data-bot-consume] button');
    const deadline = Date.now() + {{ (int) $botChallenge['expires_in'] }} * 1000;
    let busy = false, finished = false, errors = 0, next;
    button.disabled = true;
    const expired = () => { finished = true; clearTimeout(next); status.textContent = @json($a('link_expired')); };
    const schedule = delay => { if (!finished) next = setTimeout(poll, Math.min(delay, Math.max(0, deadline - Date.now()))); };
    const poll = async () => {
        if (finished || busy) return;
        if (Date.now() >= deadline) { expired(); return; }
        if (document.hidden) { schedule(2000); return; }
        busy = true;
        let delay = 2000;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(@json($botPollUrl), {credentials: 'same-origin', headers: {Accept: 'application/json'}, cache: 'no-store', signal: controller.signal});
            if (response.status === 429 || response.status >= 500) {
                errors += 1;
                const retryAfter = Number(response.headers.get('Retry-After'));
                delay = Math.min(15000, Math.max(2000, retryAfter > 0 ? retryAfter * 1000 : 2000 * 2 ** Math.min(errors, 3)));
                return;
            }
            if (!response.ok) { expired(); return; }
            errors = 0;
            if ((await response.json()).data?.status === 'ready') {
                finished = true; clearTimeout(next); button.disabled = false; status.textContent = @json($a('bot_ready'));
            }
        } catch (_) { errors += 1; delay = Math.min(15000, 2000 * 2 ** Math.min(errors, 3)); }
        finally { clearTimeout(timeout); busy = false; schedule(delay); }
    };
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !finished) { clearTimeout(next); poll(); } });
    schedule(2000);
})();
</script>
@endsection
