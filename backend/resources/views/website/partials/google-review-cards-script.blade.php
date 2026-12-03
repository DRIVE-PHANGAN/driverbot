@php
    $reviewNavigationLabels = [
        'ru' => ['previous' => 'Предыдущие отзывы', 'next' => 'Следующие отзывы', 'range' => 'Отзывы :from–:to из :count'],
        'en' => ['previous' => 'Previous reviews', 'next' => 'Next reviews', 'range' => 'Reviews :from–:to of :count'],
        'uk' => ['previous' => 'Попередні відгуки', 'next' => 'Наступні відгуки', 'range' => 'Відгуки :from–:to з :count'],
    ][$placesReviews['language']] ?? ['previous' => 'Previous reviews', 'next' => 'Next reviews', 'range' => 'Reviews :from–:to of :count'];
    $reviewCardConfiguration = [...$placesReviews, 'csrf' => csrf_token(),
        'permit_url' => url('/'.$placesReviews['language'].'/reviews/permit'),
        'labels' => ['more' => $p('reviews.read_more'), 'less' => $p('reviews.show_less'),
            'loading' => $p('reviews.reviews_loading'), 'unavailable' => $p('reviews.reviews_unavailable'),
            'manual' => $p('reviews.reviews_manual'), 'count' => $p('reviews.count', ['count' => ':count']),
            'rating' => $p('reviews.rating', ['rating' => ':rating']), 'source' => $p('reviews.view_review'), ...$reviewNavigationLabels]];
