@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale);
    $checkedDates = !empty($dates['starts_on']) && !empty($dates['ends_on']);
    $detailCustomTitle = trim((string) ($vehicle['presentation']['title'] ?? ''));
    $detailTitle = $detailCustomTitle !== '' ? $detailCustomTitle : $vehicle['name'];
    $detailTitlePrefix = $detailTitle;
    $detailTitleEngine = null;
    $detailTitleSuffix = '';
    $detailEngineMatch = [];
    if (!empty($vehicle['engine_cc'])) {
        $detailEnginePattern = preg_quote((string) $vehicle['engine_cc'], '/');
        if (preg_match('/(?<!\d)'.$detailEnginePattern.'\s*cc\b/i', $detailTitle, $detailEngineMatch, PREG_OFFSET_CAPTURE)) {
            $detailTitlePrefix = substr($detailTitle, 0, $detailEngineMatch[0][1]);
            $detailTitleEngine = $detailEngineMatch[0][0];
            $detailTitleSuffix = substr($detailTitle, $detailEngineMatch[0][1] + strlen($detailEngineMatch[0][0]));
        } elseif (preg_match('/(?<!\d)'.$detailEnginePattern.'$/', $detailTitle, $detailEngineMatch, PREG_OFFSET_CAPTURE)) {
            $detailTitlePrefix = rtrim(substr($detailTitle, 0, $detailEngineMatch[0][1]));
            $detailTitlePrefix .= $detailTitlePrefix !== '' ? ' ' : '';
            $detailTitleEngine = $vehicle['engine_cc'].'cc';
        } elseif ($vehicle['type'] === 'scooter' && $detailCustomTitle === '') {
            $detailTitlePrefix = rtrim($detailTitle).' ';
            $detailTitleEngine = $vehicle['engine_cc'].'cc';
        }
    }
