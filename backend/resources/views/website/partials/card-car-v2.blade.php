{{-- Car catalog card of the v2 design (owner's card mockup). Included by card.blade.php, which prepares the price, cover and name variables. --}}
@php
    $carTitle = trim(($vehicle['brand'] ?? '').' '.($vehicle['model'] ?? '')) ?: $cardName;
    $carTrim = trim((string) ($vehicle['trim'] ?? ''));
    $carSubtitle = array_values(array_filter([$vehicle['category'] ?? null, !empty($vehicle['transmission']) ? $t($vehicle['transmission']) : null]));
    $carFeatures = array_values(array_filter([
        !empty($vehicle['seats']) ? ['seats', $t('card_seats', ['count' => $vehicle['seats']])] : null,
        !empty($vehicle['bags']) ? ['bags', $t('card_bags', ['count' => $vehicle['bags']])] : null,
        !empty($vehicle['transmission']) ? ['transmission', $t($vehicle['transmission'])] : null,
        ($vehicle['bluetooth'] ?? null) === true ? ['bluetooth', $t('card_bluetooth')] : null,
        ($vehicle['rear_camera'] ?? null) === true ? ['camera', $t('card_rear_camera')] : null,
        ($vehicle['hybrid'] ?? null) === true ? ['hybrid', $t('card_hybrid')] : null,
    ]));
    $carIcons = [
        'seats' => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/>',
        'bags' => '<rect x="6" y="7" width="12" height="14" rx="2"/><path d="M9 7V4h6v3M10 11v6M14 11v6"/>',
        'transmission' => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M8.5 17 12 7l3.5 10M9.7 13.5h4.6"/>',
        'bluetooth' => '<path d="m7 7 10 10-5 5V2l5 5L7 17"/>',
        'camera' => '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
        'hybrid' => '<circle cx="12" cy="12" r="9"/><path d="m13 6-4 7h4l-2 5"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'engine' => '<path d="M7 8h7l2 2h2v3h2v-2h1v6h-1v-2h-2v3h-3l-2 2H8l-2-2H4v-3H2v-3h2V9h3z"/><path d="M9 5h4M11 5v3"/>',
    ];
    $carIcon = fn (string $name) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$carIcons[$name].'</svg>';
    $carPrice = function (?array $price, string $amountKey, string $label) use ($formatPrice, $formatDailyPrice) {
        if ($price === null || ($price[$amountKey] ?? null) === null) {
            return null;
        }
        $currency = $price['currency'] ?? 'THB';
        $amount = $amountKey === 'average_daily' ? $formatDailyPrice($price[$amountKey], $currency) : $formatPrice($price[$amountKey]);

        return ['symbol' => $currency === 'THB' ? '฿' : $currency, 'amount' => $amount, 'label' => $label];
    };
    if ($hasPreview) {
        $carPrices = [$carPrice($pricePreview['day'] ?? null, 'average_daily', $t('preview_day')), $carPrice($pricePreview['month'] ?? null, 'final_total', $t('preview_month'))];
    } else {
        $carDaily = ($cardQuote['average_daily'] ?? $catalogAverage) !== null ? ['currency' => $catalogCurrency, 'average_daily' => $cardQuote['average_daily'] ?? $catalogAverage] : null;
        $carPrices = [$carPrice($carDaily, 'average_daily', $t('preview_day')), $cardQuote ? $carPrice($cardQuote, 'final_total', $periodDays ? '· '.$t('days', ['count' => $periodDays]) : $t('period_total')) : null];
    }
@endphp
<article class="vehicle-card vehicle-card-car car-card-v2" data-vehicle-card="{{ $vehicle['id'] }}">
    <a class="car-card-link" href="{{ $vehicle['url'] }}" aria-label="{{ $vehicle['name'] }}" title="{{ $vehicle['name'] }}">
        <div class="car-card-head">
            <h3>{{ $carTitle }}@if($carTrim !== '')<span class="car-card-trim">{{ $carTrim }}</span>@endif</h3>
            @if($carSubtitle !== [] || ($vehicle['hybrid'] ?? null) === true)
                <p class="car-card-sub"><span>{{ implode(' · ', $carSubtitle) }}</span>@if(($vehicle['hybrid'] ?? null) === true)<b class="car-card-hybrid">{{ $t('card_hybrid_badge') }}</b>@endif</p>
            @endif
            <dl class="car-card-chips">
                @if($vehicle['year'] !== null)<div><dt>{!! $carIcon('calendar') !!}<span class="sr-only">{{ $t('year') }}</span></dt><dd>{{ $vehicle['year'] }}</dd></div>@endif
                @if($vehicle['engine_cc'] !== null)<div><dt>{!! $carIcon('engine') !!}<span class="sr-only">{{ $t('engine_cc') }}</span></dt><dd>{{ number_format((int) $vehicle['engine_cc'], 0, '.', '.') }} cc</dd></div>@endif
            </dl>
        </div>
        <div class="car-card-image">
            @if($cover)
                <img class="vehicle-photo website-cover website-cover-{{ $cover['kind'] }}" src="{{ $coverImage['url'] }}"
                    @if($coverImage['width'] < $coverRetina['width']) srcset="{{ $coverImage['url'] }} {{ $coverImage['width'] }}w, {{ $coverRetina['url'] }} {{ $coverRetina['width'] }}w" sizes="(max-width: 700px) 100vw, 400px" @endif
                    alt="{{ $cover['alt'] }}" width="{{ $coverImage['width'] }}" height="{{ $coverImage['height'] }}" loading="lazy">
            @elseif($vehicle['primary_photo'])
                <img class="vehicle-photo" src="{{ $vehicle['primary_photo']['url'] }}" alt="{{ $vehicle['primary_photo']['alt'] }}" width="620" height="340" loading="lazy">
            @else
                <div class="photo-pending">{{ $t('photo_pending') }}</div>
            @endif
        </div>
        @if($carFeatures !== [])
            <ul class="car-card-features">
                @foreach($carFeatures as [$icon, $label])<li>{!! $carIcon($icon) !!}<span>{{ $label }}</span></li>@endforeach
            </ul>
        @endif
    </a>
    <div class="car-card-offer">
        @foreach($carPrices as $price)
            <p @class(['car-card-price', 'is-empty' => $price === null])>@if($price)<strong><span>{{ $price['symbol'] }}</span> {{ $price['amount'] }}</strong> <b>{{ $price['label'] }}</b>@else<strong>—</strong> <b>{{ $loop->first ? $t('preview_day') : $t('choose_dates') }}</b>@endif</p>
        @endforeach
        <a class="car-card-button" href="{{ $vehicle['url'] }}">{{ $t('details') }}<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg></a>
        @if($hasPreview && (int) ($pricePreview['day']['total_days'] ?? 0) > 0)<p class="card-price-basis">{{ $t('preview_minimum', ['count' => $pricePreview['day']['total_days']]) }}</p>@endif
        @if($availabilityStatus === 'unavailable')<p class="card-price-basis">{{ $t('catalog_unavailable') }}</p>@endif
    </div>
</article>
