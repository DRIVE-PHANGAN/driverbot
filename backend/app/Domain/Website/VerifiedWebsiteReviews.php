<?php

namespace App\Domain\Website;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Operator-supplied verified content; never scrape or infer a review statistic. */
class VerifiedWebsiteReviews
{
    /** @return array{browser_key:string,place_id:string,language:string,permit_url?:string,page_token?:string}|null */
    public function browserWidgetConfiguration(Request $request): ?array
    {
        $key = config('website.places_reviews.browser_key');
        $place = config('website.places_reviews.place_id');
        $locale = $request->route('locale');
        // This opt-in enables only the browser UI Kit, never a server fetch,
        // copied review dataset, customer flow, or an arbitrary host/path.
        if (config('website.places_reviews.enabled') !== true || ! config('website.enabled') || $this->permitScope() === null
            || ! $request->isMethod('GET') || ! $request->routeIs('website.home')
            || $request->getSchemeAndHttpHost() !== WebsiteSettings::origin()
            || ! in_array($locale, ['en', 'ru', 'uk'], true)
            || ! is_string($key) || preg_match('/^AIza[A-Za-z0-9_-]{35}$/D', $key) !== 1
            || ! is_string($place) || preg_match('/^[A-Za-z0-9_-]{10,255}$/D', $place) !== 1) {
            return null;
        }

        $configuration = ['browser_key' => $key, 'place_id' => $place, 'language' => $locale];
        if (config('website.places_reviews.cards_enabled') === true) {
            try {
                $token = $request->attributes->get('website_review_page_token');
                if (! is_string($token)) {
                    $token = Crypt::encryptString(json_encode(['nonce' => Str::random(48), 'origin' => WebsiteSettings::origin(),
                        'locale' => $locale, 'expires' => now()->addMinutes(15)->getTimestamp(), 'period' => $this->permitPeriod()], JSON_THROW_ON_ERROR));
                    $request->attributes->set('website_review_page_token', $token);
                }
                $configuration['permit_url'] = route('website.reviews.permit', ['locale' => $locale]);
                $configuration['page_token'] = $token;
            } catch (Throwable) {
                return null;
            }
        }

        return $configuration;
    }

