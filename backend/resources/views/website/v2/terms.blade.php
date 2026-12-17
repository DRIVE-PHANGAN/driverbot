{{-- Rental terms in the new design. The approved terms text stays in partials/rental-terms/{locale};
     this view only wraps it so the design can style it (see .v2-terms-doc in website-v2.css). --}}
@php($v = fn ($key, $replace = []) => __('website_v2.'.$key, $replace, $locale))
@php($images = app(\App\Domain\Website\WebsiteImages::class))
<div class="v2-scope v2-page-bg" aria-hidden="true"><picture><source media="(max-width:760px)" srcset="{{ $images->src('termsHero', 'card') }}"><img src="{{ $images->src('termsHero') }}" alt="" width="1873" height="724" fetchpriority="high"></picture></div>
<div class="v2-scope v2-tp v2-terms" lang="{{ $locale }}">
    <section class="v2-tp-hero v2-terms-hero"><div class="v2-tp-wrap">
        <p class="v2-tp-kicker">{{ $v('terms_kicker') }}</p>
        <h1 class="v2-tp-h1">{{ $v('terms_title_a') }} <span>{{ $v('terms_title_b') }}</span></h1>
        <p class="v2-tp-lead">{{ $v('terms_lead') }}</p>
    </div></section>
    <div class="v2-terms-doc">
        @include($rentalTermsPartial)
    </div>
</div>
