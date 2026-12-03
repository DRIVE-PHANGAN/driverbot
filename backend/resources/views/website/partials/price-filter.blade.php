@php
    $priceState = $priceFilter ?? ['enabled' => false, 'active' => false, 'currency' => 'THB', 'range_min' => null, 'range_max' => null];
    $priceEnabled = (bool) $priceState['enabled'];
    $rangeMin = $priceState['range_min'];
    $rangeMax = $priceState['range_max'];
    $hasPriceRange = $rangeMin !== null && $rangeMax !== null;
    $priceBounds = ['min' => $filters['price_min'] ?? '', 'max' => $filters['price_max'] ?? ''];
    $priceCents = fn ($value) => \App\Domain\Website\PublicCatalogPriceFilter::cents((string) $value);
    if ($hasPriceRange) {
        $domainValues = [$priceCents($rangeMin), $priceCents($rangeMax)];
        foreach ($priceBounds as $bound) { if ($bound !== '') { $domainValues[] = $priceCents($bound); } }
        $domainMin = min($domainValues);
        $domainMax = max($domainValues);
    }
    $priceDisplay = fn ($value) => number_format((float) $value, 2, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : ' ');
@endphp
<fieldset class="price-filter" data-price-filter data-enabled="{{ $priceEnabled ? 'true' : 'false' }}" data-range-min="{{ $rangeMin ?? '' }}" data-range-max="{{ $rangeMax ?? '' }}" data-starts-on="{{ $filters['starts_on'] ?? '' }}" data-ends-on="{{ $filters['ends_on'] ?? '' }}" data-currency="{{ $priceState['currency'] }}" data-invalid-message="{{ $t('price_filter_invalid') }}" data-choose-message="{{ $t('price_filter_choose_dates') }}" data-refresh-message="{{ $t('price_filter_refresh') }}" data-empty-message="{{ $t('price_filter_empty') }}">
    <legend>{{ $t('daily_average') }} · {{ $priceState['currency'] }}</legend>
    <div class="price-slider-track @unless($hasPriceRange) is-empty @endunless" data-price-track>
        <span class="price-slider-rail" aria-hidden="true"></span><span class="price-slider-fill" aria-hidden="true"></span>
        @if($hasPriceRange)
            @foreach(['min', 'max'] as $side)
                <input type="range" data-price-thumb="{{ $side }}" min="{{ $domainMin }}" max="{{ $domainMax }}" step="1" value="{{ $priceBounds[$side] !== '' ? $priceCents($priceBounds[$side]) : ($side === 'min' ? $domainMin : $domainMax) }}" aria-label="{{ $t('price_filter_'.$side) }}" aria-describedby="price-filter-range" @disabled(!$priceEnabled)>
            @endforeach
        @endif
    </div>
    <div class="price-filter-amounts">
        @foreach(['min', 'max'] as $side)
            <label class="sr-only" for="price-{{ $side }}">{{ $t('price_filter_'.$side) }}</label>
            <input id="price-{{ $side }}" data-price-amount="{{ $side }}" name="price_{{ $side }}" type="number" inputmode="decimal" min="0" max="999999999.99" step="0.01" value="{{ $priceBounds[$side] }}" placeholder="{{ $hasPriceRange ? ($side === 'min' ? $rangeMin : $rangeMax) : '—' }}" aria-describedby="price-filter-message price-filter-range" @disabled(!$priceEnabled || !$hasPriceRange)>
            @if($side === 'min')<span aria-hidden="true">–</span>@endif
            <input type="hidden" data-price-submit="{{ $side }}" value="{{ $priceBounds[$side] }}" @if($priceEnabled && !$hasPriceRange && $priceBounds[$side] !== '') name="price_{{ $side }}" @else disabled @endif>
        @endforeach
    </div>
    <p class="price-filter-message" id="price-filter-message" data-price-message role="status">{{ !$priceEnabled ? $t('price_filter_choose_dates') : (!$hasPriceRange ? $t('price_filter_empty') : '') }}</p>
    <span class="sr-only" id="price-filter-range" data-price-data-range>@if($hasPriceRange){{ $t('price_filter_range', ['min' => $priceDisplay($rangeMin), 'max' => $priceDisplay($rangeMax), 'currency' => $priceState['currency']]) }}@endif</span>
</fieldset>
