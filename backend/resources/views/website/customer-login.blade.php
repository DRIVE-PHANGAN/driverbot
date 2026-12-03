@extends('website.layout')
@php
    $a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale);
    $availableProviders = collect($providers)->contains(fn ($provider) => ($provider['enabled'] ?? false) === true);
    $acceptingRequests = ($website['accepting_requests'] ?? false) === true;
@endphp
@section('no-contact', '1')
@section('content')
<section class="container customer-auth-page">
    <p class="eyebrow">{{ $website['name'] }}</p>
    <h1 class="page-title">{{ $a('login_title') }}</h1>
    <p class="section-intro">{{ $a('login_intro') }}</p>
    <div class="customer-auth-panel">
        @if(!empty($authError) || $errors->has('auth'))<p class="field-error" role="alert">{{ $a('failed') }}</p>@endif
        @if(session('native_auth_notice'))<p class="notice-panel" role="status">{{ $a(session('native_auth_notice')) }}</p>@endif
        @if($errors->any() && !$errors->has('auth'))<p class="field-error" role="alert">{{ $a('check_fields') }}</p>@endif
        @if($botEnabled ?? false)
            <form method="post" action="/{{ $locale }}/account/telegram/start">@csrf<button class="button button-primary" type="submit">{{ $a('bot_login') }}</button></form>
        @endif
        @if($emailEnabled ?? false)
            <section class="customer-email-login" aria-labelledby="email-login-heading">
                <h2 id="email-login-heading">{{ $a('email_login') }}</h2>
                <form method="post" action="/{{ $locale }}/account/email/login">
                    @csrf
                    <div class="field"><label for="login-email">{{ $a('email_label') }}</label><input id="login-email" name="email" type="email" autocomplete="email" maxlength="254" required></div>
                    <div class="field"><label for="login-password">{{ $a('password_label') }}</label><input id="login-password" name="password" type="password" autocomplete="current-password" maxlength="128" required></div>
                    <button class="button button-primary" type="submit">{{ $a('email_login') }}</button>
                </form>
                <details class="contact-optional-disclosure customer-auth-disclosure" data-auth-disclosure><summary aria-expanded="false">{{ $a('email_register') }}<span class="chevron" aria-hidden="true"></span></summary><div class="contact-optional-fields"><div class="customer-auth-disclosure-body"><p>{{ $a('email_first_help') }}</p>
                <form method="post" action="/{{ $locale }}/account/email/request">@csrf<input type="hidden" name="purpose" value="register"><div class="field"><label for="register-email">{{ $a('email_label') }}</label><input id="register-email" name="email" type="email" autocomplete="email" maxlength="254" required></div><button class="button button-outline" type="submit">{{ $a('send_link') }}</button></form>
                </div></div></details>
                <details class="contact-optional-disclosure customer-auth-disclosure" data-auth-disclosure><summary aria-expanded="false">{{ $a('forgot_password') }}<span class="chevron" aria-hidden="true"></span></summary><div class="contact-optional-fields"><div class="customer-auth-disclosure-body">
                <form method="post" action="/{{ $locale }}/account/email/request">@csrf<input type="hidden" name="purpose" value="reset"><div class="field"><label for="reset-email">{{ $a('email_label') }}</label><input id="reset-email" name="email" type="email" autocomplete="email" maxlength="254" required></div><button class="button button-outline" type="submit">{{ $a('send_reset') }}</button></form>
                </div></div></details>
            </section>
        @else
            <p class="field-help">{{ $a('email_unavailable') }} <a href="{{ $navigation['contact'] }}">{{ __('website.talk', [], $locale) }}</a></p>
        @endif
        @if($availableProviders)
        @include('website.partials.customer-providers')
        <p class="field-help" id="customer-provider-availability">{{ $a($availableProviders ? 'provider_ownership_help' : 'providers_unavailable') }}</p>
        @elseif(!(($emailEnabled ?? false) || ($botEnabled ?? false)))
            <p class="field-help">{{ $a('providers_unavailable') }}</p>
        @endif
        <div class="customer-guest-path">
            <h2>{{ $a($acceptingRequests ? 'guest_heading' : 'guest_browse_heading') }}</h2>
            <p>{{ $a($acceptingRequests ? 'guest_body' : 'guest_browse_body') }}</p>
            <div class="customer-auth-actions"><a class="button button-outline" href="{{ $navigation['scooters'] }}">{{ $a('browse_scooters') }}</a><a class="button button-outline" href="{{ $navigation['cars'] }}">{{ $a('browse_cars') }}</a></div>
        </div>
    </div>
</section>
@endsection
