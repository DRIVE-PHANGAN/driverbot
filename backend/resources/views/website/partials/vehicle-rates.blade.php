@php
    $example = $vehicle['pricePreview'] ?? null;
    $detailRates = $quote ? [
        ['value' => $quote['average_daily'], 'currency' => $quote['currency'], 'label' => $t('daily_average')],
        ['value' => $quote['final_total'], 'currency' => $quote['currency'], 'label' => $t('period_total')],
    ] : [
        ['value' => $example['day']['average_daily'] ?? null, 'currency' => $example['day']['currency'] ?? 'THB', 'label' => $t('preview_day')],
        ['value' => $example['month']['final_total'] ?? null, 'currency' => $example['month']['currency'] ?? 'THB', 'label' => $t('preview_month')],
    ];
@endphp
<div class="vehicle-source-rates" data-source-section="prices">
    @foreach($detailRates as $rate)<div><strong>@if($rate['value'] !== null){{ rtrim(rtrim(number_format((float) $rate['value'], 2, '.', ','), '0'), '.') }} {{ $rate['currency'] === 'THB' ? '฿' : $rate['currency'] }}@else—@endif</strong><span>{{ $rate['label'] }}</span></div>@endforeach
</div>
<p class="vehicle-rate-context">{{ $quote ? $t($locale === 'en' && (int) $quote['total_days'] === 1 ? 'days_one' : 'days', ['count' => $quote['total_days']]) : $t('preview_note') }}</p>
@if(!$quote && (int) ($example['day']['total_days'] ?? 0) > 0)<p class="vehicle-rate-context">{{ $t('preview_minimum', ['count' => $example['day']['total_days']]) }}</p>@endif