@endphp
<style nonce="{{ Vite::cspNonce() }}">
    body.source-page-home .home-reviews-custom { padding-block: 40px; }
    .home-reviews-custom .home-reviews-heading h2 { margin: 0; line-height: 1.2; }
    .home-reviews-custom .home-reviews-heading .information-eyebrow { margin: 0 0 8px; }
    .home-reviews-custom .home-review-intro { display: block; max-inline-size: 64ch; margin-top: 12px; color: #bcbec4; font: 400 16px/1.5 Roboto, Arial, sans-serif; }
    .home-reviews-custom .home-reviews-heading { position: relative; }
    .home-reviews-custom.has-review-pages .home-reviews-heading .information-eyebrow { display: flex; align-items: center; min-block-size: 44px; padding-inline-end: 112px; }
    .home-review-navigation { position: absolute; inset-block-start: 0; inset-inline-end: 0; display: flex; gap: 8px; }
    .home-review-navigation button { display: grid; place-items: center; inline-size: 44px; block-size: 44px; padding: 0; border: 1px solid #ff6a1352; border-radius: 50%; background: #0e0f11; color: #ffad78; cursor: pointer; transition: border-color 350ms ease, background-color 350ms ease, color 350ms ease, opacity 350ms ease; }
    .home-review-navigation button:hover:not(:disabled) { border-color: #ff6a13; background: #ff6a131a; color: #fff; }
    .home-review-navigation button:disabled { opacity: .35; cursor: default; }
    .home-review-navigation button:focus-visible { outline: 2px solid #ff9a53; outline-offset: 4px; }
    .home-review-navigation svg { inline-size: 20px; block-size: 20px; }
    .home-review-page-status { position: absolute; inline-size: 1px; block-size: 1px; padding: 0; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
    .home-live-reviews-summary { display: flex; align-items: center; flex-wrap: wrap; gap: 12px 20px; margin-top: 26px; }
    .home-live-rating { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; margin: 0; font: 400 15px/1.5 Roboto, Arial, sans-serif; color: #bcbec4; }
    .home-live-rating > strong { color: #fff; font-size: 22px; }
    .home-review-attribution { display: inline-flex; align-items: center; min-block-size: 28px; padding: 4px; }
    .home-review-attribution img { display: block; inline-size: auto; block-size: 20px; }
    .home-review-provider-attributions { color: #bcbec4; font: 400 13px/1.5 Roboto, Arial, sans-serif; }
    .home-review-provider-attributions a { margin-inline-end: 10px; text-decoration: underline; }
    .home-native-review-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 22px; margin-top: 20px; }
    .home-native-review-grid .home-native-review-card { display: flex; flex-direction: column; min-inline-size: 0; min-block-size: 0; padding: 24px; margin: 0; border: 1px solid #ff6a1352; border-radius: 14px; background: #0e0f11; color: #f3f3f4; font-family: Roboto, Arial, sans-serif; transition: border-color 350ms ease, background-color 350ms ease; }
    .home-native-review-grid .home-native-review-card:hover { border-color: #ff6a1399; background: #121315; }
    .home-native-review-grid .home-native-review-author { display: flex; align-items: center; gap: 12px; min-block-size: 42px; color: #fff; font: 600 16px/1.4 Roboto, Arial, sans-serif; overflow-wrap: anywhere; }
    .home-native-review-author > a { color: inherit; text-decoration: none; text-underline-offset: 4px; }
    .home-native-review-author > a:hover { text-decoration: underline; }
    .home-native-review-initial, .home-native-review-avatar { display: grid; place-items: center; flex: 0 0 42px; inline-size: 42px; block-size: 42px; border-radius: 50%; background: #ff6a131a; color: #ffad78; font-size: 18px; object-fit: cover; }
    .home-native-review-initial { position: relative; overflow: hidden; }
    .home-native-review-initial .home-native-review-avatar { position: absolute; inset: 0; background: transparent; opacity: 0; transition: opacity 350ms ease; }
    .home-native-review-initial .home-native-review-avatar.is-loaded { opacity: 1; }
    .home-native-review-grid .home-native-review-date { margin: 12px 0 0; color: #a7a9b1; font: 400 13px/1.4 Roboto, Arial, sans-serif; }
    .home-native-review-grid .home-native-review-rating { display: flex; align-items: center; gap: 10px; margin: 18px 0 0; color: #b9bbc2; font-size: 14px; }
    .home-native-review-stars { position: relative; display: inline-block; color: #55565d; font: 20px/1 Arial, sans-serif; letter-spacing: 2px; white-space: nowrap; }
    .home-native-review-stars > span { position: absolute; inset: 0 auto 0 0; overflow: hidden; color: #ff9a53; white-space: nowrap; }
    .home-native-review-grid .home-native-review-card blockquote { margin: 18px 0 0; font: 400 16px/1.55 Roboto, Arial, sans-serif; color: #e0e1e5; white-space: pre-line; overflow-wrap: anywhere; overflow: hidden; transition: max-height 350ms ease; }
    .home-native-review-more { align-self: flex-start; margin-top: 14px; min-block-size: 36px; padding: 4px 0; border: 0; background: transparent; color: #ffad78; font: 500 14px/1.4 Roboto, Arial, sans-serif; text-decoration: underline; text-underline-offset: 4px; cursor: pointer; transition: color 350ms ease; }
    .home-native-review-more:hover { color: #fff; }
    .home-native-review-grid .home-native-review-source { align-self: flex-start; margin-top: auto; padding-top: 18px; color: #bcbec4; font-size: 13px; }
    .home-native-review-more:focus-visible, .home-native-review-author > a:focus-visible, .home-native-review-source:focus-visible { outline: 2px solid #ff9a53; outline-offset: 5px; border-radius: 2px; }
    .home-live-reviews-controls { display: flex; flex-wrap: wrap; align-items: center; gap: 16px; margin-top: 22px; color: #bcbec4; font: 400 15px/1.5 Roboto, Arial, sans-serif; }
    .home-live-reviews-controls p { margin: 0; }
    .home-live-reviews-controls .button { min-block-size: 46px; border-color: #ffffff40; }
    .home-reviews-custom .home-reviews-all { margin-top: 24px; border-color: #ffffff40; }
    .home-reviews-custom .home-reviews-all:hover, .home-live-reviews-controls .button:hover { border-color: #ff6a13; }
    .home-live-reviews[hidden], .home-live-rating[hidden], .home-live-reviews-controls[hidden], .home-native-review-more[hidden], [data-live-review-load][hidden], .home-review-navigation[hidden], .home-native-review-grid .home-native-review-card[hidden] { display: none; }
    @media (max-width: 899px) { .home-native-review-grid { grid-template-columns: minmax(0, 1fr); gap: 16px; } .home-native-review-grid .home-native-review-card { padding: 22px; } }
    @media (max-width: 767px) { body.source-page-home .home-reviews-custom { padding-block: 20px 40px; } .home-reviews-custom .home-review-intro { font-size: 15px; } .home-live-reviews-summary { margin-top: 22px; } .home-reviews-custom .home-reviews-all { margin-top: 20px; } }
    @media (prefers-reduced-motion: reduce) { .home-native-review-grid .home-native-review-card, .home-native-review-grid .home-native-review-card blockquote, .home-native-review-more, .home-native-review-initial .home-native-review-avatar, .home-review-navigation button { transition: none; } }
</style>
<script type="application/json" data-google-review-cards-config nonce="{{ Vite::cspNonce() }}">{!! json_encode($reviewCardConfiguration, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
<script nonce="{{ Vite::cspNonce() }}">
(() => {
    const section = document.querySelector('.home-reviews-custom');
    const panel = section?.querySelector('[data-google-review-cards]');
    const grid = panel?.querySelector('[data-live-review-grid]');
    const controls = section?.querySelector('[data-live-review-controls]');
    const button = controls?.querySelector('[data-live-review-load]');
    const status = controls?.querySelector('[data-live-review-status]');
    const node = document.querySelector('[data-google-review-cards-config]');
    if (!section || !panel || !grid || !controls || !button || !status || !node) return;
    let config;
    try { config = JSON.parse(node.textContent || ''); } catch { return; }
    if (!/^AIza[A-Za-z0-9_-]{35}$/.test(config.browser_key || '') || !/^[A-Za-z0-9_-]{10,255}$/.test(config.place_id || '') || !config.page_token || !config.csrf) return;
    const permitUrl = new URL(config.permit_url, location.href);
    if (permitUrl.origin !== location.origin || permitUrl.pathname !== '/' + config.language + '/reviews/permit') return;
    // Reuse only this document's request; a reload gets fresh data through the same permit gate.
    // Review content is never persisted in browser or server storage.
    let loadPromise;
    const bounded = (promise, milliseconds) => { let timer; return Promise.race([promise, new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('REVIEW_TIMEOUT')), milliseconds); })]).finally(() => clearTimeout(timer)); };
    const element = (tag, className, text) => { const el = document.createElement(tag); if (className) el.className = className; if (text !== undefined) el.textContent = text; return el; };
    const safeUrl = (value, kind = 'maps') => {
        if (typeof value !== 'string' || value.length > 4000) return null;
        try {
            const url = new URL(value);
            if (url.protocol !== 'https:' || url.username || url.password || url.port) return null;
            if (kind === 'photo') return /(^|\.)(googleusercontent\.com|ggpht\.com)$/.test(url.hostname) ? url.href : null;
            return /(^|\.)google\.com$/.test(url.hostname) && url.pathname.startsWith('/maps') ? url.href : null;
        } catch { return null; }
    };
    const link = (href, className, text) => { const el = element('a', className, text); el.href = href; el.rel = 'noopener noreferrer'; return el; };
    const number = value => Number(value).toLocaleString(config.language, { maximumFractionDigits: 1 });
    const stars = rating => {
        const wrapper = element('span', 'home-native-review-stars', '★★★★★');
        wrapper.setAttribute('aria-hidden', 'true');
        const fill = element('span', '', '★★★★★'); fill.style.inlineSize = (rating * 20) + '%'; wrapper.append(fill); return wrapper;
    };
    const expand = card => {
        const text = card.querySelector('blockquote');
        const more = card.querySelector('[data-native-review-more]');
        const update = () => {
            if (card.hidden) return;
            const limit = parseFloat(getComputedStyle(text).lineHeight) * 7;
            const overflows = text.scrollHeight > limit + 1;
            more.hidden = !overflows;
            text.style.maxHeight = overflows && more.getAttribute('aria-expanded') !== 'true' ? limit + 'px' : text.scrollHeight + 'px';
        };
        more.addEventListener('click', () => { const open = more.getAttribute('aria-expanded') !== 'true'; more.setAttribute('aria-expanded', String(open)); more.textContent = open ? config.labels.less : config.labels.more; update(); });
        update();
        if ('ResizeObserver' in window) new ResizeObserver(update).observe(card);
        document.fonts?.ready.then(update);
        return update;
    };
    const paginate = () => {
        const cards = [...grid.querySelectorAll('.home-native-review-card')];
        const narrow = matchMedia('(max-width: 899px)');
        const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
        const navigation = element('div', 'home-review-navigation');
        navigation.hidden = true;
        grid.id = 'home-google-review-grid';
        const arrow = (direction, label) => {
            const control = element('button'); control.type = 'button';
            control.setAttribute('aria-label', label); control.setAttribute('aria-controls', grid.id);
            const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            icon.setAttribute('viewBox', '0 0 24 24'); icon.setAttribute('aria-hidden', 'true'); icon.setAttribute('focusable', 'false');
            const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
            path.setAttribute('d', direction < 0 ? 'm14 6-6 6 6 6' : 'm10 6 6 6-6 6');
            path.setAttribute('fill', 'none'); path.setAttribute('stroke', 'currentColor'); path.setAttribute('stroke-width', '1.8'); path.setAttribute('stroke-linecap', 'round'); path.setAttribute('stroke-linejoin', 'round');
            icon.append(path); control.append(icon); navigation.append(control); return control;
        };
        const previous = arrow(-1, config.labels.previous);
        const next = arrow(1, config.labels.next);
        const announcement = element('span', 'home-review-page-status');
        announcement.setAttribute('role', 'status'); announcement.setAttribute('aria-live', 'polite'); announcement.setAttribute('aria-atomic', 'true'); navigation.append(announcement);
        section.querySelector('.home-reviews-heading').append(navigation);
        let start = 0;
        const refreshers = cards.map(expand);
        const update = (direction = 0) => {
            const size = narrow.matches ? 1 : 3;
            const last = Math.max(0, cards.length - size);
            start = Math.max(0, Math.min(start + direction, last));
            const visible = cards.slice(start, start + size);
            // If resizing hides the focused card, keep keyboard focus in the review section.
            const focusedCard = cards.find(card => card.contains(document.activeElement));
            const focusedNavigation = navigation.contains(document.activeElement);
            cards.forEach((card, index) => {
                card.getAnimations().forEach(animation => animation.cancel());
                card.hidden = !visible.includes(card);
                if (!card.hidden) refreshers[index]();
            });
            navigation.hidden = last === 0;
            section.classList.toggle('has-review-pages', last > 0);
            previous.disabled = start === 0; next.disabled = start === last;
            if (focusedCard?.hidden || (focusedNavigation && !last)) {
                const target = last > 0 ? (next.disabled ? previous : next) : visible[0]?.querySelector('a, button:not([hidden])');
                target?.focus({ preventScroll: true });
            }
            announcement.textContent = config.labels.range.replace(':from', number(start + 1)).replace(':to', number(Math.min(start + size, cards.length))).replace(':count', number(cards.length));
            if (direction && !reducedMotion.matches) visible.forEach(card => card.animate([{ opacity: 0, transform: 'translateX(' + (direction * 12) + 'px)' }, { opacity: 1, transform: 'translateX(0)' }], { duration: 350, easing: 'ease' }));
        };
        previous.addEventListener('click', () => update(-1));
        next.addEventListener('click', () => update(1));
        narrow.addEventListener('change', () => update());
        reducedMotion.addEventListener('change', () => { if (reducedMotion.matches) cards.forEach(card => card.getAnimations().forEach(animation => animation.cancel())); });
        update();
    };
    const render = place => {
        if (place.id !== config.place_id) throw new Error('PLACE_MISMATCH');
        const seen = new Set();
        const candidates = (place.reviews || []).filter(review => {
            const author = review.authorAttribution;
            const identity = author?.uri || author?.displayName;
            if (typeof review.text !== 'string' || !review.text.trim() || !Number.isFinite(review.rating) || review.rating < 4 || review.rating > 5 || typeof author?.displayName !== 'string' || !author.displayName.trim() || !identity || seen.has(identity)) return false;
            seen.add(identity); return true;
        });
        // Keep the original random first three; append up to two remaining reviews.
        // Each group retains Google's response order, with no duplicate cards.
        const indices = candidates.map((_, index) => index);
        for (let i = indices.length - 1; i > 0; i--) { const j = Math.floor(Math.random() * (i + 1)); [indices[i], indices[j]] = [indices[j], indices[i]]; }
        const selected = [...indices.slice(0, 3).sort((a, b) => a - b), ...indices.slice(3, 5).sort((a, b) => a - b)].map(index => candidates[index]);
        if (!selected.length) throw new Error('NO_SUITABLE_REVIEWS');
        selected.forEach((review, index) => {
            const card = element('figure', 'home-review-card home-native-review-card');
            const author = review.authorAttribution;
            const heading = element('figcaption', 'home-native-review-author');
            const photo = safeUrl(author.photoURI, 'photo');
            const initial = element('span', 'home-native-review-initial', Array.from(author.displayName.trim())[0] || ''); initial.setAttribute('aria-hidden', 'true'); heading.append(initial);
            if (photo) {
                const image = element('img', 'home-native-review-avatar'); image.alt = ''; image.width = 42; image.height = 42; image.loading = 'lazy'; image.referrerPolicy = 'no-referrer';
                image.onload = () => { if (image.naturalWidth > 0) { image.classList.add('is-loaded'); image.dataset.photoState = 'loaded'; } };
                image.onerror = () => { image.dataset.photoState = 'unavailable'; };
                image.src = photo; initial.append(image);
            }
            const authorUrl = safeUrl(author.uri);
            heading.append(authorUrl ? link(authorUrl, '', author.displayName) : element('span', '', author.displayName));
            card.append(heading);
            if (review.relativePublishTimeDescription) card.append(element('p', 'home-native-review-date', review.relativePublishTimeDescription));
            const rating = element('p', 'home-native-review-rating'); rating.setAttribute('role', 'img'); rating.setAttribute('aria-label', config.labels.rating.replace(':rating', number(review.rating))); rating.append(stars(review.rating)); card.append(rating);
            const text = element('blockquote', '', review.text); text.id = 'google-review-text-' + index; if (/^[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*$/.test(review.textLanguageCode || '')) text.lang = review.textLanguageCode; card.append(text);
            const more = element('button', 'home-native-review-more', config.labels.more); more.type = 'button'; more.hidden = true; more.dataset.nativeReviewMore = ''; more.setAttribute('aria-expanded', 'false'); more.setAttribute('aria-controls', text.id); card.append(more);
            const source = safeUrl(review.googleMapsURI);
            if (source) card.append(link(source, 'home-native-review-source', config.labels.source + ' ↗'));
            grid.append(card);
        });
        const summary = panel.querySelector('[data-live-review-summary]');
        if (Number.isFinite(place.rating) && place.rating >= 0 && place.rating <= 5 && Number.isInteger(place.userRatingCount) && place.userRatingCount > 0) {
            summary.append(element('strong', '', number(place.rating) + ' / 5'), stars(place.rating), element('span', '', config.labels.count.replace(':count', number(place.userRatingCount)))); summary.hidden = false;
        }
        const attributions = panel.querySelector('[data-live-review-attributions]');
        for (const attribution of place.attributions || []) {
            if (typeof attribution.provider !== 'string') continue;
            let providerUrl; try { const url = new URL(attribution.providerURI); if (url.protocol === 'https:' && !url.username && !url.password) providerUrl = url.href; } catch {}
            attributions.append(providerUrl ? link(providerUrl, '', attribution.provider) : element('span', '', attribution.provider));
        }
        panel.hidden = false; controls.hidden = true;
        paginate();
        panel.dataset.ready = 'true';
    };
    const loadSdk = () => new Promise((resolve, reject) => {
        if (window.google?.maps?.importLibrary) { resolve(); return; }
        const callback = '__driveReviewCardsReady';
        window[callback] = resolve;
        const url = new URL('https://maps.googleapis.com/maps/api/js');
        url.search = new URLSearchParams({ key: config.browser_key, callback, libraries: 'places', loading: 'async', v: 'weekly', language: config.language, region: 'TH', auth_referrer_policy: 'origin' });
        const script = document.createElement('script'); script.src = url.href; script.async = true; script.nonce = node.nonce; script.referrerPolicy = 'strict-origin-when-cross-origin'; script.onerror = reject; document.head.append(script);
    });
    const fetchReviews = async mode => {
        button.disabled = true; status.textContent = config.labels.loading;
        try {
            // Let critical type assets finish before the first automatic POST.
            // The page and free Maps link remain available throughout.
            if (mode === 'auto' && document.fonts?.status === 'loading') await bounded(document.fonts.ready, 10000).catch(() => {});
            const response = await bounded(fetch(permitUrl.href, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf }, body: JSON.stringify({ mode, page_token: config.page_token }) }), 30000);
            const permit = response.ok ? await bounded(response.json(), 30000) : null;
            if (permit?.allowed !== true) throw new Error('PERMIT_DENIED');
            await bounded(loadSdk(), 12000);
            const { Place } = await window.google.maps.importLibrary('places');
            const place = new Place({ id: config.place_id, requestedLanguage: config.language, requestedRegion: 'TH' });
            await bounded(place.fetchFields({ fields: ['displayName', 'rating', 'userRatingCount', 'reviews', 'googleMapsURI'] }), 20000);
            render(place);
        } catch {
            panel.hidden = true; grid.replaceChildren(); controls.hidden = false;
            section.querySelector('.home-review-navigation')?.remove(); section.classList.remove('has-review-pages');
            status.textContent = config.labels.unavailable; button.hidden = true;
        } finally { button.disabled = false; }
    };
    const load = mode => loadPromise ??= fetchReviews(mode);
    button.addEventListener('click', () => { void load('manual'); });
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => { if (entries.some(entry => entry.isIntersecting)) { observer.disconnect(); void load('auto'); } }, { rootMargin: '0px' });
        observer.observe(section);
    } else { button.hidden = false; }
})();
</script>
