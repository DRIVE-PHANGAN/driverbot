@php
    $minimumPickup = $website['earliest_pickup_date'] ?? now('Asia/Bangkok')->addDay()->format('Y-m-d');
    $minimumRentalDays = max(1, (int) ($dateMinimumDays ?? $vehicle['minimum_days'] ?? $website['minimum_rental_days'] ?? \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS));
    $minimumReturn = \Carbon\CarbonImmutable::parse($minimumPickup)->addDays($minimumRentalDays)->format('Y-m-d');
    $datePrefix = isset($dateId) ? $dateId.'-' : '';
@endphp
<div class="date-picker-wrapper" data-date-picker data-calendar-scope>
<div class="date-fields" data-date-fields data-minimum-rental-days="{{ $minimumRentalDays }}">
    <div class="field"><label for="{{ $datePrefix }}starts-on">{{ $t('starts_on') }}@if(!empty($dateStartNote))<span class="date-label-note">{{ $dateStartNote }}</span>@endif</label><input id="{{ $datePrefix }}starts-on" name="starts_on" type="date" min="{{ $minimumPickup }}" value="{{ old('starts_on', $dates['starts_on'] ?? $filters['starts_on'] ?? '') }}" data-start-date @if($datesRequired ?? false) required @endif aria-describedby="{{ $datePrefix }}date-help" data-invalid-message="{{ $t('date_invalid') }}" data-minimum-message="{{ $t('pickup_date_unavailable', ['date' => $minimumPickup]) }}"></div>
    <div class="field"><label for="{{ $datePrefix }}ends-on">{{ $t('ends_on') }}</label><input id="{{ $datePrefix }}ends-on" name="ends_on" type="date" min="{{ $minimumReturn }}" value="{{ old('ends_on', $dates['ends_on'] ?? $filters['ends_on'] ?? '') }}" data-end-date @if($datesRequired ?? false) required @endif aria-describedby="{{ $datePrefix }}date-help"></div>
</div>
<p class="field-help" id="{{ $datePrefix }}date-help">{{ $t('date_help') }}</p>
<p class="field-error" data-date-error role="status" aria-live="polite" hidden></p>
<dialog class="date-calendar-popover" id="{{ $datePrefix }}date-picker" data-date-popover role="dialog" aria-modal="true" aria-label="{{ $t('calendar') }}" hidden>
    <button class="button button-outline date-calendar-close" type="button" data-date-close aria-label="{{ $t('calendar_close') }}"><span aria-hidden="true">×</span></button>
    @include('website.partials.calendar', ['availabilityUrl' => $vehicle['availability_url'] ?? null, 'calendarId' => $datePrefix.'date-picker-calendar', 'calendarLabelledBy' => null, 'calendarShowHeading' => true, 'calendarTitleKey' => empty($vehicle['availability_url'] ?? null) ? 'calendar_rental_dates' : null, 'calendarHintKey' => empty($vehicle['availability_url'] ?? null) ? 'calendar_range_hint' : null])
</dialog>
</div>
