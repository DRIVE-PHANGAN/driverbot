<div class="catalog-category-group">
<h2 class="catalog-category-heading" id="catalog-categories-heading">{{ $t('categories') }}:</h2>
<nav class="catalog-hero-categories" aria-labelledby="catalog-categories-heading">
    <a class="button button-outline" href="{{ $navigation[$catalog] }}{{ ($allFilters = array_filter(\Illuminate\Support\Arr::except($shortcutFilters, ['engine_cc']), fn ($value) => $value !== null && $value !== '')) ? '?'.http_build_query($allFilters) : '' }}" @if(empty($filters['category_id']) && empty($filters['engine_cc']) && empty($filters['seats'])) aria-current="true" @endif>{{ $catalog === 'scooters' ? $t('all_scooters') : $t('all').' · '.$t('nav_cars') }}<span aria-hidden="true"> ›</span></a>
    @foreach($categoryOptions ?? [] as $categoryOption)
        <a class="button button-outline" href="{{ $catalogFilterUrl([...$shortcutFilters, 'category_id' => $categoryOption['id']], $categoryOption['minimum_days'] ?? \App\Domain\Bookings\Services\CustomerRentalPolicy::DEFAULT_MINIMUM_DAYS) }}" @if(($filters['category_id'] ?? null) == $categoryOption['id']) aria-current="true" @endif>{{ $categoryOption['name'] }}<span aria-hidden="true"> ›</span></a>
    @endforeach
    @if($catalog === 'cars' && in_array(7, $filterOptions['seats'] ?? [], false))
        <a class="button button-outline" href="{{ $navigation[$catalog] }}?{{ http_build_query([...$shortcutFilters, 'seats' => 7]) }}" @if(($filters['seats'] ?? null) == 7) aria-current="true" @endif>{{ $t('seven_seats') }}<span aria-hidden="true"> ›</span></a>
    @endif
</nav>
</div>
