<?php

namespace Tests\Feature;

use App\Domain\Website\VerifiedWebsiteReviews;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VerifiedWebsiteReviewsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-11-05T12:00:00Z');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_missing_configuration_has_no_invented_review_summary(): void
    {
        config(['website.verified_reviews' => null]);
        $this->assertNull(app(VerifiedWebsiteReviews::class)->forLocale('en'));
        $this->assertStringStartsWith('https://www.google.com/maps/place/DRIVE+PHANGAN/', app(VerifiedWebsiteReviews::class)->sourceUrl());
        config(['website.review_source_url' => 'https://attacker.invalid/maps']);
        $this->assertNull(app(VerifiedWebsiteReviews::class)->sourceUrl());
    }

    public function test_verified_content_keeps_only_supplied_locale_quotes_and_safe_source(): void
    {
        config(['website.verified_reviews' => self::valid()]);
        $english = app(VerifiedWebsiteReviews::class)->forLocale('en');
        $this->assertSame(4.2, $english['rating']);
        $this->assertSame(3, $english['count']);
        $this->assertSame('Synthetic supplied quote', $english['items'][0]['text']);
        $this->assertSame([], app(VerifiedWebsiteReviews::class)->forLocale('uk')['items']);
        config(['website.verified_reviews' => array_replace(self::valid(), ['source_url' => 'https://www.google.com/maps/place/Synthetic/data=!1m2!3m1?entry=ttu'])]);
        $this->assertNotNull(app(VerifiedWebsiteReviews::class)->forLocale('en'));
    }

    public function test_fractional_verified_ratings_render_truthfully_through_the_actual_page_without_five_star_substitution(): void
    {
        $this->withoutVite();
        Http::preventStrayRequests();
        $data = self::valid();
        $data['rating'] = 3.2;
        $data['items'][0]['rating'] = 4.5;
        config(['website.enabled' => true, 'website.domain' => null, 'website.cms.enabled' => false, 'website.preview.enabled' => false,
            'customer_auth.enabled' => false, 'website.verified_reviews' => $data]);
        $this->get('/en')->assertOk()->assertSee('3.2')->assertSee('4.5')
            ->assertSee('Synthetic supplied quote')->assertDontSee('★★★★★')->assertDontSee('★★★★')
            ->assertViewHas('website', fn ($site) => $site['reviews']['rating'] === 3.2 && $site['reviews']['items'][0]['rating'] === 4.5);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_or_placeholder_content_is_rejected_as_a_whole(mixed $data): void
    {
        config(['website.verified_reviews' => $data]);
        $this->assertNull(app(VerifiedWebsiteReviews::class)->forLocale('en'));
    }

    public static function invalidConfigurations(): iterable
    {
        yield 'missing verification' => [array_diff_key(self::valid(), ['verified_at' => true])];
        foreach (['rating' => [-1, 5.1, '5', INF], 'count' => [0, -1, '141', 2.5],
            'verified_at' => ['2026-12-01T00:00:00Z', '2026-02-30T00:00:00Z', '2026-11-04T12:00:60Z', 'yesterday'],
            'source_url' => ['http://maps.app.goo.gl/Synthetic', 'https://maps.app.goo.gl.attacker.invalid/Synthetic', 'javascript:alert(1)', 'https://t.me/synthetic', 'https://www.google.com/url?q=https://attacker.invalid', 'https://www.google.com@attacker.invalid/maps', 'https://www.google.com:444/maps']] as $key => $values) {
            foreach ($values as $index => $value) {
                yield $key.$index => [array_replace(self::valid(), [$key => $value])];
            }
        }
        yield 'unknown summary field' => [self::valid() + ['unverified' => true]];
        yield 'non-list items' => [array_replace(self::valid(), ['items' => ['key' => self::valid()['items'][0]]])];
        yield 'too many items' => [array_replace(self::valid(), ['items' => array_fill(0, 7, self::valid()['items'][0])])];
        yield 'quotes exceed review count' => [array_replace(self::valid(), ['count' => 1, 'items' => array_fill(0, 2, self::valid()['items'][0])])];
        foreach (['author' => '[Author]', 'rating' => 6, 'text' => ['en' => '[Review]'], 'source_url' => 'https://attacker.invalid'] as $key => $value) {
            $data = self::valid();
            $data['items'][0][$key] = $value;
            yield 'item '.$key => [$data];
        }
    }

    private static function valid(): array
    {
        return ['verified_at' => '2026-11-04T12:00:00Z', 'source_url' => 'https://maps.app.goo.gl/SyntheticSource', 'rating' => 4.2, 'count' => 3,
            'items' => [['author' => 'Synthetic reviewer', 'rating' => 4, 'text' => ['en' => 'Synthetic supplied quote'], 'source_url' => null]]];
    }
}
