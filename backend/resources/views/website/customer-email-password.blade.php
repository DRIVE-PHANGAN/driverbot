@extends('website.layout')
@php($a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale))
@section('no-contact', '1')
@section('content')
<section class="container customer-auth-page">
    <h1 class="page-title">{{ $a('choose_password') }}</h1>
    <div class="customer-auth-panel">
        @if($tokenValid)
            <p>{{ $a('password_help') }}</p><p class="field-help">{{ $a('same_browser_help') }}</p>
            @if($errors->any())<p class="field-error" role="alert">{{ $errors->first() }}</p>@endif
            <form method="post" action="{{ $passwordAction }}">
                @csrf
                <div class="field"><label for="new-password">{{ $a('password_label') }}</label><input id="new-password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="128" required></div>
                <div class="field"><label for="confirm-password">{{ $a('password_confirm') }}</label><input id="confirm-password" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="128" required></div>
                <button class="button button-primary" type="submit">{{ $a('save_password') }}</button>
            </form>
        @else
            <p role="alert">{{ $a('link_expired') }}</p>
        @endif
        <a class="button button-outline" href="/{{ $locale }}/account/login">{{ $a('back_to_login') }}</a>
    </div>
</section>
@endsection