    /** One durable admission is consumed before one browser fetch; never refund retries. */
    public function permit(Request $request): JsonResponse
    {
        $deny = fn (string $reason): JsonResponse => $this->permitResponse(['allowed' => false, 'reason' => $reason]);
        $locale = $request->route('locale');
        $origin = WebsiteSettings::origin();
        $referer = parse_url((string) $request->headers->get('referer'));
        if (config('website.places_reviews.cards_enabled') !== true || config('website.places_reviews.enabled') !== true
            || config('website.enabled') !== true || ! $request->isMethod('POST')
            || ! $request->routeIs('website.reviews.permit') || ! in_array($locale, ['en', 'ru', 'uk'], true)
            || ! str_starts_with($origin, 'https://') || $request->getSchemeAndHttpHost() !== $origin
            || $request->headers->get('origin') !== $origin
            || ! is_array($referer) || ($referer['scheme'] ?? '') !== 'https'
            || ($referer['host'] ?? '') !== parse_url($origin, PHP_URL_HOST)
            || ($referer['port'] ?? 443) !== (parse_url($origin, PHP_URL_PORT) ?? 443)
            || rtrim($referer['path'] ?? '', '/') !== '/'.$locale
            || ! in_array($request->input('mode'), ['auto', 'manual'], true)) {
            return $deny('invalid_page');
        }
        $token = $request->input('page_token');
        if (! is_string($token) || strlen($token) > 4096) {
            return $deny('invalid_page');
        }
        try {
            $page = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($page) || ($page['origin'] ?? null) !== $origin || ($page['locale'] ?? null) !== $locale
                || ! is_int($page['expires'] ?? null) || $page['expires'] <= CarbonImmutable::now()->getTimestamp()
                || ($page['period'] ?? null) !== $this->permitPeriod()
                || ! is_string($page['nonce'] ?? null) || preg_match('/^[A-Za-z0-9]{48}$/D', $page['nonce']) !== 1) {
                return $deny('invalid_page');
            }
            $scope = $this->permitScope();
            if ($scope === null) {
                return $deny('unavailable');
            }
            // SQLite is only the isolated unit-test engine. Production fails closed.
            if (DB::getDriverName() !== 'pgsql' && ! app()->runningUnitTests()) {
                return $deny('unavailable');
            }
            $cap = $scope === 'test' ? 5 : 895;
            $period = $this->permitPeriod();
            $nonceHash = hash('sha256', $page['nonce']);
            $result = DB::transaction(function () use ($scope, $cap, $period, $nonceHash): array {
                DB::table('website_review_permits')->insertOrIgnore(['scope' => $scope, 'period' => $period,
                    'used' => 0, 'nonce_hashes' => '[]', 'updated_at' => now()]);
                $row = DB::table('website_review_permits')->where('scope', $scope)->where('period', $period)->lockForUpdate()->first();
                if ($row === null) {
                    return ['allowed' => false, 'reason' => 'unavailable'];
                }
                $hashes = json_decode($row->nonce_hashes, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($hashes) || ! array_is_list($hashes) || count($hashes) !== (int) $row->used
                    || count($hashes) > $cap || count(array_unique($hashes)) !== count($hashes)) {
                    return ['allowed' => false, 'reason' => 'unavailable'];
                }
                if (in_array($nonceHash, $hashes, true)) {
                    return ['allowed' => false, 'reason' => 'already_attempted'];
                }
                if ((int) $row->used >= $cap) {
                    return ['allowed' => false, 'reason' => 'monthly_limit'];
                }
                $hashes[] = $nonceHash;
                DB::table('website_review_permits')->where('scope', $scope)->where('period', $period)
                    ->update(['used' => count($hashes), 'nonce_hashes' => json_encode($hashes, JSON_THROW_ON_ERROR), 'updated_at' => now()]);

                return ['allowed' => true];
            }, 3);

            return $this->permitResponse($result);
        } catch (Throwable) {
            // Do not log request/token/key/provider output. Any storage fault denies admission.
            return $deny('unavailable');
        }
    }

    private function permitScope(): ?string
    {
        $scope = config('website.places_reviews.budget_scope');
        $preview = config('website.preview.enabled') === true;
        if ($scope === null) {
            return $preview ? 'test' : 'production';
        }

        return in_array($scope, ['test', 'production'], true) && ! ($preview && $scope === 'production') ? $scope : null;
    }

    private function permitPeriod(): string
    {
        return CarbonImmutable::now('America/Los_Angeles')->format('Y-m');
    }

    /** @param array<string, bool|string> $data */
    private function permitResponse(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function sourceUrl(): ?string
    {
        $value = config('website.review_source_url');

        return $this->url($value) ? $value : null;
    }

    /** @return array<string,mixed>|null */
    public function forLocale(string $locale): ?array
    {
        $data = config('website.verified_reviews');
        if (! is_array($data) || array_diff(array_keys($data), ['verified_at', 'source_url', 'rating', 'count', 'items']) !== []
            || ! $this->url($data['source_url'] ?? null) || ! $this->rating($data['rating'] ?? null)
            || ! is_int($data['count'] ?? null) || $data['count'] < 1 || $data['count'] > 1_000_000
            || ! is_string($data['verified_at'] ?? null) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $data['verified_at'])) {
            return null;
        }
        try {
            $verified = CarbonImmutable::parse($data['verified_at']);
            if ($verified->isFuture() || $verified->format('Y-m-d\TH:i:sP') !== str_replace('Z', '+00:00', $data['verified_at'])) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        $items = $data['items'] ?? [];
        if (! is_array($items) || ! array_is_list($items) || count($items) > min(6, $data['count'])) {
            return null;
        }
        $localized = [];
        foreach ($items as $item) {
            if (! is_array($item) || array_diff(array_keys($item), ['author', 'rating', 'text', 'source_url']) !== []
                || ! $this->text($item['author'] ?? null, 100) || ! $this->rating($item['rating'] ?? null)
                || ! is_array($item['text'] ?? null) || array_diff(array_keys($item['text']), ['en', 'ru', 'uk']) !== []
                || (($item['source_url'] ?? null) !== null && ! $this->url($item['source_url']))) {
                return null;
            }
            foreach ($item['text'] as $text) {
                if (! $this->text($text, 1000)) {
                    return null;
                }
            }
            if (isset($item['text'][$locale])) {
                $localized[] = ['author' => $item['author'], 'rating' => (float) $item['rating'], 'text' => $item['text'][$locale], 'source_url' => $item['source_url'] ?? null];
            }
        }

        return ['verified_at' => $verified->toIso8601String(), 'source_url' => $data['source_url'], 'rating' => (float) $data['rating'], 'count' => $data['count'], 'items' => $localized];
    }

    private function url(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 2000 || preg_match('/[\x00-\x20\x7F]/', $value)) {
            return false;
        }
        $url = parse_url($value);
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
            return false;
        }
        if (($url['host'] ?? null) === 'maps.app.goo.gl') {
            return preg_match('~^/[A-Za-z0-9]+$~D', $url['path'] ?? '') === 1 && ! isset($url['query']) && ! isset($url['fragment']);
        }

        // Fixed Google Maps host/path: source profiles and their review deep
        // links are allowed; arbitrary Google redirect URLs are excluded.
        return ($url['host'] ?? null) === 'www.google.com'
            && (($url['path'] ?? '') === '/maps' || str_starts_with($url['path'] ?? '', '/maps/'));
    }

    private function rating(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 5;
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && mb_check_encoding($value, 'UTF-8') && trim($value) !== '' && mb_strlen($value) <= $max
            && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)
            && ! preg_match('/\[(?:question|answer|review|author|name|placeholder|вопрос|питання|need:[^\]]*)\]/iu', $value);
    }
}
