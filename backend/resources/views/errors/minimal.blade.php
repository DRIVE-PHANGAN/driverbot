@php
    $candidateLocale = request()->route('locale') ?: request()->segment(1);
    $errorLocale = in_array($candidateLocale, ['en', 'ru', 'uk'], true) ? $candidateLocale : 'en';
    $titles = [
        'en' => ['401' => 'Sign in required', '402' => 'Page unavailable', '403' => 'Access denied', '404' => 'Page not found', '419' => 'Page expired', '429' => 'Too many requests', '500' => 'Server error', '503' => 'Temporarily unavailable'],
        'ru' => ['401' => 'Требуется вход', '402' => 'Страница недоступна', '403' => 'Доступ запрещён', '404' => 'Страница не найдена', '419' => 'Срок действия страницы истёк', '429' => 'Слишком много запросов', '500' => 'Ошибка сервера', '503' => 'Временно недоступно'],
        'uk' => ['401' => 'Потрібно увійти', '402' => 'Сторінка недоступна', '403' => 'Доступ заборонено', '404' => 'Сторінку не знайдено', '419' => 'Термін дії сторінки минув', '429' => 'Забагато запитів', '500' => 'Помилка сервера', '503' => 'Тимчасово недоступно'],
    ];
    $errorCode = trim($__env->yieldContent('code'));
    $errorCode = array_key_exists($errorCode, $titles['en']) ? $errorCode : '500';
    $errorTitle = $titles[$errorLocale][$errorCode];
    $description = [
        'en' => 'You can return to the home page.',
        'ru' => 'Можно вернуться на главную.',
        'uk' => 'Можна повернутися на головну.',
    ][$errorLocale];

    // Only configured origins are used. Never trust Referer or return/query URLs.
    $configuredOrigin = static function ($value): ?string {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_URL)) {
            return null;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    };
    $publicOrigin = config('website.enabled') ? $configuredOrigin(config('website.url')) : null;
    $homeUrl = $publicOrigin ? $publicOrigin.'/'.$errorLocale : (($configuredOrigin(config('app.url')) ?? '').'/');

    // Error rendering must also work if Vite's manifest/assets are unavailable.
    // Read one existing CSS entry, allow only a relative bundle filename, and
    // otherwise retain a plain semantic document without inline-style fallback.
    $stylesheet = null;
    try {
        $manifestPath = public_path('build/manifest.json');
        if (is_readable($manifestPath)) {
            $manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
            $css = $manifest['resources/css/website.css']['file'] ?? null;
            if (is_string($css) && preg_match('/\Aassets\/[A-Za-z0-9][A-Za-z0-9._-]*\.css\z/', $css)
                && is_file(public_path('build/'.$css))) {
                $stylesheet = '/build/'.$css;
            }
        }
    } catch (\Throwable) {
        // A broken asset build must not recursively break the error response.
    }
@endphp
<!DOCTYPE html>
<html lang="{{ $errorLocale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $errorCode }} · {{ $errorTitle }} | Drive Phangan</title>
    @if ($stylesheet)<link rel="stylesheet" href="{{ $stylesheet }}">@endif
</head>
<body class="information-page" data-website data-locale="{{ $errorLocale }}">
    <main class="container policy-page" id="main">
        <section class="empty-state" aria-labelledby="error-title">
            <p class="eyebrow">Drive Phangan · {{ $errorCode }}</p>
            <h1 class="page-title" id="error-title">{{ $errorTitle }}</h1>
            <p>{{ $description }}</p>
            <nav class="hero-buttons" aria-label="{{ __('website.menu', [], $errorLocale) }}">
                <a class="button button-primary" href="{{ $homeUrl }}">{{ __('website.nav_home', [], $errorLocale) }}</a>
                @if ($publicOrigin)
                    <a class="button button-outline" href="{{ $publicOrigin }}/{{ $errorLocale }}/scooters">{{ __('website.nav_scooters', [], $errorLocale) }}</a>
                    <a class="button button-outline" href="{{ $publicOrigin }}/{{ $errorLocale }}/cars">{{ __('website.nav_cars', [], $errorLocale) }}</a>
                @endif
            </nav>
        </section>
    </main>
</body>
</html>
