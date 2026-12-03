<div class="quote-result" data-quote-result aria-live="polite" aria-atomic="true">
    @if($quote)
        <p class="availability-state">{{ $t('available') }}</p>
        <dl class="quote-breakdown"><div><dt>{{ $t('period_total') }}</dt><dd class="quote-total">{{ number_format((float) $quote['final_total'], 0) }} {{ $quote['currency'] }}</dd></div><div><dt>{{ $t('daily_average') }}</dt><dd>{{ number_format((float) $quote['average_daily'], 0) }} {{ $quote['currency'] }}</dd></div><div><dt>{{ $t($locale === 'en' && (int) $quote['total_days'] === 1 ? 'days_one' : 'days', ['count' => $quote['total_days']]) }}</dt><dd></dd></div></dl>
        @if(!empty($quote['calculation']['blocks']))
            <dl class="quote-breakdown">
                @foreach($quote['calculation']['blocks'] as $index => $block)
                    <div data-quote-price-block="{{ $index }}"><dt>@if($quote['calculation']['total_override'] !== null){{ $t('pricing_automatic_basis') }} · @endif{{ $block['start_date'] }} – {{ $block['end_date'] }} · {{ $t($block['months'] === 1 ? 'pricing_month' : 'pricing_additional_days') }} · {{ $t($locale === 'en' && $block['days'] === 1 ? 'days_one' : 'days', ['count' => $block['days']]) }} · {{ $t('calendar_season_'.$block['season']) }}</dt><dd>{{ number_format($block['subtotal'], 0) }} {{ $quote['currency'] }}</dd></div>
                @endforeach
            </dl>
            @if($quote['calculation']['total_override'] !== null)
                <p class="field-help">{{ $t('pricing_total_override') }}: {{ number_format($quote['calculation']['total_override'], 0) }} {{ $quote['currency'] }}</p>
            @endif
        @endif
    @elseif($quoteError ?? null)
        <p class="field-error">{{ $quoteErrorMessage ?? $t(in_array($quoteError, ['unavailable', 'vehicle_unavailable'], true) ? 'unavailable' : 'quote_error') }}</p>
    @else
        <p class="muted">{{ $t('choose_dates') }}</p>
    @endif
</div>
<dl class="payment-conditions">
    @foreach(['prepayment', 'deposit'] as $paymentType)
        <div><dt>{{ $t($paymentType) }}</dt><dd data-payment="{{ $paymentType }}">{{ isset($quote['payments'][$paymentType]['amount']) ? number_format((float) $quote['payments'][$paymentType]['amount'], 0).' '.$quote['payments'][$paymentType]['currency'] : $t('confirm_with_team') }}</dd></div>
    @endforeach
</dl>
<p class="field-help">{{ $t('price_note') }}</p>
