<style nonce="{{ Vite::cspNonce() }}">
    body.source-page-home .home-reviews-live { width: min(880px, calc(100% - 96px)); display: grid; grid-template-columns: minmax(0, 1fr) 400px; grid-template-rows: 1fr auto auto 1fr; column-gap: 48px; padding-block: 48px; }
    .home-reviews-live .home-reviews-heading { grid-column: 1; grid-row: 2; }
    .home-reviews-live .home-reviews-heading .information-eyebrow { margin: 0 0 10px; font-size: 18px; line-height: 1.4; }
    .home-reviews-live .home-reviews-heading h2 { margin: 0; max-inline-size: 16ch; font-size: clamp(30px, 3vw, 38px); line-height: 1.15; text-wrap: balance; }
    .home-reviews-live .home-review-intro { display: block; margin-top: 20px; max-inline-size: 32ch; color: #bcbec4; font-size: 17px; line-height: 1.5; }
    .home-reviews-live .home-reviews-all { grid-column: 1; grid-row: 3; justify-self: start; margin-top: 26px; min-height: 50px; padding-inline: 22px; border-color: #ffffff40; }
    .home-reviews-live .home-reviews-all:hover, .home-reviews-live .home-reviews-all:focus-visible { border-color: #ff6a13; }
    .home-reviews-live .home-review-grid { grid-column: 2; grid-row: 1 / 5; align-self: center; margin: 0; }
    .home-google-reviews { grid-column: 2; grid-row: 1 / 5; inline-size: 100%; max-inline-size: 400px; margin: 0; opacity: 0; transition: opacity 350ms ease; border: 1px solid #ffffff2b; border-radius: 16px; background: #0e0f11; box-shadow: 0 16px 48px #00000026; }
    .home-google-reviews[data-ready="true"] { opacity: 1; }
    .home-google-reviews[data-loading="true"] { opacity: 1; }
    .home-google-reviews[hidden], .home-review-grid[hidden] { display: none; }
    .home-google-reviews gmp-place-details { display: block; inline-size: 100%; block-size: 540px; color-scheme: dark; --gmp-mat-color-surface: #0e0f11; --gmp-mat-color-on-surface: #fff; --gmp-mat-color-on-surface-variant: #d7d8db; --gmp-mat-color-primary: #ff8a45; --gmp-mat-color-on-secondary-container: #ffb58b; --gmp-mat-color-secondary-container: #3b2418; --gmp-mat-font-family: Roboto, Arial, sans-serif; --gmp-mat-font-body-medium: 400 16px/1.5 Roboto, Arial, sans-serif; --gmp-mat-font-title-small: 600 18px/1.4 Roboto, Arial, sans-serif; }
    @media (max-width: 767px) {
        body.source-page-home .home-reviews-live { width: calc(100% - 32px); display: flex; flex-direction: column; gap: 22px; padding-block: 20px 40px; }
        .home-reviews-live .home-reviews-heading .information-eyebrow { margin-bottom: 8px; font-size: 18px; }
        .home-reviews-live .home-reviews-heading h2 { max-inline-size: 19ch; font-size: 32px; line-height: 1.1; }
        .home-reviews-live .home-review-intro { margin-top: 12px; max-inline-size: 34ch; font-size: 15px; line-height: 1.4; }
        .home-google-reviews { align-self: center; }
        .home-google-reviews gmp-place-details { block-size: 560px; }
        .home-reviews-live .home-reviews-all { align-self: center; inline-size: 100%; max-inline-size: 400px; margin-top: 0; }
    }
    @media (prefers-reduced-motion: reduce) { .home-google-reviews { transition: none; } }
</style>
<script type="application/json" data-google-reviews-config nonce="{{ Vite::cspNonce() }}">{!! json_encode($placesReviews, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
<script nonce="{{ Vite::cspNonce() }}">
(() => {
    const section = document.querySelector('[data-source-section="reviews"]');
    const host = section?.querySelector('[data-google-reviews]');
    const fallback = section?.querySelector('[data-google-reviews-fallback]');
    const configNode = document.querySelector('[data-google-reviews-config]');
    const details = host?.querySelector('gmp-place-details');
    if (!host || !fallback || !details || !configNode) return;
    let config;
    try { config = JSON.parse(configNode.textContent || ''); } catch { return; }
    if (!/^AIza[A-Za-z0-9_-]{35}$/.test(config.browser_key || '') || !/^[A-Za-z0-9_-]{10,255}$/.test(config.place_id || '')) return;
    let started = false;
    let settled = false;
    let timeout;
    const fail = () => {
        if (settled) return;
        settled = true;
        clearTimeout(timeout);
        delete host.dataset.loading;
        host.hidden = true;
        fallback.hidden = false;
        details.remove();
    };
    // The existing Google Maps link remains outside both panels and is never
    // hidden. No review text or rating is copied out of Google's own element.
    details.addEventListener('gmp-error', fail);
    details.addEventListener('gmp-load', () => {
        if (settled) return;
        if (details.place?.id !== config.place_id) { fail(); return; }
        settled = true;
        clearTimeout(timeout);
        delete host.dataset.loading;
        host.hidden = false;
        fallback.hidden = true;
        requestAnimationFrame(() => { host.dataset.ready = 'true'; });
    });
    const loadPlaces = async () => {
        try {
            await window.google.maps.importLibrary('places');
        } catch { fail(); }
    };
    const start = () => {
        if (started) return;
        started = true;
        // Google's element defers its request until it has visible layout.
        host.hidden = false;
        host.dataset.loading = 'true';
        timeout = setTimeout(fail, 12000);
        if (window.google?.maps?.importLibrary) { void loadPlaces(); return; }
        const callback = '__drivePlacesReviewsReady';
        window[callback] = () => { void loadPlaces(); };
        const url = new URL('https://maps.googleapis.com/maps/api/js');
        url.search = new URLSearchParams({ key: config.browser_key, callback, libraries: 'places', loading: 'async', v: 'weekly', language: config.language, region: 'TH', auth_referrer_policy: 'origin' });
        const script = document.createElement('script');
        script.src = url.href;
        script.async = true;
        script.nonce = configNode.nonce;
        script.referrerPolicy = 'strict-origin-when-cross-origin';
        script.onerror = fail;
        document.head.append(script);
    };
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            if (entries.some(entry => entry.isIntersecting)) { observer.disconnect(); start(); }
        }, { rootMargin: '300px' });
        observer.observe(section);
    } else { start(); }
})();
</script>
