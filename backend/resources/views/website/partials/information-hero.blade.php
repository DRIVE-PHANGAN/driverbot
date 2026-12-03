<section class="information-hero information-hero-{{ $heroKey }}" aria-labelledby="information-title" data-source-section="hero" data-source-node="{{ $sourceNode }}">
    <div class="information-hero-visual" aria-hidden="true"></div>
    <div class="information-container information-hero-copy">
        <p class="information-hero-kicker">{{ $p($heroKey.'.hero_kicker') }}</p>
        <h1 id="information-title">{{ $p($heroKey.'.hero_title') }} <span>{{ $p($heroKey.'.hero_accent') }}</span></h1>
        <p class="information-hero-description">{{ $p($heroKey.'.hero_body') }}</p>
    </div>
</section>
