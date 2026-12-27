@php
    $cancellation = $requestBooking['cancellation'];
    $cancelId = 'cancel-'.$requestBooking['reference'];
@endphp
@if($cancellation['can_cancel'])
    <p class="field-help">{{ $t('cancel_rule', ['days' => $cancellation['cutoff_days']]) }}</p>
    <details class="customer-cancel-confirm" data-cancellation-confirm data-cancel-confirmation>
        <summary class="button button-outline" data-cancel-booking>{{ $t('cancel_booking') }}</summary>
        <div class="customer-cancel-panel" data-cancellation-panel>
            <h3 id="{{ $cancelId }}">{{ $t('cancel_confirm_title') }}</h3>
            <p>{{ $t('cancel_confirm_body') }}</p>
            <p class="field-help">{{ $t('cancel_refund_support') }}</p>
            <form method="post" action="{{ $requestBooking['cancel_url'] }}">
                @csrf
                <input type="hidden" name="confirmation" value="1">
                <div class="field"><label for="{{ $cancelId }}-reason">{{ $t('cancel_reason') }}</label><textarea id="{{ $cancelId }}-reason" name="reason" maxlength="2000" rows="2"></textarea></div>
                <div class="customer-cancel-actions"><button type="button" class="button button-outline" data-cancellation-dismiss hidden>{{ $t('cancel_keep') }}</button><button type="submit" class="button button-primary" data-confirm-cancel>{{ $t('cancel_confirm_action') }}</button></div>
            </form>
        </div>
    </details>
@elseif($cancellation['requires_manager'])
    <p class="field-help">{{ $t($cancellation['unavailable_reason'] === 'pickup_time_missing' ? 'cancel_missing_time' : 'cancel_too_late', ['days' => $cancellation['cutoff_days']]) }}</p>
@elseif($cancellation['unavailable_reason'] === 'request_expired')
    <p class="field-help">{{ $t('cancel_expired') }}</p>
@endif
@if($cancellation['can_cancel'] || $cancellation['requires_manager'] || in_array($requestBooking['status'], ['active', 'completed', 'cancelled_by_client'], true))
    @if($requestBooking['status'] === 'cancelled_by_client')<p class="field-help">{{ $t('cancel_refund_support') }}</p>@endif
    @if($cancellation['support_url'])
        <a class="manual-contact" href="{{ $cancellation['support_url'] }}" rel="noopener noreferrer">{{ $t('cancel_support') }} · {{ $cancellation['manager_telegram'] }}</a>
    @else
        <p class="field-help">{{ $t('cancel_support_unset') }}</p>
    @endif
@endif
