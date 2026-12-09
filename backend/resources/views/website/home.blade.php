@extends('website.layout')
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale);
@endphp
@section('source-page', 'home')
@if(empty($cms_page) || ($cms_page['blocks'][0]['type'] ?? null) === 'hero')
@section('source-header-overlay', 'yes')
@endif
@section('v2-footer-image', 'footer-viewpoint')
@section('content')
@if(!empty($cms_page))
    @include('website.partials.cms-blocks')
@elseif(config('website.design') === 'v2')
    @include('website.v2.home')
@else
<section class="home-hero" data-source-section="hero" data-source-node="53:23">
    <picture class="hero-picture"><img src="/website/images/original-home-hero-optimized.webp" alt="" width="1440" height="730" fetchpriority="high"></picture>
    <div class="container hero-content">
        <p class="eyebrow">{{ $t('eyebrow') }}</p>
        <h1>{{ $t('hero_line') }}<span>{{ $t('hero_accent') }}</span></h1>
        <p class="hero-description">{{ $t('hero_body') }}</p>
        <div class="hero-buttons"><a class="button button-primary" href="{{ $navigation['scooters'] }}">{{ $t('explore_scooters') }}</a><a class="button button-outline" href="{{ $navigation['cars'] }}">{{ $t('explore_cars') }}</a></div>
    </div>
    <div class="home-trust" data-source-section="trust" data-source-node="53:84">
        <img class="home-trust-desktop-art" src="/website/images/original-trust-icons-optimized.webp" width="810" height="180" alt="">
        <ul>@foreach(['fleet', 'travelers', 'delivery', 'support'] as $benefit)<li><img class="home-trust-mobile-icon" src="/website/icons/trust-{{ $benefit }}.svg" width="28" height="28" alt=""><span>{{ $p('trust.'.$benefit) }}</span></li>@endforeach</ul>
    </div>
</section>
<section class="container section home-fleet" aria-labelledby="find-heading" data-source-section="fleet">
    <p class="eyebrow">{{ $t('choose_vehicle') }}</p><h2 id="find-heading">{{ $t('find_ride') }}</h2><p class="section-intro">{{ $t('choose_intro') }}</p>
    <div class="category-grid" data-source-section="categories">
        @foreach (['scooters', 'cars'] as $category)
            <a class="category-card" href="{{ $navigation[$category] }}">
                <img src="/website/images/{{ $category }}.webp" srcset="/website/images/{{ $category }}-720.webp 720w, /website/images/{{ $category }}.webp 1000w" sizes="(max-width: 700px) 100vw, 50vw" width="1000" height="360" alt="" loading="lazy">
                @if($category === 'scooters')
                    <ul class="scooter-category-descriptors">@foreach($p('home.scooter_categories') as $description)<li>{{ $description }}</li>@endforeach</ul>
                @endif
                <div class="category-copy"><div><h3>{{ $t('nav_'.$category) }}</h3><p>{{ $t($category.'_body') }}</p></div><span class="button button-outline">{{ $t('explore_'.$category) }}</span></div>
            </a>
        @endforeach
    </div>
</section>
@include('website.partials.home-reviews')
@endif
@endsection
