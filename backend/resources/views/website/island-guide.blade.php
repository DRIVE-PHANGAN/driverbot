@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale);
    $spots = [
        ['name' => 'Haad Rin', 'category' => 'beaches', 'image' => '/website/images/island-guide/haad-rin-1280.webp', 'image_small' => '/website/images/island-guide/haad-rin-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Hat_Rin_from_above.jpg', 'author' => 'zhaffsky / S Z', 'license' => 'CC BY-SA 2.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/2.0/', 'width' => 1280, 'height' => 960, 'small_width' => 640],
        ['name' => 'Thong Nai Pan', 'category' => 'beaches', 'image' => '/website/images/island-guide/thong-nai-pan-1280.webp', 'image_small' => '/website/images/island-guide/thong-nai-pan-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Thong_Nai_Pan_beach_Ko_Phangan.jpg', 'author' => 'kallerna', 'license' => 'CC BY-SA 4.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'width' => 1280, 'height' => 960, 'small_width' => 640],
        ['name' => 'Bottle Beach', 'category' => 'beaches', 'image' => '/website/images/island-guide/bottle-beach-1280.webp', 'image_small' => '/website/images/island-guide/bottle-beach-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Koh_Phangan,_Bottle_Beach_(6217794395).jpg', 'author' => 'Fabio Achilli', 'license' => 'CC BY 2.0', 'license_url' => 'https://creativecommons.org/licenses/by/2.0/', 'width' => 1280, 'height' => 697, 'small_width' => 640],
        ['name' => 'Phaeng Waterfall', 'category' => 'nature', 'image' => '/website/images/island-guide/phaeng-waterfall-1280.webp', 'image_small' => '/website/images/island-guide/phaeng-waterfall-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Phaeng_Waterfall_3.jpg', 'author' => 'Christophe95', 'license' => 'CC BY-SA 4.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'width' => 1280, 'height' => 960, 'small_width' => 640],
        ['name' => 'Wat Phu Khao Noi', 'category' => 'viewpoints', 'image' => '/website/images/island-guide/wat-phu-khao-noi-1280.webp', 'image_small' => '/website/images/island-guide/wat-phu-khao-noi-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Koh_Phangan,_Thailand-WatPhuKhaoNai_(3).JPG', 'author' => 'Леонид Каратасков', 'license' => 'CC BY-SA 3.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/3.0/', 'width' => 1280, 'height' => 960, 'small_width' => 640],
        ['name' => 'Thong Sala Night Market', 'category' => 'food', 'image' => '/website/images/island-guide/thong-sala-market-1280.webp', 'image_small' => '/website/images/island-guide/thong-sala-market-640.webp', 'source' => 'https://commons.wikimedia.org/wiki/File:Thongsala_-_Food_market_-_panoramio.jpg', 'author' => 'lanjan', 'license' => 'CC BY-SA 3.0', 'license_url' => 'https://creativecommons.org/licenses/by-sa/3.0/', 'width' => 800, 'height' => 600, 'small_width' => 640],
    ];
    $placeUrl = fn ($name) => 'https://www.google.com/maps/search/?'.http_build_query(['api' => 1, 'query' => $name.', Koh Phangan']);
    $routes = [['Haad Rin', 'Thong Sala'], ['Phaeng Waterfall', 'Thong Nai Pan']];
@endphp
@section('source-page', 'island-guide')
@if(empty($cms_page) || ($cms_page['blocks'][0]['type'] ?? null) === 'hero')
@section('source-header-overlay', 'yes')
@endif
@section('no-contact', '1')
@section('content')
@if(!empty($cms_page))
    @include('website.partials.cms-blocks')
@else
<div class="information-page guide-page">
    <section class="catalog-hero guide-hero" aria-labelledby="guide-title" data-source-section="hero" data-source-node="206:4717">
        <picture class="catalog-picture"><img src="/website/images/original-island-hero-optimized.webp" width="1440" height="580" alt="" fetchpriority="high"></picture>
        <div class="container catalog-hero-content"><p class="eyebrow">{{ $p('guide.hero_kicker') }}</p><h1 id="guide-title">{{ $p('guide.hero_title') }}<span>{{ $p('guide.hero_accent') }}</span></h1><p>{{ $p('guide.hero_body') }}</p>
            <div class="catalog-category-group" data-source-section="categories"><p class="catalog-category-heading">{{ $t('categories') }}:</p><nav class="catalog-hero-categories" aria-label="{{ $t('categories') }}"><a class="button button-outline" href="{{ $navigation['scooters'] }}">{{ $t('all_scooters') }} <span aria-hidden="true">›</span></a>@foreach($guideCategories ?? [] as $category)<a class="button button-outline" href="{{ $category['url'] }}">{{ $category['name'] }} <span aria-hidden="true">›</span></a>@endforeach</nav></div>
        </div>
    </section>
    <section class="information-container information-section" aria-labelledby="guide-spots-title" data-source-section="spots" data-source-node="193:4422" data-guide>
        <div class="guide-filters" role="group" aria-label="{{ $p('guide.filter_label') }}" data-guide-controls hidden>
            @foreach(['all', 'beaches', 'nature', 'food', 'viewpoints'] as $category)
                <button class="button button-outline" type="button" data-guide-filter="{{ $category }}" aria-pressed="{{ $category === 'all' ? 'true' : 'false' }}">{{ $p('guide.'.$category) }}</button>
            @endforeach
        </div>
        <p class="information-eyebrow">{{ $p('guide.spots_kicker') }}</p><h2 id="guide-spots-title">{{ $p('guide.spots_title') }}</h2>
        <p class="guide-filter-count" role="status" aria-live="polite" data-guide-count data-count-label="{{ $p('guide.place_count', ['count' => ':count']) }}">{{ $p('guide.place_count', ['count' => count($spots)]) }}</p>
        <div class="guide-spots">
            @foreach($spots as $spot)
                <article class="guide-spot" data-guide-spot data-category="{{ $spot['category'] }}">
                    <div class="guide-spot-visual"><img src="{{ $spot['image'] }}" srcset="{{ $spot['image_small'] }} {{ $spot['small_width'] }}w, {{ $spot['image'] }} {{ $spot['width'] }}w" sizes="(max-width: 720px) calc(100vw - 32px), (max-width: 1050px) 50vw, 400px" width="{{ $spot['width'] }}" height="{{ $spot['height'] }}" alt="{{ $spot['name'] }}" loading="lazy" decoding="async"></div>
                    <div class="guide-spot-copy"><p class="guide-category">{{ $p('guide.'.$spot['category']) }}</p><h3>{{ $spot['name'] }}</h3><a href="{{ $placeUrl($spot['name']) }}" rel="noopener noreferrer">{{ $p('guide.view_place') }} <span aria-hidden="true">↗</span><span class="sr-only">: {{ $spot['name'] }}</span></a></div>
                </article>
            @endforeach
        </div>
        <details class="guide-photo-credits" data-guide-photo-credits data-disclosure>
            <summary>{{ $p('guide.photo_credits') }}<span class="chevron" aria-hidden="true"></span></summary>
            <div class="guide-photo-credit-content">
                <p>{{ $p('guide.photo_changes') }}</p>
                <ul>@foreach($spots as $spot)<li>{{ $spot['name'] }} — {{ $spot['author'] }} · <a href="{{ $spot['source'] }}" target="_blank" rel="noopener noreferrer">{{ $p('guide.photo_source') }}</a> · <a href="{{ $spot['license_url'] }}" target="_blank" rel="noopener noreferrer">{{ $spot['license'] }}</a></li>@endforeach</ul>
            </div>
        </details>
    </section>
    <div class="information-container information-section guide-trip-columns">
        <section aria-labelledby="guide-map-title" data-source-section="map" data-source-node="193:4467">
            <p class="information-eyebrow">{{ $p('guide.map_kicker') }}</p><h2 id="guide-map-title">{{ $p('guide.map_title') }}</h2>
            <div class="guide-map-panel"><p>{{ $p('guide.map_intro') }}</p><ul>@foreach($spots as $spot)<li><a href="{{ $placeUrl($spot['name']) }}" rel="noopener noreferrer">{{ $spot['name'] }} <span aria-hidden="true">↗</span></a></li>@endforeach</ul><a class="button button-outline" href="{{ $placeUrl('Koh Phangan') }}" rel="noopener noreferrer">{{ $p('guide.open_map') }} <span aria-hidden="true">↗</span></a></div>
        </section>
        <section aria-labelledby="guide-routes-title" data-source-section="routes" data-source-node="193:4470">
            <p class="information-eyebrow">{{ $p('guide.routes_kicker') }}</p><h2 id="guide-routes-title">{{ $p('guide.routes_title') }}</h2>
            <div class="guide-routes">@foreach($routes as [$origin, $destination])<article><h3>{{ $origin }} <span aria-hidden="true">→</span><span class="sr-only">{{ $p('guide.to') }}</span> {{ $destination }}</h3><p>{{ $p('guide.route_help') }}</p><a href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'origin' => $origin.', Koh Phangan', 'destination' => $destination.', Koh Phangan', 'travelmode' => 'driving']) }}" rel="noopener noreferrer">{{ $p('guide.review_route') }} <span aria-hidden="true">↗</span></a></article>@endforeach</div>
        </section>
    </div>
    <section class="information-container information-section" aria-labelledby="guide-safety-title" data-source-section="safety" data-source-node="193:4482">
        <p class="information-eyebrow">{{ $p('guide.safety_kicker') }}</p><h2 id="guide-safety-title">{{ $p('guide.safety_title') }}</h2>
        <ul class="guide-safety">@foreach(range(1, 4) as $tip)<li><img src="/website/icons/guide-safety-{{ $tip }}.svg" width="28" height="28" alt=""><span>{{ $p('guide.safety_'.$tip) }}</span></li>@endforeach</ul>
    </section>
    @include('website.partials.information-cta')
</div>
@endif
@endsection
