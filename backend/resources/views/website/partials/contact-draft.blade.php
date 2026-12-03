@if(!empty($contactForm['draft']))
    @php($p = fn ($key, $replace = []) => __('website_pages.'.$key, $replace, $locale))
    <section class="contact-prepared-draft" aria-labelledby="contact-draft-title" data-contact-draft>
        <h3 id="contact-draft-title" tabindex="-1">{{ $p('contact.draft_title') }}</h3>
        @if(!empty($contactForm['draft']['telegram_url']))<p>{{ $p('contact.draft_help') }}</p>@endif
        <textarea readonly rows="7" aria-label="{{ $p('contact.message') }}" data-contact-draft-text>{{ $contactForm['draft']['text'] }}</textarea>
        <div class="contact-draft-actions">
            @if(!empty($contactForm['draft']['telegram_url']))<a class="button button-primary" href="{{ $contactForm['draft']['telegram_url'] }}" rel="noopener noreferrer" data-contact-channel="telegram" data-contact-draft-open>{{ $p('contact.open_telegram') }}</a>@else<p>{{ $p('contact.unset') }}</p><a class="button button-outline" href="{{ $navigation['scooters'] }}">{{ $t('explore_scooters') }}</a>@endif
            <button class="button button-outline" type="button" data-contact-draft-copy data-copy-success="{{ $p('contact.copied') }}" data-copy-failure="{{ $p('contact.copy_failed') }}" hidden>{{ $p('contact.copy') }}</button>
        </div>
        <p class="field-help" role="status" aria-live="polite" data-contact-copy-status></p>
    </section>
@endif