@endphp
@section('source-page', 'vehicle')
@section('no-contact', '1')
@section('v2-book-url', '#vehicle-booking')
@section('content')
<div class="information-page vehicle-detail-page" data-vehicle-id="{{ $vehicle['id'] }}">
<div class="information-container vehicle-source-content">
    <a class="back-link" href="{{ $navigation[$vehicle['type'] === 'car' ? 'cars' : 'scooters'] }}{{ !empty($dates['starts_on']) && !empty($dates['ends_on']) ? '?'.http_build_query(\Illuminate\Support\Arr::only($dates, ['starts_on', 'ends_on'])) : '' }}">{{ $t('back_catalog') }}</a>
    <div class="vehicle-source-hero" data-source-section="hero" data-source-node="193:4546">
        <div class="detail-media" data-source-section="gallery">@include('website.partials.vehicle-gallery')
            {{-- Desktop: the spec cards sit under the photos (phones keep them in the summary). --}}
            @include('website.partials.vehicle-spec-grid', ['specGridClass' => 'vehicle-media-spec-grid'])</div>
        <div class="vehicle-source-summary">
            <p class="vehicle-source-category">{{ $vehicle['category'] ?: $t('nav_'.($vehicle['type'] === 'car' ? 'cars' : 'scooters')) }}</p>
            <h1>{{ $detailTitlePrefix }}@if($detailTitleEngine !== null)<span class="vehicle-title-engine">{{ $detailTitleEngine }}</span>{{ $detailTitleSuffix }}@endif</h1>
            @if(!empty($vehicle['presentation']['title']) && $vehicle['presentation']['title'] !== $vehicle['name'])<p class="vehicle-instance-name">{{ $vehicle['name'] }}</p>@endif
            <p class="vehicle-source-meta">@if($vehicle['year'] !== null){{ $vehicle['year'] }}@endif @if($vehicle['color'] !== null)@if($vehicle['year'] !== null)<span aria-hidden="true">·</span> @endif<span class="vehicle-source-color">{{ $vehicle['color'] }}</span>@endif @if($vehicle['abs'])<span class="vehicle-source-abs">ABS</span>@endif</p>
            @include('website.partials.vehicle-rates')
            @include('website.partials.vehicle-summary', ['sourceDetail' => true])
            <div class="vehicle-source-actions"><a class="button button-primary" href="#vehicle-booking" data-open-detail-booking>{{ $t('check_price') }}</a><a class="button button-outline" href="{{ $website['support']['support_url'] ?? $navigation['contact'] }}" @if(!empty($website['support']['support_url'])) rel="noopener noreferrer" data-contact-channel="telegram" @endif>{{ $p('detail.ask_team') }}</a></div>
        </div>
    </div>
    <details class="vehicle-booking-disclosure" id="vehicle-booking" data-disclosure data-source-section="booking" @if($checkedDates || $quote || ($quoteError ?? null)) open @endif>
        <summary>{{ $t('check_price') }}<span class="chevron" aria-hidden="true"></span></summary>
        <div class="vehicle-booking-content" data-calendar-scope>
            @include('website.partials.calendar', ['calendarId' => 'detail-availability'])
            <div class="vehicle-booking-form">
            <form method="get" action="{{ $vehicle['url'] }}" data-quote-form data-endpoint="{{ $quoteUrl }}" data-booking-url="{{ $vehicle['booking_url'] }}">
                @include('website.partials.dates', ['datesRequired' => true, 'dateId' => 'vehicle'])
                <button class="button button-primary full-width" type="submit" data-quote-button>{{ $t('check_price') }}</button>
            </form>
            @include('website.partials.quote')
            <a class="button button-primary full-width" data-booking-link
                @if(in_array($quoteError ?? null, ['vehicle_unavailable', 'unavailable', 'minimum_rental_days'], true))
                    aria-disabled="true" tabindex="-1"
                @else
                    href="{{ $vehicle['booking_url'] }}"
                @endif
            >{{ $t('request_rental') }}</a>
            <p class="field-help">{{ $t('pending_note') }}</p>
            </div>
        </div>
    </details>
    <section class="information-section vehicle-included" aria-labelledby="vehicle-included-title" data-source-section="requirements" data-source-node="193:4589">
        <p class="information-eyebrow">{{ $p('detail.included_kicker') }}</p><h2 id="vehicle-included-title">{{ $p('detail.included_title') }}</h2>
        @php
            $includedCards = [
            ['fleet', '<circle cx="5.5" cy="17.5" r="2.5"/><circle cx="18.5" cy="17.5" r="2.5"/><path d="M8 17.5h7l2-6h-4M17 11.5 15 5h-2.5M8 17.5 6.5 12H3"/>'],
            ['delivery', '<path d="M12 21s-7-6.2-7-11.5a7 7 0 0 1 14 0C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>'],
            ['support', '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2.5" y="13" width="4" height="6" rx="1.5"/><rect x="17.5" y="13" width="4" height="6" rx="1.5"/><path d="M19.5 19c0 1.5-1.5 2.5-4 2.5H13"/>'],
            ['docs', '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h4"/>'],
        ];
        @endphp
        {{-- Same cards as "At a glance" on the home page. --}}
        <ul class="vehicle-included-cards">@foreach($includedCards as [$key, $icon])<li><span class="vehicle-included-ico"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icon !!}</svg></span><div><b>{{ $p('detail.inc_'.$key) }}</b><span>{{ $p('detail.inc_'.$key.'_s') }}</span></div></li>@endforeach</ul>
    </section>
    @if(count($relatedVehicles ?? []))
        <section class="information-section vehicle-related" aria-labelledby="related-heading" data-source-section="related" data-source-node="193:4616"><p class="information-eyebrow">{{ $p('detail.related_kicker') }}</p><h2 id="related-heading">{{ $p($vehicle['type'] === 'car' ? 'detail.related_cars' : 'detail.related_scooters') }}</h2>{{-- Same cards as the catalogue: one row of three. --}}@php($relatedCatalog = $vehicle['type'] === 'car' ? 'cars' : 'scooters')<div class="vehicle-related-cards"><div class="vehicle-grid vehicle-grid-{{ $relatedCatalog }}">@foreach(array_slice($relatedVehicles, 0, 3) as $relatedVehicle)@include('website.partials.card', ['vehicle' => $relatedVehicle, 'catalog' => $relatedCatalog])@endforeach</div></div></section>
    @endif
</div>
</div>
@include('website.partials.client-messages')
@endsection
