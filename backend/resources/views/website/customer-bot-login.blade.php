@extends('website.layout')
@php($a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale))
@section('no-contact', '1')
@section('content')
<section class="container customer-auth-page">
    <h1 class="page-title">{{ $a('bot_login') }}</h1>
    <div class="customer-auth-panel customer-bot-panel" data-customer-bot-login data-state="waiting"
        data-poll-url="{{ $botPollUrl }}" data-expires-in="{{ (int) $botChallenge['expires_in'] }}"
        data-expired-message="{{ $a('link_expired') }}" data-ready-message="{{ $a('bot_ready') }}">
        <p>{{ $a('bot_code_help') }}</p>
        <div class="customer-bot-code"><strong data-confirmation-code>{{ $botChallenge['confirmation_code'] }}</strong></div>
        <a class="button button-primary" href="{{ $botChallenge['deep_link'] }}" target="_blank" rel="noopener noreferrer">{{ $a('open_bot') }}</a>
        <p class="field-help">{{ $a('bot_return_help') }}</p>
        <p class="customer-bot-status" role="status" aria-live="polite" data-bot-status>{{ $a('bot_waiting') }}</p>
        <form method="post" action="{{ $botConsumeUrl }}" data-bot-consume>@csrf<button class="button button-outline" type="submit">{{ $a('bot_continue') }}</button></form>
        <a class="customer-bot-back" href="/{{ $locale }}/account/login">{{ $a('back_to_login') }}</a>
    </div>
</section>
@endsection
