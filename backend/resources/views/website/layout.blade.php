<!DOCTYPE html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#090a0b">
    <title>{{ $seo['title'] }}</title>
    <meta name="description" content="{{ $seo['description'] }}">
    <meta name="robots" content="{{ $seo['robots'] }}">
    <link rel="canonical" href="{{ $seo['canonical'] }}">
    @foreach ($seo['hreflang'] as $alternate)
        <link rel="alternate" hreflang="{{ $alternate['locale'] }}" href="{{ $alternate['url'] }}">
    @endforeach
    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $seo['title'] }}">
    <meta property="og:description" content="{{ $seo['description'] }}">
    <meta property="og:url" content="{{ $seo['canonical'] }}">
    @if ($seo['og_image'])<meta property="og:image" content="{{ $seo['og_image'] }}">@endif
    @foreach ($seo['json_ld'] as $schema)
        <script type="application/ld+json" nonce="{{ Vite::cspNonce() }}">{!! json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    @endforeach
    @vite(['resources/css/website.css', 'resources/js/website/app.ts'])
    @php
        $analytics = app(\App\Domain\Website\WebsiteAnalytics::class)->configuration(request());
    @endphp
    @if ($analytics)
        <script type="application/json" data-website-analytics nonce="{{ Vite::cspNonce() }}">{!! json_encode($analytics, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
    @endif
</head>
@php
    $t = fn ($key, $replace = []) => __('website.'.$key, $replace, $locale);
    $navLink = fn ($key) => $navigation[$key] ?? match ($key) {
        'how-it-works' => route('website.how-it-works', ['locale' => $locale]),
        'island-guide' => route('website.island-guide', ['locale' => $locale]),
        default => $navigation['home'],
    };
@endphp
<body @if(View::hasSection('source-page')) class="source-page source-page-@yield('source-page') {{ View::hasSection('source-header-overlay') ? 'source-header-overlay' : '' }}" @endif data-source-page="@yield('source-page', '')" data-website data-analytics-enabled="{{ $analytics ? 'true' : 'false' }}" data-locale="{{ $locale }}" data-today-date="{{ $website['today_date'] ?? '' }}" data-earliest-pickup-date="{{ $website['earliest_pickup_date'] ?? '' }}">
    <a class="skip-link" href="#main">{{ $t('skip') }}</a>
    @if ($website['demo'])<div class="demo-notice" role="note">{{ $t('demo') }}</div>@endif
    <header class="site-header">
        <div class="container header-inner">
            <a class="brand" href="{{ $navigation['home'] }}" aria-label="{{ $website['name'] }}">
                <img src="/website/images/brand-mark.webp" alt="" width="72" height="72">
                <img src="/website/images/brand-word.webp" alt="Drive Phangan" width="190" height="68">
            </a>
            <button class="menu-toggle button button-outline" type="button" data-menu-toggle aria-expanded="false" aria-controls="site-navigation">{{ $t('menu') }}</button>
            <nav class="primary-nav" id="site-navigation" aria-label="{{ $t('menu') }}">
                @foreach (array_filter($website['navigation_order'] ?? ['home', 'scooters', 'cars'], fn ($key) => !in_array($key, ['terms', 'privacy'], true)) as $key)
                    <a href="{{ $navLink($key) }}" @if(request()->url() === $navLink($key)) aria-current="page" @endif>{{ $t(['how-it-works' => 'nav_how', 'island-guide' => 'nav_island'][$key] ?? (in_array($key, ['terms', 'privacy'], true) ? $key : 'nav_'.$key)) }}</a>
                @endforeach
                @unless(array_key_exists('navigation_order', $website))
                    <a href="{{ $navLink('island-guide') }}" @if(request()->url() === $navLink('island-guide')) aria-current="page" @endif>{{ $t('nav_island') }}</a>
                    <a href="{{ $navLink('how-it-works') }}" @if(request()->url() === $navLink('how-it-works')) aria-current="page" @endif>{{ $t('nav_how') }}</a>
                    <a href="{{ $navigation['contact'] }}">{{ $t('nav_contact') }}</a>
                @endunless
            </nav>
            <div class="header-actions">
                <div class="header-action-links">
                <a class="button button-outline header-contact" href="{{ $navigation['contact'] }}">{{ $t('talk') }}</a>
                @if($website['customer_auth']['enabled'] ?? false)
                    <a class="button button-outline header-account" href="{{ ($website['customer_auth']['authenticated'] ?? false) ? $website['customer_auth']['account_url'] : $website['customer_auth']['login_url'] }}">{{ __('customer_auth.'.(($website['customer_auth']['authenticated'] ?? false) ? 'nav_account' : 'nav_login'), [], $locale) }}</a>
                @endif
                </div>
                <nav class="language-nav" aria-label="{{ $t('language') }}">
                    @foreach ($languages as $language)
                        <a lang="{{ $language['locale'] }}" hreflang="{{ $language['locale'] }}" href="{{ $language['url'] }}" @if($language['locale'] === $locale) aria-current="true" @endif>{{ ['en' => 'EN', 'ru' => 'RU', 'uk' => 'UA'][$language['locale']] }}</a>
                    @endforeach
                </nav>
            </div>
            <img class="header-robot" src="/website/images/original-header-robot.webp" width="108" height="106" alt="">
        </div>
    </header>
    <main id="main">@yield('content')</main>
    @unless (View::hasSection('no-contact'))
        <section class="contact-banner" aria-labelledby="contact-heading" data-source-section="contact-cta">
            <div class="container contact-inner">
                <p class="eyebrow">{{ $t('contact_kicker') }}</p>
                <h2 id="contact-heading">{{ $t('contact_title') }}</h2>
                <p>{{ $t('contact_body') }}</p>
                @include('website.partials.contacts')
                @if(View::getSection('source-page') === 'home')
                    <img class="contact-robot contact-robot-phone" src="/website/images/original-home-footer-phone.webp" width="180" height="308" alt="" loading="lazy">
                    <img class="contact-robot contact-robot-reader" src="/website/images/original-home-footer-reader.webp" width="240" height="353" alt="" loading="lazy">
                @endif
            </div>
        </section>
    @endunless
    <footer class="site-footer container">
        <a class="brand footer-brand" href="{{ $navigation['home'] }}" aria-label="{{ $website['name'] }}"><img src="/website/images/brand-mark.webp" alt="" width="64" height="64" loading="lazy"><img src="/website/images/brand-word.webp" alt="Drive Phangan" width="180" height="64" loading="lazy"></a>
        <nav class="footer-nav" aria-label="{{ $t('menu') }}">
            @foreach (array_filter($website['navigation_order'] ?? ['home', 'scooters', 'cars', 'island-guide', 'how-it-works', 'contact'], fn ($key) => !in_array($key, ['terms', 'privacy'], true)) as $key)
                <a href="{{ $navLink($key) }}" @if(request()->url() === $navLink($key)) aria-current="page" @endif>{{ $t(['how-it-works' => 'nav_how', 'island-guide' => 'nav_island'][$key] ?? 'nav_'.$key) }}</a>
            @endforeach
        </nav>
        <nav class="footer-legal" aria-label="{{ $t('legal') }}"><a href="{{ $navigation['terms'] }}">{{ $t('terms') }}</a><a href="{{ $navigation['privacy'] }}">{{ $t('privacy') }}</a></nav>
        @if(!empty($website['business']))
            <div class="footer-business">
                @foreach(['legal_name', 'address', 'telephone'] as $field)
                    @if(!empty($website['business'][$field]))
                        <p>{{ $website['business'][$field] }}</p>
                    @endif
                @endforeach
            </div>
        @endif
        @if(!empty($website['footer_note']))
            <p class="cms-plain-text">{{ $website['footer_note'] }}</p>
        @endif
        <small>© {{ date('Y') }} {{ $t('copyright') }}</small>
    </footer>
</body>
</html>
