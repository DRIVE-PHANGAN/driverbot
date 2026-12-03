<div class="contact-location-details {{ $locationClass }}" data-source-section="hours">
    @if(!empty($website['business']['address']))<p>{{ $website['business']['address'] }}</p>@endif
    <h3>{{ $p('contact.hours') }}</h3>
    <p>{{ $website['opening_hours'] ?? $p('contact.hours_unset') }}</p>
</div>
