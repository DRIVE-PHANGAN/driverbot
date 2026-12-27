{{-- New public design (WEBSITE_DESIGN=v2): same pages and data as the classic layout, new header and footer. --}}
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $v = fn ($key, $replace = []) => __('website_v2.'.$key, $replace, $locale);
    $navLink = fn ($key) => $navigation[$key] ?? match ($key) {
        'how-it-works' => route('website.how-it-works', ['locale' => $locale]),
        'island-guide' => route('website.island-guide', ['locale' => $locale]),
        default => $navigation['home'],
    };
    $v2Nav = [
        'home' => $v('nav_home'),
        'scooters' => $v('nav_scooters'),
        'cars' => $v('nav_cars'),
        'island-guide' => $v('nav_guide'),
        'terms' => $v('nav_how'),
        'contact' => $v('nav_contact'),
    ];
    $currentUrl = request()->url();
    $languageNames = ['en' => ['EN', 'English'], 'ru' => ['RU', 'Русский'], 'uk' => ['UA', 'Українська']];
    $customerAuth = $website['customer_auth'] ?? [];
    $analytics = app(\App\Domain\Website\WebsiteAnalytics::class)->configuration(request());
    $sourcePage = View::hasSection('source-page') ? trim(View::getSection('source-page')) : '';
    $bodyClasses = array_filter([
        'design-v2',
        $sourcePage !== '' ? 'source-page source-page-'.$sourcePage : null,
        View::hasSection('v2-body-class') ? trim(View::getSection('v2-body-class')) : null,
    ]);
    $theme = app(\App\Domain\Website\WebsiteTheme::class)->current();
    $themeFonts = \App\Domain\Website\WebsiteTheme::fontsUrl($theme);
    $themeCss = \App\Domain\Website\WebsiteTheme::css($theme);
    $themeAttributes = \App\Domain\Website\WebsiteTheme::htmlAttributes($theme);
    $previewOrigin = \App\Domain\Website\WebsiteThemePreview::requested(request()) ? \App\Domain\Website\WebsiteThemePreview::adminOrigin() : null;
    // Pictures the owner can replace in the admin ("Website design" → "Website images"), with the built-in files as fallback.
    $images = app(\App\Domain\Website\WebsiteImages::class);
    $footerSlot = $images->footerSlot(View::hasSection('v2-footer-page') ? trim(View::getSection('v2-footer-page')) : ($sourcePage !== '' ? $sourcePage : 'other'));
    // Phone booking bar: a vehicle page books on the page itself, other pages lead to the ride choice on the home page.
    $barBookUrl = View::hasSection('v2-book-url') ? trim(View::getSection('v2-book-url')) : $navigation['home'].'#dates';
    $barTelegram = $website['contacts']['telegram'] ?? null;
    $barWhatsapp = $website['contacts']['whatsapp'] ?? null;
