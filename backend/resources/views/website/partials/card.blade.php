@php
    $availabilityStatus = $vehicle['availability']['status'] ?? 'not_checked';
    $cardQuote = $availabilityStatus === 'unavailable' ? null : ($vehicle['quote'] ?? null);
    $pricePreview = $vehicle['pricePreview'] ?? null;
    $formatPrice = fn ($amount) => rtrim(rtrim(number_format((float) $amount, 2, '.', ','), '0'), '.');
    $formatDailyPrice = fn ($amount, $currency) => $currency === 'THB' ? number_format((float) $amount, 0, '.', ',') : $formatPrice($amount);
    $hasPreview = $availabilityStatus === 'not_checked' && !$cardQuote && $pricePreview && ($pricePreview['day'] || $pricePreview['month']);
    $presentation = $vehicle['presentation'] ?? null;
    $structuredModel = trim((string) ($vehicle['model'] ?? ''));
    if (($vehicle['type'] ?? '') === 'car' && $structuredModel !== '') {
        $structuredModel = trim(($vehicle['brand'] ?? '').' '.$structuredModel);
    }
    $cardName = trim((string) ($presentation['title'] ?? '')) ?: ($structuredModel ?: $vehicle['name']);
    $cover = $presentation['cover'] ?? null;
    // The oversized Figma fill paints nearly 481 CSS pixels across a 430px scooter card.
    $coverImage = $cover['variants'][($vehicle['type'] ?? '') === 'scooter' && ($cover['kind'] ?? null) === 'artwork' ? 'card_2x' : 'card'] ?? null;
    $coverRetina = $cover['variants']['card_2x'] ?? null;
    $catalogAverage = $vehicle['catalog_price_average'] ?? null;
    $catalogCurrency = $vehicle['catalog_price_currency'] ?? $cardQuote['currency'] ?? 'THB';
    $periodDays = $cardQuote['total_days'] ?? (!empty($filters['starts_on']) && !empty($filters['ends_on']) ? (int) \Carbon\CarbonImmutable::parse($filters['starts_on'])->diffInDays(\Carbon\CarbonImmutable::parse($filters['ends_on'])) : null);
