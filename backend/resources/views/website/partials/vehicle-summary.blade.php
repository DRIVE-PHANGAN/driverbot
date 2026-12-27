<section class="vehicle-information {{ ($sourceDetail ?? false) ? 'vehicle-source-specs' : '' }}" @if($sourceDetail ?? false) data-source-section="specs" @endif>@if($sourceDetail ?? false)<p class="information-eyebrow vehicle-specs-kicker">{{ $p('detail.specs_kicker') }}</p>@endif<h2>{{ ($sourceDetail ?? false) ? $p('detail.specs_title') : $t('vehicle_details') }}</h2>
    @if(!empty($vehicle['presentation']['summary']))
        <p class="vehicle-description website-summary">{{ $vehicle['presentation']['summary'] }}</p>
    @elseif($vehicle['description'])
        <p class="vehicle-description">{{ $vehicle['description'] }}</p>
    @endif
    @include('website.partials.vehicle-spec-grid', ['specGridClass' => ($sourceDetail ?? false) ? 'vehicle-summary-spec-grid' : ''])
    @if($vehicle['minimum_days'])<p class="field-help">{{ $t($locale === 'en' && (int) $vehicle['minimum_days'] === 1 ? 'minimum_days_one' : 'minimum_days', ['count' => $vehicle['minimum_days']]) }}</p>@endif
</section>
