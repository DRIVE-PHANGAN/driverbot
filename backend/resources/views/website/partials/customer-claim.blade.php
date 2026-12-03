@if(($booking['can_claim'] ?? false) === true && !empty($booking['claim_url']))
    @php $a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale); @endphp
    <section class="notice-panel customer-claim-panel"><h2>{{ $a('claim_heading') }}</h2><p>{{ $a('claim_help') }}</p><form method="post" action="{{ $booking['claim_url'] }}">@csrf<button class="button button-outline" type="submit">{{ $a('claim_request') }}</button></form></section>
@endif
