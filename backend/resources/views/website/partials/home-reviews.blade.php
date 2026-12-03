@php($reviews = $website['reviews'] ?? null)
@php($placesReviews = app(\App\Domain\Website\VerifiedWebsiteReviews::class)->browserWidgetConfiguration(request()))
@php($reviewCards = $placesReviews && config('website.places_reviews.cards_enabled') === true)
<section class="container home-reviews {{ $reviewCards ? 'home-reviews-custom' : ($placesReviews ? 'home-reviews-live' : '') }}" aria-labelledby="home-reviews-title" data-source-section="reviews" data-reviews-verified="{{ $reviews ? 'true' : 'false' }}" data-source-node="139:2196">
    <div class="home-reviews-heading"><p class="information-eyebrow">{{ $p($reviewCards ? 'reviews.selected' : 'reviews.kicker') }}</p><h2 id="home-reviews-title">{{ $p('reviews.title') }}</h2><p class="home-review-intro">{{ $p($reviewCards ? 'reviews.selection' : 'reviews.read_on_maps') }}</p></div>
    @if($reviewCards)
        <div class="home-live-reviews" data-google-review-cards hidden>
            <div class="home-live-reviews-summary">
                <p class="home-live-rating" data-live-review-summary hidden></p>
                <a class="home-review-attribution" href="{{ $website['review_source_url'] }}" rel="noopener noreferrer"><img src="/website/images/google-maps-attribution-white.svg" alt="Google Maps" width="98" height="20"></a>
                <div class="home-review-provider-attributions" data-live-review-attributions></div>
            </div>
            <div class="home-native-review-grid" data-live-review-grid></div>
        </div>
        <div class="home-live-reviews-controls" data-live-review-controls><p data-live-review-status role="status" aria-live="polite">{{ $p('reviews.reviews_manual') }}</p><button class="button button-outline" type="button" data-live-review-load hidden>{{ $p('reviews.show_reviews') }}</button></div>
    @elseif($placesReviews)
        <div class="home-google-reviews" data-google-reviews data-place-id="{{ $placesReviews['place_id'] }}" hidden>
            <gmp-place-details>
                <gmp-place-details-place-request place="{{ $placesReviews['place_id'] }}"></gmp-place-details-place-request>
                <gmp-place-name></gmp-place-name>
                <gmp-place-rating></gmp-place-rating>
                <gmp-place-reviews></gmp-place-reviews>
                <gmp-place-attribution light-scheme-color="gray" dark-scheme-color="white"></gmp-place-attribution>
            </gmp-place-details>
        </div>
    @endif
    @if(!$reviewCards)
    <div class="home-review-grid {{ $reviews ? '' : 'home-review-unrated' }}" data-google-reviews-fallback>
        <div class="home-review-summary"><p class="review-google">Google</p>
            @if($reviews)<strong class="review-rating" aria-label="{{ $p('reviews.rating', ['rating' => number_format($reviews['rating'], 1)]) }}">{{ number_format($reviews['rating'], 1) }}<small>/ 5</small></strong><p>{{ $p('reviews.count', ['count' => $reviews['count']]) }}</p><small>{{ $p('reviews.source') }}</small>@else<p>{{ $p('reviews.read_on_maps') }}</p>@endif
        </div>
        <div class="home-review-highlights">
        @if($reviews)
            @foreach(array_slice($reviews['items'], 0, 3) as $review)<figure class="home-review-card"><figcaption>{{ $p('reviews.google_review') }} · <span aria-label="{{ $p('reviews.rating', ['rating' => number_format($review['rating'], 1)]) }}">{{ number_format($review['rating'], 1) }} / 5</span></figcaption><blockquote>{{ $review['text'] }}</blockquote><p>{{ $review['author'] }}</p>@if(!empty($review['source_url']))<a href="{{ $review['source_url'] }}" rel="noopener noreferrer">{{ $p('reviews.view_review') }} <span aria-hidden="true">↗</span></a>@endif</figure>@endforeach
        @else
            <div class="home-review-card home-review-invitation"><p>{{ $p('reviews.read_and_share') }}</p></div>
        @endif
        </div>
    </div>
    @endif
    @if(!empty($website['review_source_url']))<a class="button button-outline home-reviews-all" href="{{ $website['review_source_url'] }}" rel="noopener noreferrer">{{ $p('reviews.read_all') }} <span aria-hidden="true">↗</span></a>@endif
</section>
@if($placesReviews)
    @if($reviewCards)
        @include('website.partials.google-review-cards-script', ['placesReviews' => $placesReviews])
    @else
        @include('website.partials.google-reviews-script', ['placesReviews' => $placesReviews])
    @endif
@endif
