@php
    $miniType = $vehicle['type'] ?? 'scooter';
    $miniStatus = $vehicle['availability']['status'] ?? 'not_checked';
    $miniQuote = $miniStatus === 'unavailable' ? null : ($vehicle['quote'] ?? null);
    $miniExample = $vehicle['pricePreview'] ?? null;
    $miniPresentation = $vehicle['presentation'] ?? null;
    $miniModel = trim((string) ($vehicle['model'] ?? ''));
    if ($miniType === 'car' && $miniModel !== '') $miniModel = trim(($vehicle['brand'] ?? '').' '.$miniModel);
    $miniName = trim((string) ($miniPresentation['title'] ?? '')) ?: ($miniModel ?: $vehicle['name']);
    if ($miniType === 'scooter' && !empty($vehicle['engine_cc'])) {
        $miniEngine = preg_quote((string) $vehicle['engine_cc'], '/');
        if (!preg_match('/(?<!\d)'.$miniEngine.'\s*cc\b/i', $miniName)) {
            $miniName .= preg_match('/(?<!\d)'.$miniEngine.'$/', $miniName) ? 'cc' : ' '.$vehicle['engine_cc'].'cc';
        }
    }
    $miniCover = $miniPresentation['cover'] ?? null;
    $miniPhoto = $miniCover['variants']['card'] ?? $vehicle['primary_photo'] ?? null;
    $miniPhotoRetina = $miniCover['variants']['card_2x'] ?? null;
    $miniPhotoSizes = ($miniContext ?? 'catalog') === 'catalog' && $miniType === 'car'
        ? 'calc(100vw - 32px)'
        : '(max-width: 720px) calc((100vw - 44px) / 2), (max-width: 1024px) 50vw, 320px';
    $miniRates = $miniQuote ? [
        ['amount' => $miniQuote['average_daily'], 'currency' => $miniQuote['currency'], 'label' => $t('preview_day'), 'daily' => true],
        ['amount' => $miniQuote['final_total'], 'currency' => $miniQuote['currency'], 'label' => $t('days', ['count' => $miniQuote['total_days']])],
    ] : [
        ['amount' => $miniStatus === 'unavailable' ? null : ($miniExample['day']['average_daily'] ?? $vehicle['catalog_price_average'] ?? null), 'currency' => $miniExample['day']['currency'] ?? $vehicle['catalog_price_currency'] ?? 'THB', 'label' => $t('preview_day'), 'daily' => true],
        ['amount' => $miniStatus === 'unavailable' ? null : ($miniExample['month']['final_total'] ?? null), 'currency' => $miniExample['month']['currency'] ?? 'THB', 'label' => $t('preview_month')],
    ];
@endphp
<article class="source-mini-card mini-card-{{ $miniType }} mini-context-{{ $miniContext ?? 'catalog' }}" data-mini-vehicle-card="{{ $vehicle['id'] }}">
    <div class="mini-card-face">
        <a class="mini-card-visual" href="{{ $vehicle['url'] }}" aria-label="{{ $miniName }}">
            @if($miniType === 'scooter' && ($vehicle['abs'] ?? false))<span class="mini-card-abs">ABS</span>@endif
            @if($miniPhoto)
                <img @if($miniCover)class="website-cover website-cover-{{ $miniCover['kind'] }}" @endif src="{{ $miniPhoto['url'] }}"
                    @if($miniPhotoRetina && $miniPhoto['width'] < $miniPhotoRetina['width'])
                        srcset="{{ $miniPhoto['url'] }} {{ $miniPhoto['width'] }}w, {{ $miniPhotoRetina['url'] }} {{ $miniPhotoRetina['width'] }}w"
                        sizes="{{ $miniPhotoSizes }}"
                    @endif
                    alt="{{ $miniCover['alt'] ?? $miniPhoto['alt'] }}" width="{{ $miniPhoto['width'] ?? 400 }}" height="{{ $miniPhoto['height'] ?? 250 }}" loading="lazy">
            @else
                <span class="mini-card-photo-pending">{{ $t('photo_pending') }}</span>
            @endif
        </a>
        <div class="mini-card-copy">
            <div class="mini-card-heading"><h3 class="mini-card-title">{{ $miniName }}</h3><p class="mini-card-meta">@if($vehicle['year'] !== null)<strong>{{ $vehicle['year'] }}</strong>@endif @if($vehicle['color'] !== null)<span data-color="{{ strtolower($vehicle['color']) }}">{{ $vehicle['color'] }}</span>@endif</p></div>
            <div class="mini-card-rates">
                @foreach($miniRates as $rate)
                    @php
                        $isDaily = $rate['daily'] ?? false;
                        $wholeBaht = $isDaily && $rate['currency'] === 'THB';
                    @endphp
                    <p @if($isDaily)title="{{ $t('daily_average') }}"@endif>
                        <strong>@if($rate['amount'] !== null){{ $wholeBaht ? number_format((float) $rate['amount'], 0, '.', ',') : rtrim(rtrim(number_format((float) $rate['amount'], 2, '.', ','), '0'), '.') }} {{ $rate['currency'] === 'THB' ? '฿' : $rate['currency'] }}@else—@endif</strong>
                        <span @if($isDaily)aria-hidden="true"@endif>{{ $rate['label'] }}</span>
                        @if($isDaily)<span class="sr-only">{{ $t('daily_average') }}</span>@endif
                    </p>
                @endforeach
            </div>
            @if($miniStatus === 'not_checked' && !$miniQuote && (int) ($miniExample['day']['total_days'] ?? 0) > 0)<p class="mini-card-price-basis">{{ $t('preview_minimum', ['count' => $miniExample['day']['total_days']]) }}</p>@endif
            @if($miniType === 'car' && $vehicle['engine_cc'] !== null)<p class="mini-card-engine">{{ $vehicle['engine_cc'] }}cc</p>@endif
            <a class="button button-primary mini-card-cta" href="{{ $vehicle['url'] }}">{{ $t('details') }} <span aria-hidden="true">›</span><span class="sr-only">: {{ $miniName }}</span></a>
        </div>
    </div>
    @if($miniStatus !== 'not_checked')<p class="mini-card-state" data-availability="{{ $miniStatus }}">{{ $t($miniStatus === 'available' ? 'catalog_available' : 'catalog_unavailable') }}</p>@endif
</article>
