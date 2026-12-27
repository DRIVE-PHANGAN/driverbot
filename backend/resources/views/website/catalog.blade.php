@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $shortcutFilters = array_filter(\Illuminate\Support\Arr::except($filters, ['category_id', 'seats', 'page']), fn ($value) => $value !== null && $value !== '');
    $periodChecked = $availabilitySummary['checked'] ?? false;
    $periodFilters = array_filter(\Illuminate\Support\Arr::only($filters, ['starts_on', 'ends_on']), fn ($value) => $value !== null && $value !== '');
    $advancedFilters = array_filter(\Illuminate\Support\Arr::only($filters, ['brand', 'model', 'engine_cc', 'year', 'color', 'abs', 'seats', 'transmission', 'q', 'price_min', 'price_max']), fn ($value) => $value !== null && $value !== '');
    $advancedCount = count($advancedFilters);
    $catalogMinimumDays = max(1, (int) ($priceFilter['minimum_days'] ?? \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS));
    $catalogFilterUrl = function (array $values, int $minimumDays = \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS) use ($navigation, $catalog) {
        $values = \Illuminate\Support\Arr::except($values, ['page']);
        if (empty($values['starts_on']) || empty($values['ends_on']) || \Carbon\CarbonImmutable::parse($values['starts_on'])->diffInDays(\Carbon\CarbonImmutable::parse($values['ends_on'])) < $minimumDays) {
            $values = \Illuminate\Support\Arr::except($values, ['price_min', 'price_max']);
        }
        return $navigation[$catalog].($values ? '?'.http_build_query($values) : '');
    };
@endphp
@section('source-page', $catalog)
@if(empty($cms_page) || ($cms_page['blocks'][0]['type'] ?? null) === 'hero')
@section('source-header-overlay', 'yes')
@endif
@section('content')
@if(!empty($cms_page))
    @include('website.partials.cms-blocks', ['catalogContext' => true])
@else
<section class="catalog-hero catalog-hero-{{ $catalog }}">
    <picture class="catalog-picture"><img src="/website/images/original-{{ $catalog }}-hero.webp" alt="" width="1920" height="777" fetchpriority="high"></picture>
    <div class="container catalog-hero-content"><p class="eyebrow">{{ $t('nav_'.$catalog) }} · Koh Phangan</p><h1>{{ $t($catalog.'_title') }}<span>{{ $t($catalog.'_accent') }}</span></h1><p>{{ $t($catalog === 'scooters' ? 'catalog_scooters_body' : 'catalog_body') }}</p>
        @include('website.partials.catalog-categories')
    </div>
