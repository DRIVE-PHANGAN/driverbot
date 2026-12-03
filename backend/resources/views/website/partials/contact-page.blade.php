@php
    $p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale);
    $inquiry = $contactForm['fields'] ?? [];
    $contactMapUrl = !empty($website['contacts']['maps']) ? $website['contacts']['maps'] : ($website['review_source_url'] ?? null);
    $contactChannels = [
        'whatsapp' => $website['contacts']['whatsapp'] ?? null,
        'telegram' => $website['support']['support_url'] ?? null,
        'phone' => !empty($website['business']['telephone']) ? 'tel:'.preg_replace('/[^+0-9]/', '', $website['business']['telephone']) : null,
    ];
    $contactChannels = array_filter($contactChannels) ?: $contactChannels;
@endphp
<div class="information-page contact-page">
    @include('website.partials.information-hero', ['heroKey' => 'contact', 'sourceNode' => '193:4387'])
    @if(!empty($policyContent))<div class="information-container contact-configured-copy"><p>{{ $policyContent }}</p></div>@endif
    <div class="information-container information-section contact-page-columns">
        <section aria-labelledby="contact-channels-title" data-source-section="channels" data-source-node="193:4330">
            <p class="information-eyebrow">{{ $p('contact.channels_kicker') }}</p><h2 id="contact-channels-title">{{ $p('contact.channels_title') }}</h2>
            <div class="contact-channel-list">
                @foreach($contactChannels as $channel => $url)
                    @if($url)<a class="contact-channel" href="{{ $url }}" rel="noopener noreferrer" data-contact-channel="{{ $channel }}">@else<div class="contact-channel contact-channel-unset">@endif
                        <span class="contact-channel-icon" aria-hidden="true"><img src="/website/icons/contact-{{ $channel }}.svg" width="28" height="28" alt=""></span>
                        <div><h3>{{ $t($channel) }}</h3><p>{{ $channel === 'phone' && $url ? $website['business']['telephone'] : ($url ? $p('contact.open_channel') : $p('contact.not_configured')) }}</p></div>
                        @if($url)<span aria-hidden="true">›</span>@endif
                    @if($url)</a>@else</div>@endif
                @endforeach
            </div>
            @include('website.partials.contact-location', ['locationClass' => 'contact-location-desktop'])
        </section>
        <section class="contact-request-panel" aria-labelledby="contact-request-title" data-source-section="request" data-source-node="193:4354">
            <p class="information-eyebrow">{{ $p('contact.request_kicker') }}</p><h2 id="contact-request-title">{{ $p('contact.request_title') }}</h2>
            <p class="contact-request-intro">{{ $p('contact.request_intro') }}</p>
            @include('website.partials.errors')
            <form method="post" action="{{ $contactForm['action'] }}" data-contact-prepare>
                @csrf
                <div class="field"><label for="contact-name">{{ $p('contact.name') }}</label><input id="contact-name" name="name" autocomplete="name" maxlength="120" required value="{{ old('name', $inquiry['name'] ?? '') }}" @if($errors->has('name')) aria-invalid="true" aria-describedby="contact-name-error" @endif>@error('name')<p class="field-error" id="contact-name-error">{{ $message }}</p>@enderror</div>
                <fieldset class="contact-inquiry-dates"><legend>{{ $p('contact.dates') }}</legend>
                    <div class="contact-date-fields">
                        @foreach(['starts_on', 'ends_on'] as $dateField)
                            <div class="field"><label for="contact-{{ $dateField }}">{{ $t($dateField) }}</label><input id="contact-{{ $dateField }}" name="{{ $dateField }}" maxlength="10" pattern="[0-9]{4}-[0-9]{2}-[0-9]{2}" placeholder="YYYY-MM-DD" value="{{ old($dateField, $inquiry[$dateField] ?? '') }}" aria-describedby="contact-date-format{{ $errors->has($dateField) ? ' contact-'.$dateField.'-error' : '' }}" @if($errors->has($dateField)) aria-invalid="true" @endif>@error($dateField)<p class="field-error" id="contact-{{ $dateField }}-error">{{ $message }}</p>@enderror</div>
                        @endforeach
                    </div>
                    <p class="field-help" id="contact-date-format">{{ $p('contact.date_format') }}</p>
                </fieldset>
                <div class="field"><label for="contact-message">{{ $p('contact.message') }}</label><textarea id="contact-message" name="message" rows="3" maxlength="2000" required @if($errors->has('message')) aria-invalid="true" aria-describedby="contact-message-error" @endif>{{ old('message', $inquiry['message'] ?? '') }}</textarea>@error('message')<p class="field-error" id="contact-message-error">{{ $message }}</p>@enderror</div>
                <button class="button button-primary" type="submit">{{ $p('contact.prepare') }}</button>
            </form>
            @include('website.partials.contact-draft')
        </section>
    </div>
    <section class="information-container information-section" aria-labelledby="contact-map-title" data-source-section="map" data-source-node="193:4365">
        <p class="information-eyebrow">{{ $p('contact.map_kicker') }}</p><h2 id="contact-map-title">{{ $p('contact.map_title') }}</h2>
        <div class="contact-map-panel">
            @if(!empty($website['business']['address']))<p>{{ $website['business']['address'] }}</p>@else<p>{{ $p('contact.map_unset') }}</p>@endif
            @if($contactMapUrl)<a class="button button-outline" href="{{ $contactMapUrl }}" rel="noopener noreferrer" data-contact-channel="maps">{{ $p('contact.map_open') }} <span aria-hidden="true">↗</span></a>@endif
        </div>
        @include('website.partials.contact-location', ['locationClass' => 'contact-location-mobile'])
    </section>
    @include('website.partials.information-cta')
</div>
