<section class="information-cta" aria-labelledby="information-cta-title" data-source-section="contact-cta">
    <div class="information-container">
        <p class="information-eyebrow">{{ $t('contact_kicker') }}</p><h2 id="information-cta-title">{{ $t('contact_title') }}</h2><p>{{ $t('contact_body') }}</p>
        @include('website.partials.contacts')
        <a class="information-catalog-link" href="{{ $navigation['scooters'] }}">{{ $t('explore_scooters') }} <span aria-hidden="true">›</span></a>
    </div>
</section>
