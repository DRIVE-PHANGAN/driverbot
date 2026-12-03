@if(!empty($website['customer_auth']['enabled']))
    @php
        $a = fn ($key, $replace = []) => __('customer_auth.'.$key, $replace, $locale);
        $acceptingRequests = ($website['accepting_requests'] ?? false) === true;
    @endphp
    <p class="field-help customer-access-note">
        @if(!empty($website['customer_auth']['authenticated']))
            {{ $a($acceptingRequests ? 'booking_account_linked' : 'booking_account_available') }} <a href="{{ $website['customer_auth']['account_url'] }}">{{ $a('nav_account') }}</a>
        @else
            {{ $a($acceptingRequests ? 'booking_guest_allowed' : 'booking_guest_browse') }} <a href="{{ $website['customer_auth']['login_url'] }}">{{ $a('nav_login') }}</a>
        @endif
    </p>
@endif