</section>
@endif
<section class="container catalog-content catalog-{{ $catalog }}" aria-labelledby="catalog-heading">
    <div class="catalog-mobile-filter-row">
    {{-- Dates come first on phones too: the shell stays open; only "More filters" collapses. --}}
    <details class="catalog-mobile-filter-shell" data-disclosure open>
        <summary class="catalog-mobile-filter-trigger">{{ __('website_pages.catalog.mobile_filters', [], $locale) }}@if($advancedCount)<span class="filter-count">{{ $advancedCount }}</span>@endif</summary>
        <div class="catalog-mobile-filter-content">
    <form class="filter-panel catalog-search-panel" action="{{ $navigation[$catalog] }}" method="get" data-filter-form>
        {{-- Dates sit in their own card, styled like the home page "When do you need a ride?" card. --}}
        <div class="catalog-dates-card">
        <div class="catalog-search-heading catalog-dates-heading"><h2>{{ __('website_v2.dates_title', [], $locale) }}</h2></div>
        <div class="filter-date-row"><div id="catalog-dates">@include('website.partials.dates', ['dateMinimumDays' => $catalogMinimumDays, 'dateStartNote' => $catalogMinimumDays === 1 ? $t('catalog_minimum_booking_one') : $t('catalog_minimum_booking', ['count' => $catalogMinimumDays])])</div><button class="button button-primary" type="submit">{{ $t('check_catalog') }}</button></div>
        <p class="catalog-pending-notice" data-catalog-pending role="status" hidden>{{ $t('catalog_pending_changes') }}</p>
        <div class="catalog-filter-toolbar">
            <label class="availability-toggle"><input type="hidden" name="only_available" value="0"><input type="checkbox" name="only_available" value="1" @checked(!isset($filters['only_available']) || !empty($filters['only_available']))><span>{{ $t('only_available') }}</span></label>
            <a class="reset-link" href="{{ $navigation[$catalog] }}{{ $periodFilters ? '?'.http_build_query($periodFilters) : '' }}">{{ $t('reset') }}</a>
        </div>
        </div>
        @if(!empty($filters['category_id']))<input type="hidden" name="category_id" value="{{ $filters['category_id'] }}">@endif
        @if($advancedCount)
            <p class="catalog-active-filters" data-active-filters><strong>{{ $t('active_filters') }}</strong>
                @foreach($advancedFilters as $filterName => $filterValue)
                    <span>{{ $t(['q' => 'search', 'price_min' => 'price_filter_min', 'price_max' => 'price_filter_max'][$filterName] ?? $filterName) }}: {{ $filterName === 'abs' ? $t($filterValue ? 'yes' : 'no') : ($filterName === 'transmission' ? $t($filterValue) : $filterValue) }}</span>
                @endforeach
            </p>
        @endif
        <details class="catalog-advanced" data-catalog-advanced data-disclosure open>
            <summary>{{ $t('more_filters') }}@if($advancedCount)<span class="filter-count">{{ $advancedCount }}</span>@endif<span class="chevron" aria-hidden="true"></span></summary>
            <div class="catalog-advanced-content">
                <fieldset class="filter-fields"><legend class="sr-only">{{ $t('filters') }}</legend>
                    {{-- Seats and transmission mean nothing for scooters: only cars get them. --}}
                    @foreach ($catalog === 'scooters' ? ['brand', 'model', 'engine_cc', 'year', 'color', 'abs'] : ['brand', 'model', 'engine_cc', 'year', 'color', 'abs', 'seats', 'transmission'] as $name)
                        @php
                            $values = $filterOptions[$name] ?? [];
                        @endphp
                        @if(count($values))
                            @php
                                $selectOptions = [['value' => '', 'label' => $t(in_array($name, ['brand', 'model', 'color'], true) ? 'filter_all_'.$name : 'all')]];
                                foreach ($values as $option) {
                                    $raw = is_array($option) ? ($option['value'] ?? '') : $option;
                                    $selectOptions[] = ['value' => (string) $raw, 'label' => $name === 'abs' ? $t($raw ? 'yes' : 'no') : ($name === 'transmission' ? $t($raw) : (string) $raw)];
                                }
                            @endphp
                            @include('website.partials.select', ['name' => $name, 'label' => $t($name), 'value' => $filters[$name] ?? '', 'options' => $selectOptions, 'filterIcon' => in_array($name, ['brand', 'model', 'engine_cc', 'year', 'color', 'abs'], true) ? '/website/icons/filter-'.$name.'.png' : null])
                        @endif
                    @endforeach
                    <div class="field search-field"><label for="catalog-search">{{ $t('search') }}</label><input id="catalog-search" name="q" type="search" value="{{ $filters['q'] ?? '' }}" placeholder="{{ $t('search_hint') }}"></div>
                </fieldset>
                @include('website.partials.price-filter')
                <button class="button button-outline" type="submit">{{ $t('apply_filters') }}</button>
            </div>
        </details>
    </form>
        </div>
    </details>
    <a class="button button-outline catalog-mobile-reset" href="{{ $navigation[$catalog] }}{{ $periodFilters ? '?'.http_build_query($periodFilters) : '' }}">{{ __('website_pages.catalog.mobile_reset', [], $locale) }}</a>
    </div>
    @include('website.partials.errors')
    @if(!empty($cms_page))
    <nav class="catalog-shortcuts" aria-label="{{ $t('filters') }}">
        @if($catalog === 'scooters')
            @php($engineFilters = \Illuminate\Support\Arr::except($shortcutFilters, ['engine_cc']))
            <a class="button button-outline" href="{{ $navigation[$catalog] }}{{ $engineFilters ? '?'.http_build_query($engineFilters) : '' }}" @if(empty($filters['engine_cc']) && empty($filters['category_id'])) aria-current="true" @endif>{{ $t('all_scooters') }}</a>
            @if(count($categoryOptions ?? []) > 1)
                @foreach($categoryOptions as $categoryOption)
                    <a class="button button-outline" href="{{ $catalogFilterUrl([...$shortcutFilters, 'category_id' => $categoryOption['id']], $categoryOption['minimum_days'] ?? \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS) }}" @if(($filters['category_id'] ?? null) == $categoryOption['id']) aria-current="true" @endif>{{ $categoryOption['name'] }}</a>
                @endforeach
            @endif
            @foreach($filterOptions['engine_cc'] ?? [] as $engine)
                <a class="button button-outline" href="{{ $navigation[$catalog] }}?{{ http_build_query([...$engineFilters, 'engine_cc' => $engine]) }}" @if(($filters['engine_cc'] ?? null) == $engine) aria-current="true" @endif>{{ $engine }} cc</a>
            @endforeach
        @else
        <a class="button button-outline" href="{{ $navigation[$catalog] }}{{ $shortcutFilters ? '?'.http_build_query($shortcutFilters) : '' }}" @if(empty($filters['seats']) && empty($filters['category_id'])) aria-current="true" @endif>{{ $t('all') }} · {{ $t('nav_'.$catalog) }}</a>
        @if(count($categoryOptions ?? []) > 1)
            @foreach($categoryOptions as $categoryOption)
                <a class="button button-outline" href="{{ $catalogFilterUrl([...$shortcutFilters, 'category_id' => $categoryOption['id']], $categoryOption['minimum_days'] ?? \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS) }}" @if(($filters['category_id'] ?? null) == $categoryOption['id']) aria-current="true" @endif>{{ $categoryOption['name'] }}</a>
            @endforeach
        @endif
        @if($catalog === 'cars' && in_array(7, $filterOptions['seats'] ?? [], false))
            <a class="button button-outline" href="{{ $navigation[$catalog] }}?{{ http_build_query([...$shortcutFilters, 'seats' => 7]) }}" @if(($filters['seats'] ?? null) == 7) aria-current="true" @endif>{{ $t('seven_seats') }}</a>
        @endif
        @endif
    </nav>
    @endif
    <div class="section-heading catalog-source-results-heading {{ !$periodChecked && !$advancedCount ? 'catalog-results-unchecked' : '' }}"><div><h2 id="catalog-heading"><span class="catalog-original-heading sr-only">{{ $t('nav_'.$catalog) }}</span>@if($catalog === 'cars')<span class="catalog-mobile-car-heading"><small>{{ __('website_pages.catalog.car_kicker', [], $locale) }}</small><span>{{ __('website_pages.catalog.car_title', [], $locale) }}</span></span>@endif</h2></div><p class="muted">{{ $t($locale === 'en' && $vehicles->total() === 1 ? 'results_one' : 'results', ['count' => $vehicles->total()]) }}</p></div>
    <div class="catalog-results-summary {{ !$periodChecked && !$advancedCount ? 'catalog-results-unchecked' : '' }} {{ $periodChecked ? '' : 'catalog-results-summary-empty' }}">
        @if($periodChecked)
            <p><strong>{{ \Carbon\CarbonImmutable::parse($filters['starts_on'], 'Asia/Bangkok')->locale($locale)->isoFormat('D MMM YYYY') }} / {{ \Carbon\CarbonImmutable::parse($filters['ends_on'], 'Asia/Bangkok')->locale($locale)->isoFormat('D MMM YYYY') }}</strong><span>{{ $t('availability_counts', ['available' => $availabilitySummary['available'], 'total' => $availabilitySummary['total']]) }}</span></p>
            <a class="reset-link" href="{{ $navigation[$catalog] }}{{ ($withoutDates = array_filter(\Illuminate\Support\Arr::except($filters, ['starts_on', 'ends_on', 'only_available', 'page', 'price_min', 'price_max']), fn ($v) => $v !== null && $v !== '')) ? '?'.http_build_query($withoutDates) : '' }}">{{ $t('clear_dates') }}</a>
        @else
            {{-- The dates card right above already asks for dates: no visible repeat here. --}}
            <p class="sr-only">{{ $t('catalog_unchecked') }}</p>
        @endif
    </div>
    @php($catalogGroups = $vehicles->isEmpty() ? collect() : ($catalog === 'scooters' ? $vehicles->getCollection()->groupBy(fn ($item) => $item['category'] ?? '') : collect(['' => $vehicles->getCollection()])))
    @forelse($catalogGroups as $categoryName => $categoryVehicles)
        <section class="catalog-vehicle-group" @if($categoryName !== '') aria-label="{{ $categoryName }}" @endif>
            @if($categoryName !== '')
                <div class="catalog-group-heading"><p class="catalog-group-kicker">{{ $t('nav_scooters') }}</p><h3>{{ $categoryName }}</h3></div>
            @endif
            <div class="catalog-desktop-grid"><div class="vehicle-grid vehicle-grid-{{ $catalog }}">@foreach ($categoryVehicles as $vehicle)@include('website.partials.card')@endforeach</div></div>
            <div class="catalog-mobile-grid catalog-mobile-grid-{{ $catalog }}">@foreach ($categoryVehicles as $vehicle)@include('website.partials.mini-card', ['miniContext' => 'catalog'])@endforeach</div>
        </section>
    @empty
        <div class="empty-state"><h3>{{ $t('empty_title') }}</h3><p>{{ $t('empty_body') }}</p><a class="button button-outline" href="{{ $navigation[$catalog] }}">{{ $t('reset') }}</a></div>
    @endforelse
    @if($vehicles->hasPages())<nav class="pagination" aria-label="Pages">@if($vehicles->previousPageUrl())<a class="button button-outline" href="{{ $vehicles->previousPageUrl() }}" rel="prev">{{ $vehicles->currentPage() - 1 }}</a>@endif<span aria-current="page">{{ $vehicles->currentPage() }} / {{ $vehicles->lastPage() }}</span>@if($vehicles->nextPageUrl())<a class="button button-outline" href="{{ $vehicles->nextPageUrl() }}" rel="next">{{ $vehicles->currentPage() + 1 }}</a>@endif</nav>@endif
</section>
@include('website.partials.client-messages')
@endsection
