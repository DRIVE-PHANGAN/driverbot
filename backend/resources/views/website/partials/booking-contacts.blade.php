@php
    $countries = $phoneCountries ?? app(\App\Domain\Customers\Services\PhoneNumberService::class)->countries($locale);
    $selectedCountryCode = old('phone_country', $phoneDefaultCountry ?? 'TH');
    $selectedCountry = collect($countries)->firstWhere('iso2', $selectedCountryCode);
    $preferredChannel = old('preferred_contact_channel', 'phone');
    $optionalContactsOpen = $preferredChannel !== 'phone' || $errors->has('preferred_contact_channel') || collect(['email', 'telegram_username', 'whatsapp'])->contains(fn ($field) => filled(old($field)) || $errors->has($field));
@endphp
<div class="booking-contacts" data-booking-contacts>
    <div class="field">
        <label for="renter-phone">{{ $t('contact_phone_required') }}</label>
        <p class="field-help" id="renter-phone-help">{{ $t('phone_input_help') }}</p>
        <div class="phone-entry">
            <div class="phone-country" data-phone-country>
                <input type="hidden" name="phone_country" value="{{ $selectedCountryCode }}" data-phone-country-value>
                <span id="renter-country-label" class="phone-country-label">{{ $t('phone_country_label') }}</span>
                <button type="button" class="phone-country-trigger" data-phone-country-trigger role="combobox" aria-haspopup="listbox" aria-expanded="false" aria-controls="renter-country-list" aria-labelledby="renter-country-label renter-country-name renter-country-selected" @error('phone_country') aria-invalid="true" aria-describedby="phone-country-error" @enderror>
                    <span id="renter-country-selected" data-phone-country-selected>{{ $selectedCountry ? $selectedCountry['iso2'].' '.$selectedCountry['dial_code'] : $t('phone_country_label') }}</span>
                    <span id="renter-country-name" class="sr-only" data-phone-country-name>{{ $selectedCountry['label'] ?? '' }}</span>
                    <span aria-hidden="true">⌄</span>
                </button>
                <div class="phone-country-panel" data-phone-country-panel hidden>
                    <label for="renter-country-search" class="phone-search-label">{{ $t('phone_country_search') }}</label>
                    <input type="search" id="renter-country-search" data-phone-country-search autocomplete="off" aria-controls="renter-country-list" aria-autocomplete="list" role="combobox" aria-expanded="true" placeholder="{{ $t('phone_country_search') }}">
                    <div id="renter-country-list" class="phone-country-list" data-phone-country-list role="listbox" aria-labelledby="renter-country-label">
                        @foreach($countries as $country)
                            <button type="button" id="renter-country-{{ $country['iso2'] }}" role="option" tabindex="-1" data-phone-country-option data-country="{{ $country['iso2'] }}" data-dial-code="{{ $country['dial_code'] }}" data-country-label="{{ $country['label'] }}" aria-selected="{{ $selectedCountryCode === $country['iso2'] ? 'true' : 'false' }}"><span>{{ $country['label'] }}</span><span class="phone-country-code">{{ $country['iso2'] }} {{ $country['dial_code'] }}</span></button>
                        @endforeach
                    </div>
                    <p class="field-help" data-phone-country-empty role="status" hidden>{{ $t('phone_country_empty') }}</p>
                </div>
            </div>
            <input id="renter-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" required maxlength="80" value="{{ old('phone') }}" aria-describedby="renter-phone-help phone-error" @error('phone') aria-invalid="true" @enderror>
        </div>
        @error('phone_country')<p id="phone-country-error" class="field-error">{{ $message }}</p>@enderror
        @error('phone')<p id="phone-error" class="field-error">{{ $message }}</p>@enderror
    </div>
    <details class="contact-optional-disclosure" data-disclosure data-optional-contacts @if($optionalContactsOpen) open @endif>
        <summary>{{ $t('contact_additional_heading') }}<span class="chevron" aria-hidden="true"></span></summary>
        <div class="contact-optional-fields">
        <p class="field-help">{{ $t('contact_additional_help') }}</p>
        <div class="field"><label for="renter-email">{{ $t('contact_email_optional') }}</label><input id="renter-email" name="email" type="email" autocomplete="email" maxlength="190" value="{{ old('email') }}" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>@error('email')<p id="email-error" class="field-error">{{ $message }}</p>@enderror</div>
        <div class="field"><label for="renter-telegram">{{ $t('contact_telegram_optional') }}</label><input id="renter-telegram" name="telegram_username" autocomplete="off" maxlength="33" value="{{ old('telegram_username') }}" aria-describedby="renter-telegram-help telegram-error" @error('telegram_username') aria-invalid="true" @enderror><p class="field-help" id="renter-telegram-help">{{ $t('contact_telegram_help') }}</p>@error('telegram_username')<p id="telegram-error" class="field-error">{{ $message }}</p>@enderror</div>
        <div class="field"><label for="renter-whatsapp">{{ $t('contact_whatsapp_optional') }}</label><input id="renter-whatsapp" name="whatsapp" type="tel" inputmode="tel" autocomplete="off" maxlength="80" value="{{ old('whatsapp') }}" aria-describedby="renter-whatsapp-help whatsapp-error" @error('whatsapp') aria-invalid="true" @enderror><p class="field-help" id="renter-whatsapp-help">{{ $t('contact_whatsapp_help') }}</p>@error('whatsapp')<p id="whatsapp-error" class="field-error">{{ $message }}</p>@enderror</div>
        </div>
    </details>
    <fieldset class="contact-preferred" aria-describedby="contact-preferred-help preferred-contact-error" @error('preferred_contact_channel') aria-invalid="true" @enderror>
        <legend>{{ $t('contact_preferred_label') }}</legend>
        <p class="field-help" id="contact-preferred-help">{{ $t('contact_preferred_help') }}</p>
        <div class="contact-channel-options">
            @foreach(['phone', 'email', 'telegram_username', 'whatsapp'] as $contactType)
                <label data-contact-option="{{ $contactType }}"><input type="radio" name="preferred_contact_channel" value="{{ $contactType }}" @checked($preferredChannel === $contactType)><span>{{ $t($contactType) }}</span></label>
            @endforeach
        </div>
        @error('preferred_contact_channel')<p id="preferred-contact-error" class="field-error">{{ $message }}</p>@enderror
    </fieldset>
    <p class="field-help">{{ $t('contact_not_verified') }}</p>
</div>
