@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $localDeadline = $offer['expires_at'] ? \Carbon\CarbonImmutable::parse($offer['expires_at'])->setTimezone('Asia/Bangkok')->locale($locale)->translatedFormat('j M Y, H:i') : null;
@endphp
@section('no-contact', '1')
@section('content')
<section class="container status-page" data-offer-state="{{ $offer['state'] }}">
    <p class="eyebrow">{{ $website['name'] }}</p>
    <h1 class="page-title">{{ $offer['state'] === 'confirmed' ? $t('offer_confirmed_title') : ($offer['state'] === 'open' ? $t('offer_title') : $t('offer_closed_title')) }}</h1>
    @if(session('offer_confirmed'))<p class="notice-panel" role="status">{{ $t('offer_confirmed_body') }}</p>@endif
    @if($errors->has('offer'))<p class="field-error" role="alert">{{ $errors->first('offer') }}</p>@endif
    <div class="status-panel">
        @if($offer['state'] === 'open')<p>{{ $offer['needs_details'] ? $t('offer_intro_guest') : $t('offer_intro', ['name' => $offer['customer_name']]) }}</p>@endif
        @if($offer['state'] === 'closed')<p>{{ $t('offer_closed_body') }}</p>@endif
        @if(count($offer['vehicles']) > 1)
            <h2>{{ $t('offer_vehicles_heading', ['count' => count($offer['vehicles'])]) }}</h2>
            <ul class="offer-vehicles" data-offer-vehicles>
                @foreach($offer['vehicles'] as $vehicle)
                    <li data-offer-vehicle><span>{{ $vehicle['name'] }}</span>@if($vehicle['price']) <span>{{ number_format((float) $vehicle['price']['final_total'], 0) }} {{ $vehicle['price']['currency'] }}@if(($vehicle['price']['total_days'] ?? 0) > 0) ({{ $t('daily_average') }}: {{ number_format($vehicle['price']['final_total'] / $vehicle['price']['total_days'], 0) }})@endif</span>@endif</li>
                @endforeach
            </ul>
        @else
            <h2>{{ $offer['vehicle_name'] }}</h2>
        @endif
        <dl class="detail-specs">
            <div><dt>{{ $t('reference') }}</dt><dd class="request-reference">{{ $offer['reference'] }}</dd></div>
            <div><dt>{{ $t('starts_on') }}</dt><dd>{{ $offer['starts_on'] }} · {{ $offer['pickup_time'] ?? $t('time_not_set') }}</dd></div>
            <div><dt>{{ $t('ends_on') }}</dt><dd>{{ $offer['ends_on'] }} · {{ $offer['return_time'] ?? $t('time_not_set') }}</dd></div>
            @if($offer['price'])<div><dt>{{ count($offer['vehicles']) > 1 ? $t('offer_group_total') : $t('period_total') }}</dt><dd>{{ number_format((float) $offer['price']['final_total'], 0) }} {{ $offer['price']['currency'] }} · {{ $t('days', ['count' => $offer['price']['total_days']]) }}</dd></div>@if($offer['price']['total_days'] > 0)<div data-rental-average data-average="{{ $offer['price']['final_total'] / $offer['price']['total_days'] }}" data-days="{{ $offer['price']['total_days'] }}"><dt>{{ $t('daily_average') }}</dt><dd>{{ number_format($offer['price']['final_total'] / $offer['price']['total_days'], 0) }} {{ $offer['price']['currency'] }}</dd></div>@endif @endif
            @if($localDeadline)<div><dt>{{ $t('expires_bangkok') }}</dt><dd>{{ $localDeadline }}</dd></div>@endif
        </dl>
        <dl class="payment-conditions">
            @foreach(['prepayment', 'deposit'] as $paymentType)
                <div><dt>{{ $t($paymentType) }}</dt><dd>
                    @if(isset($offer['payments'][$paymentType]['amount']))
                        {{ number_format((float) $offer['payments'][$paymentType]['amount'], 0) }} {{ $offer['payments'][$paymentType]['currency'] }} · {{ $t($offer['payments'][$paymentType]['received'] ? 'payment_received' : 'payment_pending') }}
                    @else
                        {{ $t('confirm_with_team') }}
                    @endif
                </dd></div>
            @endforeach
        </dl>
        @if($offer['state'] === 'open')
            <form method="post" action="{{ $confirmUrl }}" class="offer-confirm-form">
                @csrf
                <input type="hidden" name="terms_version" value="{{ $website['terms_version'] }}">
                <input type="hidden" name="offer_revision" value="{{ $offer['revision'] }}">
                @if($offer['needs_details'])
                    <fieldset class="offer-details" data-offer-details>
                        <legend>{{ $t('offer_details_heading') }}</legend>
                        <div class="field"><label for="offer-name">{{ $t('name') }}</label><input id="offer-name" name="name" autocomplete="name" maxlength="120" required value="{{ old('name') }}" @error('name') aria-invalid="true" aria-describedby="offer-name-error" @enderror>@error('name')<p id="offer-name-error" class="field-error">{{ $message }}</p>@enderror</div>
                        <div class="field"><label for="offer-phone">{{ $t('contact_phone_required') }}</label><input id="offer-phone" name="phone" type="tel" autocomplete="tel" inputmode="tel" maxlength="40" required placeholder="+66" value="{{ old('phone') }}" aria-describedby="offer-phone-help @error('phone') offer-phone-error @enderror" @error('phone') aria-invalid="true" @enderror><p id="offer-phone-help" class="field-help">{{ $t('offer_phone_help') }}</p>@error('phone')<p id="offer-phone-error" class="field-error">{{ $message }}</p>@enderror</div>
                        <div class="field"><label for="offer-telegram">{{ $t('contact_telegram_optional') }}</label><input id="offer-telegram" name="telegram_username" autocomplete="off" maxlength="64" placeholder="@username" value="{{ old('telegram_username') }}" @error('telegram_username') aria-invalid="true" aria-describedby="offer-telegram-error" @enderror>@error('telegram_username')<p id="offer-telegram-error" class="field-error">{{ $message }}</p>@enderror</div>
                    </fieldset>
                @endif
                <label class="terms-check"><input type="checkbox" name="terms_accepted" value="1" required><span>{{ $t('terms_accept') }}. <a href="{{ $navigation['terms'] }}" target="_blank" rel="noopener">{{ $t('terms') }}</a>@if($website['privacy_available']) · <a href="{{ $navigation['privacy'] }}" target="_blank" rel="noopener">{{ $t('privacy') }}</a>@endif</span></label>
                @if($errors->has('terms_accepted'))<p class="field-error" role="alert">{{ $errors->first('terms_accepted') }}</p>@endif
                <button type="submit" class="button button-primary" data-offer-confirm>{{ $t('offer_confirm') }}</button>
            </form>
        @endif
        <p class="field-help">{{ $t('booking_timezone') }}</p>
    </div>
</section>
@endsection
