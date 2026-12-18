{{-- New design home page (mockup index.html). Reviews keep the live Google data from the classic partial. --}}
@php
    $v = fn ($key, $replace = []) => __('website_v2.'.$key, $replace, $locale);
    $images = app(\App\Domain\Website\WebsiteImages::class);
    $arrow = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>';
    // Each slogan word is its own <i>, so the "living hero" animation can bring it in word by word.
    $heroWords = fn ($text) => collect(preg_split('/\s+/u', trim($text)))->map(fn ($word) => '<i class="v2-w">'.e($word).'</i>')->implode(' ');
    $check = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5"/></svg>';
    $stats = [
        ['st1', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M9 15l2 2 4-4"/>'],
        ['st2', '<path d="M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1z"/>'],
        ['st3', '<circle cx="5.5" cy="17.5" r="2.5"/><circle cx="18.5" cy="17.5" r="2.5"/><path d="M8 17.5h7l2-6h-4M17 11.5 15 5h-2.5M8 17.5 6.5 12H3"/>'],
        ['st4', '<path d="M4 14v-2a8 8 0 0 1 16 0v2"/><rect x="2.5" y="13" width="4" height="6" rx="1.5"/><rect x="17.5" y="13" width="4" height="6" rx="1.5"/><path d="M19.5 19c0 1.5-1.5 2.5-4 2.5H13"/>'],
    ];
@endphp
<div class="v2-scope v2-home">
    <section class="v2-hero">
        <picture><source media="(max-width:760px)" srcset="{{ $images->src('hero', 'card') }}"><img class="v2-hero-img" src="{{ $images->src('hero') }}" alt="{{ $v('hero_alt') }}" width="1843" height="1000" fetchpriority="high"></picture>
        <div class="v2-wrap">
            <p class="v2-kicker">{{ $v('kicker') }}</p>
            <h1 class="v2-h1"><span class="v2-h1-plain">{!! $heroWords($v('h1a')) !!}</span> <span>{!! $heroWords($v('h1b')) !!}</span></h1>
            <p class="v2-lead">{{ $v('lead') }}</p>
            <div class="v2-btns">
                <a class="v2-btn v2-btn--glass" href="{{ $navigation['scooters'] }}">{{ $v('cta_scooters') }}</a>
                <a class="v2-btn v2-btn--glass" href="{{ $navigation['cars'] }}">{{ $v('cta_cars') }}</a>
            </div>
        </div>
    </section>

    {{-- Dates first: the visitor picks dates, then sees only the vehicles free on them. --}}
    <section class="v2-dates" id="dates" aria-labelledby="v2-dates-title"><div class="v2-wrap">
        <form class="v2-dates-card filter-panel catalog-search-panel" action="{{ $navigation['scooters'] }}" method="get" data-home-dates>
            <h2 class="v2-dates-title" id="v2-dates-title">{{ $v('dates_title') }}</h2>
            @include('website.partials.dates', ['dateId' => 'home', 'datesRequired' => true])
            <input type="hidden" name="only_available" value="1">
            <div class="v2-btns v2-dates-btns">
                <button class="v2-btn v2-btn--primary" type="submit"><span>{{ $v('dates_scooters') }}</span>{!! $arrow !!}</button>
                <button class="v2-btn v2-btn--ghost" type="submit" formaction="{{ $navigation['cars'] }}"><span>{{ $v('dates_cars') }}</span>{!! $arrow !!}</button>
            </div>
        </form>
        @include('website.partials.client-messages')
    </div></section>

    <section class="v2-about"><div class="v2-wrap">
        <div class="v2-about-card">
            <div class="v2-about-head">
                <p class="v2-kicker">{{ $v('ab_k') }}</p>
                <h2 class="v2-about-title"><span class="v2-about-brand">DRIVE PHANGAN</span> <span>{{ $v('ab_h') }}</span></h2>
            </div>
            <div class="v2-about-grid">
                <div class="v2-about-text">
                    <p>{{ $v('ab_p1') }}</p>
                    <p>{{ $v('ab_p2') }}</p>
                </div>
                <ul class="v2-checks">
                    @foreach (['ab_c1', 'ab_c2', 'ab_c3'] as $point)
                        <li>{!! $check !!}<span><b>{{ $v($point.'b') }}</b> <span>{{ $v($point) }}</span></span></li>
                    @endforeach
                </ul>
            </div>
        </div>
        <p class="v2-kicker v2-stats-k">{{ $v('st_k') }}</p>
        <ul class="v2-stats">
            @foreach ($stats as [$key, $icon])
                <li><span class="v2-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $icon !!}</svg></span><div><b>{{ $v($key) }}</b><span>{{ $v($key.'s') }}</span></div></li>
            @endforeach
        </ul>
    </div></section>

    <section class="v2-section v2-rides" id="rides" data-v2-rides><div class="v2-wrap">
        <div class="v2-rides-head">
            <p class="v2-kicker">{{ $v('rides_k') }}</p>
            <h2 class="v2-h2">{{ $v('rides_h') }}</h2>
            <p class="v2-lead">{{ $v('rides_l') }}</p>
            <div class="v2-btns v2-rides-btns">
                <a class="v2-btn v2-btn--ghost" data-zone="cars" href="{{ $navigation['cars'] }}"><span>{{ $v('cta_cars') }}</span>{!! $arrow !!}</a>
                <a class="v2-btn v2-btn--ghost" data-zone="scooters" href="{{ $navigation['scooters'] }}"><span>{{ $v('cta_scooters') }}</span>{!! $arrow !!}</a>
            </div>
        </div>
        <div class="v2-rp">
            <svg class="v2-rp-svg" viewBox="0 0 1300 1300" role="group" aria-label="{{ $v('ride_picker') }}">
                <defs>
                    <filter id="v2-rp-dark" color-interpolation-filters="sRGB"><feColorMatrix values="0 0 0 0 .02  0 0 0 0 .03  0 0 0 0 .06  0 0 0 .62 0"/></filter>
                    <filter id="v2-rp-glow" x="-15%" y="-15%" width="130%" height="130%" color-interpolation-filters="sRGB">
                        <feMorphology in="SourceAlpha" operator="dilate" radius="4" result="grow"/>
                        <feComposite in="grow" in2="SourceAlpha" operator="out" result="ring"/>
                        <feFlood flood-color="#FF7A1A"/>
                        <feComposite in2="ring" operator="in" result="stroke"/>
                        <feGaussianBlur in="stroke" stdDeviation="9" result="glow"/>
                        <feComponentTransfer in="SourceGraphic" result="lit"><feFuncR type="linear" slope="1.12"/><feFuncG type="linear" slope="1.12"/><feFuncB type="linear" slope="1.12"/></feComponentTransfer>
                        <feMerge><feMergeNode in="glow"/><feMergeNode in="glow"/><feMergeNode in="lit"/><feMergeNode in="stroke"/></feMerge>
                    </filter>
                    <clipPath id="v2-rp-clip-scooters"><rect x="0" y="512" width="1300" height="788"/></clipPath>
                </defs>
                <image href="{{ $images->src('ridesCircle') }}" width="1300" height="1300"/>
                <a class="v2-rp-hot" data-zone="cars" href="{{ $navigation['cars'] }}" aria-label="{{ $v('nav_cars') }}"><polygon points="65,581 78,565 120,548 170,535 195,515 222,483 260,478 350,478 435,484 478,495 495,518 558,518 641,516 718,520 776,530 785,548 795,580 803,597 843,612 846,650 842,690 800,672 740,666 700,660 645,660 625,695 603,725 603,760 605,815 560,832 450,805 300,812 247,792 247,769 251,711 250,690 197,683 88,680 71,667 63,620"/></a>
                <a class="v2-rp-hot" data-zone="scooters" href="{{ $navigation['scooters'] }}" aria-label="{{ $v('nav_scooters') }}"><polygon points="645,660 700,660 740,666 800,672 842,690 846,650 843,612 803,597 790,560 783,530 800,524 815,535 840,585 858,575 868,538 892,532 925,540 942,550 965,556 970,580 990,594 1040,596 1095,590 1105,560 1108,528 1125,520 1152,528 1160,555 1175,595 1200,615 1222,650 1245,688 1246,735 1235,765 1200,782 1160,776 1140,752 1100,740 1045,745 1040,790 1049,842 1040,885 1010,920 976,930 935,915 905,880 880,885 860,870 810,839 791,829 746,826 700,855 690,880 666,890 640,878 622,850 620,815 603,760 603,725 625,695"/></a>
            </svg>
            {{-- The darkened picture and the lit vehicles are separate layers above it, so the browser draws
                 them once at full quality and only fades them in on hover (no blurry frame while fading). --}}
            <svg class="v2-rp-layer v2-rp-dim" viewBox="0 0 1300 1300" aria-hidden="true" focusable="false"><image href="{{ $images->src('ridesCircle') }}" width="1300" height="1300" filter="url(#v2-rp-dark)"/></svg>
            <svg class="v2-rp-layer v2-rp-hi" data-for="cars" viewBox="0 0 1300 1300" aria-hidden="true" focusable="false"><image href="{{ $images->src('maskCars') }}" width="1300" height="1300" filter="url(#v2-rp-glow)"/></svg>
            <svg class="v2-rp-layer v2-rp-hi" data-for="scooters" viewBox="0 0 1300 1300" aria-hidden="true" focusable="false"><g clip-path="url(#v2-rp-clip-scooters)"><image href="{{ $images->src('maskScooters') }}" width="1300" height="1300" filter="url(#v2-rp-glow)"/></g></svg>
            <a class="v2-rp-tag v2-btn v2-btn--glass v2-rp-tag--cars" data-zone="cars" data-tag="cars" href="{{ $navigation['cars'] }}"><span>{{ $v('cta_cars') }}</span>{!! $arrow !!}</a>
            <a class="v2-rp-tag v2-btn v2-btn--glass v2-rp-tag--scooters" data-zone="scooters" data-tag="scooters" href="{{ $navigation['scooters'] }}"><span>{{ $v('cta_scooters') }}</span>{!! $arrow !!}</a>
        </div>
    </div></section>
</div>

<div class="v2-section v2-band v2-reviews-band"><div class="v2-wrap">
    @include('website.partials.home-reviews')
</div></div>