@endphp
@if(config('website.design') === 'v2' && ($vehicle['type'] ?? '') === 'car')
@include('website.partials.card-car-v2')
@else
<article class="vehicle-card vehicle-card-{{ $vehicle['type'] ?? ($catalog ?? 'vehicle') }} source-catalog-card" data-vehicle-card="{{ $vehicle['id'] }}">
    <div class="catalog-card-face">
    <a class="vehicle-visual" href="{{ $vehicle['url'] }}" aria-label="{{ $vehicle['name'] }}" title="{{ $vehicle['name'] }}">
        @if(($vehicle['type'] ?? '') === 'scooter' && ($vehicle['abs'] ?? false) === true)<img class="catalog-abs-badge" src="/website/icons/abs-original.svg" width="59" height="20" alt="ABS">@endif
        <div class="vehicle-card-heading"><h3>{{ $cardName }}</h3>@if($vehicle['category'])<p>{{ $vehicle['category'] }}</p>@endif</div>
        @if($cover)
            <div class="catalog-card-image">
                <img class="vehicle-photo website-cover website-cover-{{ $cover['kind'] }}" src="{{ $coverImage['url'] }}"
                    @if($coverImage['width'] < $coverRetina['width'])
                        srcset="{{ $coverImage['url'] }} {{ $coverImage['width'] }}w, {{ $coverRetina['url'] }} {{ $coverRetina['width'] }}w"
                        sizes="(max-width: 700px) 100vw, (max-width: 1100px) 50vw, 33vw"
                    @endif
                    alt="{{ $cover['alt'] }}" width="{{ $coverImage['width'] }}" height="{{ $coverImage['height'] }}" loading="lazy">
            </div>
        @elseif($vehicle['primary_photo'])
            <div class="catalog-card-image">
            <img class="vehicle-photo" src="{{ $vehicle['primary_photo']['url'] }}" alt="{{ $vehicle['primary_photo']['alt'] }}" width="620" height="340" loading="lazy">
            </div>
        @else
            <div class="photo-pending">{{ $t('photo_pending') }}</div>
        @endif
        <dl class="card-specs">
        @foreach ((($vehicle['type'] ?? '') === 'scooter' ? ['engine_cc', 'year'] : ['year', 'engine_cc']) as $spec)
            @if($vehicle[$spec] !== null)
                <div data-card-spec="{{ $spec }}"><dt><img src="/website/icons/{{ $spec === 'engine_cc' ? 'engine' : 'calendar' }}.svg" alt="" width="28" height="26"><span class="sr-only">{{ $t($spec) }}</span></dt><dd>{{ $spec === 'engine_cc' && ($vehicle['type'] ?? '') === 'car' ? number_format((int) $vehicle[$spec], 0, '.', '.') : $vehicle[$spec] }}{{ $spec === 'engine_cc' ? (($vehicle['type'] ?? '') === 'car' ? ' cc' : 'cc') : '' }}</dd></div>
            @endif
        @endforeach
        </dl>
        @if(($vehicle['type'] ?? '') === 'car')
            <dl class="catalog-car-features">
                @foreach(['seats', 'transmission'] as $spec)
                    @if($vehicle[$spec] !== null)<div><dt @if($spec === 'transmission') class="sr-only" @endif>{{ $t($spec) }}</dt><dd><img src="/website/icons/{{ $spec }}.svg" width="16" height="16" alt="">{{ $spec === 'transmission' ? $t($vehicle[$spec]) : $vehicle[$spec] }}</dd></div>@endif
                @endforeach
            </dl>
        @endif
    </a>
    <div class="card-offer">
        <div class="card-rate-row">
            <div class="preview-rates">
                @if($hasPreview)
                    <div title="{{ $t('daily_average') }}"><strong>@if($pricePreview['day'])<span>{{ $pricePreview['day']['currency'] === 'THB' ? '฿' : $pricePreview['day']['currency'] }}</span> {{ $formatDailyPrice($pricePreview['day']['average_daily'], $pricePreview['day']['currency']) }}@else — @endif</strong><b aria-hidden="true">{{ $t('preview_day') }}</b><span class="sr-only">{{ $t('daily_average') }}</span></div>
                    <div aria-label="{{ $t('preview_month') }}"><strong>@if($pricePreview['month'])<span>{{ $pricePreview['month']['currency'] === 'THB' ? '฿' : $pricePreview['month']['currency'] }}</span> {{ $formatPrice($pricePreview['month']['final_total']) }}@else — @endif</strong><b>{{ $t('preview_month') }}</b></div>
                @else
                    <div title="{{ $t('daily_average') }}"><strong>@if(($cardQuote['average_daily'] ?? $catalogAverage) !== null)<span>{{ $catalogCurrency === 'THB' ? '฿' : $catalogCurrency }}</span> {{ $formatDailyPrice($cardQuote['average_daily'] ?? $catalogAverage, $catalogCurrency) }}@else — @endif</strong><b aria-hidden="true">{{ $t('preview_day') }}</b><span class="sr-only">{{ $t('daily_average') }}@if($availabilityStatus === 'unavailable') · {{ $t('catalog_unavailable') }}@endif</span></div>
                    <div aria-label="{{ $cardQuote ? $t('period_total') : $t($availabilityStatus === 'unavailable' ? 'catalog_busy_price' : 'choose_dates') }}"><strong>@if($cardQuote)<span>{{ $cardQuote['currency'] === 'THB' ? '฿' : $cardQuote['currency'] }}</span> {{ $formatPrice($cardQuote['final_total']) }}@else — @endif</strong><b>{{ $periodDays ? $t('days', ['count' => $periodDays]) : $t('period_total') }}</b></div>
                @endif
            </div>
            <a class="button button-primary" href="{{ $vehicle['url'] }}">{{ $t('details') }}<img class="card-details-chevron" src="/website/icons/details-chevron.svg" alt="" width="16" height="16" aria-hidden="true"></a>
        </div>
        @if($hasPreview && (int) ($pricePreview['day']['total_days'] ?? 0) > 0)<p class="card-price-basis">{{ $t('preview_minimum', ['count' => $pricePreview['day']['total_days']]) }}</p>@endif
    </div>
    </div>
</article>
@endif
