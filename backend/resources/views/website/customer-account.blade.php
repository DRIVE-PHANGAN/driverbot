@extends('website.layout')
@php
    $a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale);
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $connectedProviders = $account['profile']['providers'];
@endphp
@section('no-contact', '1')
@section('content')
<section class="container customer-account-page">
    <header class="customer-account-heading">
        <div><p class="eyebrow">{{ $website['name'] }}</p><h1 class="page-title">{{ $a('account_title') }}</h1><p class="section-intro">{{ $account['profile']['name'] }}</p></div>
        <form method="post" action="{{ $accountLinks['logout'] }}">@csrf<button class="button button-outline" type="submit">{{ $a('logout') }}</button></form>
    </header>
    @if($errors->has('auth'))<p class="field-error" role="alert">{{ $a('failed') }}</p>@endif
    <div class="customer-account-grid">
        <section class="customer-request-list" aria-labelledby="customer-requests-heading">
            <h2 id="customer-requests-heading">{{ $a('requests_heading') }}</h2>
            <p class="field-help">{{ $a('requests_scope') }}</p>
            @forelse($account['requests'] as $customerRequest)
                @php $requestStatus = 'status_'.$customerRequest['status']; @endphp
                <article class="customer-request-card">
                    <div class="customer-request-topline"><h3>{{ $customerRequest['vehicle']['name'] }}</h3><p class="status-badge">{{ Lang::has('website.'.$requestStatus, $locale) ? $t($requestStatus) : $t('status_unknown') }}</p></div>
                    <dl>
                        <div><dt>{{ $t('starts_on') }}</dt><dd>{{ $customerRequest['starts_on'] }} · {{ $customerRequest['pickup_time'] ?? $t('time_not_set') }}</dd></div>
                        <div><dt>{{ $t('ends_on') }}</dt><dd>{{ $customerRequest['ends_on'] }} · {{ $customerRequest['return_time'] ?? $t('time_not_set') }}</dd></div>
                        <div><dt>{{ $t('period_total') }}</dt><dd>{{ $customerRequest['price'] ? number_format((float) $customerRequest['price']['final_total'], 0).' '.$customerRequest['price']['currency'] : $a('price_not_set') }}</dd></div>
                        @if($customerRequest['price'] && ($customerRequest['price']['daily_average'] ?? null) !== null)<div data-rental-average data-average="{{ $customerRequest['price']['daily_average'] }}" data-days="{{ $customerRequest['price']['total_days'] }}"><dt>{{ $t('daily_average') }}</dt><dd>{{ number_format((float) $customerRequest['price']['daily_average'], 0) }} {{ $customerRequest['price']['currency'] }} · {{ $t('days', ['count' => $customerRequest['price']['total_days']]) }}</dd></div>@endif
                    </dl>
                    <p class="field-help customer-request-reference">{{ $t('reference') }}: {{ $customerRequest['reference'] }}</p>
                    <a class="button button-outline" href="{{ $customerRequest['status_url'] }}">{{ $a('open_request') }}</a>
                    @if(isset($customerRequest['cancellation'], $customerRequest['cancel_url']))
                        @include('website.partials.customer-cancellation', ['requestBooking' => $customerRequest])
                    @endif
                </article>
            @empty
                <div class="notice-panel"><h3>{{ $a('requests_empty') }}</h3><p>{{ $a('requests_empty_body') }}</p><a class="button button-outline" href="{{ $navigation['scooters'] }}">{{ $a('browse_scooters') }}</a></div>
            @endforelse
            @if($account['pagination']['page'] > 1 || $account['pagination']['has_more'])
                <nav class="customer-account-pagination" aria-label="{{ $a('pagination') }}">
                    @if($account['pagination']['page'] > 1)<a class="button button-outline" href="{{ $accountLinks['account'].'?page='.($account['pagination']['page'] - 1) }}">{{ $a('previous_page') }}</a>@endif
                    @if($account['pagination']['has_more'])<a class="button button-outline" href="{{ $accountLinks['account'].'?page='.($account['pagination']['page'] + 1) }}">{{ $a('next_page') }}</a>@endif
                </nav>
            @endif
        </section>
        <aside class="customer-account-security">
            <section class="customer-auth-panel">
                <h2>{{ $a('sign_in_methods') }}</h2><p>{{ $a('link_help') }}</p>
                @if(session('native_auth_notice'))<p class="notice-panel" role="status">{{ $a(session('native_auth_notice')) }}</p>@endif
                @if($botConnected ?? false)<p>{{ $a('bot_connected') }}</p>
                @elseif($botEnabled ?? false)<form method="post" action="/{{ $locale }}/account/telegram/link">@csrf<button class="button button-outline" type="submit">{{ $a('bot_link') }}</button></form>@endif
                @if($emailConnected ?? false)<p>{{ $a('email_connected') }}</p>
                @elseif($emailEnabled ?? false)
                    <h3>{{ $a('add_email') }}</h3><p>{{ $a('email_first_help') }}</p>
                    <form method="post" action="/{{ $locale }}/account/email/request">@csrf<input type="hidden" name="purpose" value="add_email"><div class="field"><label for="add-email">{{ $a('email_label') }}</label><input id="add-email" name="email" type="email" autocomplete="email" maxlength="254" required></div><button class="button button-outline" type="submit">{{ $a('send_link') }}</button></form>
                @endif
                @if(collect($providers)->contains(fn ($provider) => ($provider['enabled'] ?? false) === true) || $connectedProviders !== [])
                    @include('website.partials.customer-providers', ['providerMode' => 'link'])
                    <p class="field-help" id="customer-provider-availability">{{ $a('provider_ownership_help') }}</p>
                @endif
                @if($account['profile']['verified_phone'])<p>{{ $a('verified_phone') }}: <span class="customer-verified-phone">{{ $account['profile']['verified_phone'] }}</span></p>@else<p class="field-help">{{ $a('phone_not_verified') }}</p>@endif
            </section>
            <section class="customer-auth-panel"><h2>{{ $a('sessions_heading') }}</h2><p>{{ $a('revoke_help') }}</p><form method="post" action="{{ $accountLinks['revoke'] }}">@csrf<button class="button button-outline" type="submit">{{ $a('revoke_sessions') }}</button></form></section>
        </aside>
    </div>
</section>
@endsection