@endphp
<!DOCTYPE html>
<html lang="{{ $locale }}"{!! $themeAttributes !!}>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="{{ $theme['bg'] }}">
    @include('website.partials.head-meta')
    {{-- Fetch the fonts straight away, so headings appear in their own font rather than changing after load. --}}
    <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
    @if ($theme['display'] === 'Anton')
        <link rel="preload" href="/website/fonts/Anton-Regular.woff2" as="font" type="font/woff2" crossorigin>
    @endif
    {{-- Vehicle card fonts: names and chips (Rajdhani), buttons (Outfit). --}}
    <link rel="preload" href="/website/fonts/Rajdhani-Bold.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/website/fonts/Outfit-Variable.woff2" as="font" type="font/woff2" crossorigin>
    @vite(['resources/css/website.css', 'resources/css/website-v2.css', 'resources/js/website/app.ts', 'resources/js/website/v2.ts'])
    @if ($themeFonts)
        <link rel="stylesheet" href="{{ $themeFonts }}">
    @endif
    <style nonce="{{ Vite::cspNonce() }}" data-website-theme>{!! $themeCss !!}</style>
    @if ($analytics)
        <script type="application/json" data-website-analytics nonce="{{ Vite::cspNonce() }}">{!! json_encode($analytics, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif
</head>
<body class="{{ implode(' ', $bodyClasses) }}" data-source-page="{{ $sourcePage }}" data-website data-design="v2" @if ($previewOrigin) data-design-preview-origin="{{ $previewOrigin }}" @endif data-analytics-enabled="{{ $analytics ? 'true' : 'false' }}" data-locale="{{ $locale }}" data-today-date="{{ $website['today_date'] ?? '' }}" data-earliest-pickup-date="{{ $website['earliest_pickup_date'] ?? '' }}">
    <a class="skip-link" href="#main">{{ $t('skip') }}</a>
    @if (!empty($websiteDesignPreview) && empty($previewOrigin))
        <div class="v2-design-preview-bar" role="status" data-design-preview-bar>{{ $t('design_preview_banner') }} <a href="{{ $websiteDesignPreviewExit ?? '/'.$locale.'/design-preview/exit' }}">{{ $t('design_preview_exit') }}</a></div>
    @endif
    @if ($website['demo'])<div class="demo-notice" role="note">{{ $t('demo') }}</div>@endif
    <header class="v2-scope v2-hdr" data-v2-header>
        <div class="v2-wrap">
            <a class="v2-brand" href="{{ $navigation['home'] }}" aria-label="{{ $website['name'] }}"><img class="v2-brand-logo" src="{{ $images->src('logo', 'card') }}" srcset="{{ $images->src('logo', 'card') }} 2x, {{ $images->src('logo') }} 3x" alt="Drive Phangan" width="292" height="77"></a>
            <nav class="v2-nav" aria-label="{{ $v('menu') }}">
                @foreach ($v2Nav as $key => $label)
                    <a href="{{ $navLink($key) }}" @if($currentUrl === $navLink($key)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            <div class="v2-langs" data-v2-langs>
                <button type="button" class="v2-lang-toggle" aria-haspopup="true" aria-expanded="false" aria-controls="v2-lang-menu" aria-label="{{ $v('language') }}" data-v2-lang-toggle><svg class="v2-lang-globe" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.6 3.8 5.6 3.8 9s-1.3 6.4-3.8 9c-2.5-2.6-3.8-5.6-3.8-9S9.5 5.6 12 3z"/></svg><span>{{ $languageNames[$locale][0] ?? strtoupper($locale) }}</span><svg class="v2-lang-chev" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></button>
                <nav class="v2-lang-menu" id="v2-lang-menu" aria-label="{{ $t('language') }}" hidden>
                    @foreach ($languages as $language)
                        <a lang="{{ $language['locale'] }}" hreflang="{{ $language['locale'] }}" href="{{ $language['url'] }}" @if($language['locale'] === $locale) aria-current="true" @endif><b>{{ $languageNames[$language['locale']][0] ?? $language['locale'] }}</b><span>{{ $languageNames[$language['locale']][1] ?? $language['locale'] }}</span><svg class="v2-lang-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12.5l5 5L20 6.5"/></svg></a>
                    @endforeach
                </nav>
            </div>
            @if($customerAuth['enabled'] ?? false)
                <a class="v2-btn v2-btn--glass v2-hdr-account" href="{{ ($customerAuth['authenticated'] ?? false) ? $customerAuth['account_url'] : $customerAuth['login_url'] }}">{{ $v(($customerAuth['authenticated'] ?? false) ? 'account' : 'login') }}</a>
            @endif
            <a class="v2-btn v2-btn--primary" href="{{ $navigation['contact'] }}">{{ $v('talk') }}</a>
            <button type="button" class="v2-menu-btn" aria-controls="v2-mnav" aria-expanded="false" aria-label="{{ $v('menu') }}" data-v2-menu-toggle><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
        </div>
    </header>
    <nav class="v2-scope v2-mnav" id="v2-mnav" aria-label="{{ $v('menu') }}" hidden>
        @foreach ($v2Nav as $key => $label)
            <a href="{{ $navLink($key) }}" @if($currentUrl === $navLink($key)) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
        @if($customerAuth['enabled'] ?? false)
            <a href="{{ ($customerAuth['authenticated'] ?? false) ? $customerAuth['account_url'] : $customerAuth['login_url'] }}">{{ $v(($customerAuth['authenticated'] ?? false) ? 'account' : 'login') }}</a>
        @endif
    </nav>
    <main id="main" class="v2-page">@yield('content')</main>
    <footer class="v2-scope v2-ftr">
        <picture><source media="(max-width:760px)" srcset="{{ $images->src($footerSlot, 'card') }}"><img class="v2-ftr-bg" src="{{ $images->src($footerSlot) }}" alt="" loading="lazy"></picture>
        <div class="v2-wrap">
            <div class="v2-ftr-cta">
                <div class="v2-cta-text">
                    <p class="v2-kicker">{{ $v('cta_k') }}</p>
                    <h2 class="v2-h2"><span class="v2-cta-line">{{ $v('cta_h1') }}</span><br><span>{{ $v('cta_h2') }}</span></h2>
                    <div class="v2-btns v2-cta-btns">
                        <a class="v2-btn v2-btn--glass" href="{{ $navigation['cars'] }}"><span>{{ $v('cta_cars') }}</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                        <a class="v2-btn v2-btn--glass" href="{{ $navigation['scooters'] }}"><span>{{ $v('cta_scooters') }}</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></a>
                    </div>
                </div>
            </div>
        </div>
        <div class="v2-ftr-bar"><div class="v2-wrap">
            <div class="v2-ftr-grid">
                <a class="v2-brand" href="{{ $navigation['home'] }}" aria-label="{{ $website['name'] }}"><img class="v2-brand-logo" src="{{ $images->src('logo', 'card') }}" srcset="{{ $images->src('logo', 'card') }} 2x, {{ $images->src('logo') }} 3x" alt="Drive Phangan" width="292" height="77" loading="lazy"></a>
                <nav aria-label="{{ $t('menu') }}">
                    @foreach ($v2Nav as $key => $label)
                        <a href="{{ $navLink($key) }}">{{ $label }}</a>
                    @endforeach
                </nav>
                <address>{{ $website['business']['address'] ?? '' ?: '30/16, Tambon Ban Tai, Koh Phangan, Surat Thani 84280' }}</address>
            </div>
            <div class="v2-ftr-bottom">
                <span>© {{ date('Y') }} {{ $website['business']['legal_name'] ?? '' ?: 'Drive Phangan' }}</span>
                <span class="v2-ftr-legal"><a href="{{ $navigation['terms'] }}">{{ $t('terms') }}</a> · <a href="{{ $navigation['privacy'] }}">{{ $t('privacy') }}</a></span>
                @if(!empty($website['footer_note']))<span class="cms-plain-text">{{ $website['footer_note'] }}</span>@endif
            </div>
        </div></div>
    </footer>
    {{-- Shown only on phones and only when "Phone booking bar" is on in the admin "Website design" panel. --}}
    <nav class="v2-scope v2-mbar" aria-label="{{ $v('bar_label') }}" data-v2-mbar>
        <a class="v2-mbar-book" href="{{ $barBookUrl }}" data-v2-mbar-book><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg><span>{{ $v('bar_book') }}</span></a>
        @if ($barTelegram)
            <a class="v2-mbar-chat" href="{{ $barTelegram }}" rel="noopener noreferrer"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 2 11 13"/><path d="M22 2 15 22l-4-9-9-4z"/></svg><span>Telegram</span></a>
        @endif
        @if ($barWhatsapp)
            <a class="v2-mbar-chat" href="{{ $barWhatsapp }}" rel="noopener noreferrer"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-12.4 7.4L3 21l2.1-5.5A8.4 8.4 0 1 1 21 11.5z"/></svg><span>WhatsApp</span></a>
        @endif
    </nav>
</body>
</html>
