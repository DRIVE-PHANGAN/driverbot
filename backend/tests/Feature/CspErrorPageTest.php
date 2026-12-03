<?php

namespace Tests\Feature;

use App\Domain\Bookings\Data\BookingActor;
use App\Domain\Bookings\Data\CreateBookingData;
use App\Domain\Bookings\Enums\BookingSource;
use App\Domain\Bookings\Enums\BookingStatus;
use App\Domain\Bookings\Services\BookingService;
use App\Domain\Pricing\Enums\PricingTier;
use App\Models\Customer;
use App\Models\PricingSeason;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\PricingCalendarSetup;
use Tests\TestCase;

class CspErrorPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->app->instance('env', 'production');
        config([
            'app.debug' => false,
            'app.url' => 'https://admin.example.invalid',
            'security.csp.enabled' => true,
            'website.enabled' => true,
            'website.url' => 'https://rent.example.invalid',
            'website.domain' => null,
            'website.demo' => false,
            'website.indexable' => true,
            'website.preview.enabled' => false,
            'customer_auth.enabled' => false,
        ]);
        $this->assertFileExists(public_path('build/manifest.json'));

        // Root may mount the proposal in the isolated test app, without
        // temporarily swapping any SOURCE view or touching its retained build.
        $candidateViews = getenv('C06_ERROR_VIEW_ROOT');
        if (is_string($candidateViews) && $candidateViews !== '') {
            $this->assertFileExists($candidateViews.'/errors/minimal.blade.php');
            config()->set('view.paths', [$candidateViews, ...config('view.paths')]);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function locales(): iterable
    {
        yield 'English' => ['en', 'Page not found'];
        yield 'Russian' => ['ru', 'Страница не найдена'];
        yield 'Ukrainian' => ['uk', 'Сторінку не знайдено'];
    }

    #[DataProvider('locales')]
    public function test_actual_private_404_is_localized_csp_clean_and_private(string $locale, string $title): void
    {
        $reference = '00000000-0000-4000-8000-000000000000';
        $response = $this->get('https://rent.example.invalid/'.$locale.'/requests/'.$reference)
            ->assertNotFound()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $xpath = $this->assertSafeDocument($response, $locale, '404');
        $this->assertStringContainsString($title, $response->getContent());
        $this->assertStringNotContainsString($reference, $response->getContent());
        $this->assertSame(3, $xpath->query('//nav//a')->length);
        foreach (['', '/scooters', '/cars'] as $index => $path) {
            $this->assertSame('https://rent.example.invalid/'.$locale.$path, $xpath->query('//nav//a')->item($index)->getAttribute('href'));
        }

        // This is the real current CSS manifest/file, not withoutVite or an
        // asset-output mock that could hide the production-only CSP failure.
        $manifest = json_decode(file_get_contents(public_path('build/manifest.json')), true, 512, JSON_THROW_ON_ERROR);
        $css = $manifest['resources/css/website.css']['file'];
        $this->assertFileExists(public_path('build/'.$css));
        $styles = $xpath->query('//link[@rel="stylesheet"]');
        $this->assertSame(1, $styles->length);
        $this->assertSame('/build/'.$css, $styles->item(0)->getAttribute('href'));
    }

    /** @return iterable<string, array{int}> */
    public static function otherCodes(): iterable
    {
        foreach ([401, 402, 403, 419, 429, 500, 503] as $code) {
            yield (string) $code => [$code];
        }
    }

    #[DataProvider('otherCodes')]
    public function test_actual_exception_renderer_uses_the_same_safe_base_for_the_error_family(int $code): void
    {
        Route::get('/en/__synthetic_error/'.$code, static function () use ($code): never {
            if ($code === 500) {
                throw new RuntimeException('SYNTHETIC-PRIVATE-EXCEPTION-DETAILS');
            }

            abort($code, 'SYNTHETIC-PRIVATE-EXCEPTION-DETAILS');
        });
        $response = $this->get('https://rent.example.invalid/en/__synthetic_error/'.$code)->assertStatus($code);
        $this->assertSafeDocument($response, 'en', (string) $code);
        $response->assertDontSee('SYNTHETIC-PRIVATE-EXCEPTION-DETAILS');
    }

    public function test_missing_and_unowned_private_requests_have_identical_html(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-06 12:00:00', 'Asia/Bangkok'));
        app(DatabaseSeeder::class)->run();
        $admin = User::factory()->create(['role' => 'full_admin', 'is_active' => true]);
        PricingCalendarSetup::activate($admin);
        $vehicle = Vehicle::factory()->create(['name' => 'SYNTHETIC-PRIVATE-VEHICLE']);
        foreach (PricingSeason::all() as $season) {
            foreach (PricingTier::cases() as $tier) {
                $vehicle->priceTiers()->create([
                    'pricing_season_id' => $season->id, 'tier_key' => $tier->value,
                    'min_days' => $tier->minimumDays(), 'max_days' => $tier->maximumDays(),
                    'anchor_days' => $tier->anchorDays(), 'package_total' => 300 * $tier->anchorDays(),
                    'daily_rate' => '300.000000', 'currency' => 'THB', 'is_active' => true,
                ]);
            }
        }
        $booking = app(BookingService::class)->create(new CreateBookingData(
            customerId: Customer::factory()->create()->id,
            vehicleId: $vehicle->id,
            startsOn: '2026-11-10',
            endsOn: '2026-11-13',
            source: BookingSource::AdminManual,
            initialStatus: BookingStatus::Pending,
            pickupTime: '12:00',
            returnTime: '12:00',
            clientComment: 'SYNTHETIC-PRIVATE-COMMENT',
        ), BookingActor::admin($admin->id));
        $this->assertSame(BookingStatus::Pending, $booking->bookingStatus());
        $this->assertTrue($booking->priceSnapshots()->exists());
        $missing = $this->get('https://rent.example.invalid/en/requests/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $unowned = $this->get('https://rent.example.invalid/en/requests/'.$booking->public_id)->assertNotFound();
        foreach ([$missing, $unowned] as $response) {
            $response->assertHeader('Cache-Control', 'no-store, private')
                ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
                ->assertHeader('Referrer-Policy', 'no-referrer')
                ->assertDontSee('SYNTHETIC-PRIVATE-VEHICLE')
                ->assertDontSee('SYNTHETIC-PRIVATE-COMMENT')
                ->assertDontSee($booking->public_id);
        }
        $this->assertSame($missing->getContent(), $unowned->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function unavailableAssets(): iterable
    {
        yield 'missing manifest' => ['missing'];
        yield 'invalid JSON' => ['invalid'];
        yield 'missing stylesheet file' => ['absent'];
        yield 'hostile nonlocal stylesheet URL' => ['hostile'];
    }

    #[DataProvider('unavailableAssets')]
    public function test_broken_assets_leave_a_safe_semantic_500_without_vite_recursion(string $case): void
    {
        Storage::fake('csp-error-public');
        $public = Storage::disk('csp-error-public')->path('');
        if ($case !== 'missing') {
            Storage::disk('csp-error-public')->put('build/manifest.json', $case === 'invalid' ? '{' : json_encode([
                'resources/css/website.css' => ['file' => $case === 'hostile' ? 'https://attacker.invalid/error.css' : 'assets/not-present.css'],
            ], JSON_THROW_ON_ERROR));
        }
        $this->app->usePublicPath($public);
        Route::get('/en/__synthetic_error/assets', static fn () => abort(500, 'SYNTHETIC-PRIVATE-EXCEPTION-DETAILS'));
        $response = $this->get('https://rent.example.invalid/en/__synthetic_error/assets')->assertStatus(500);
        $xpath = $this->assertSafeDocument($response, 'en', '500');
        $this->assertSame(0, $xpath->query('//link[@rel="stylesheet"]')->length);
        $response->assertDontSee('attacker.invalid')->assertDontSee('SYNTHETIC-PRIVATE-EXCEPTION-DETAILS');
    }

    public function test_admin_error_navigation_uses_only_a_configured_public_origin(): void
    {
        Route::get('/en/__synthetic_error/admin', static fn () => abort(403));
        $response = $this->get('https://admin.example.invalid/en/__synthetic_error/admin')->assertForbidden();
        $xpath = $this->assertSafeDocument($response, 'en', '403');
        $this->assertSame('https://rent.example.invalid/en', $xpath->query('//nav//a')->item(0)->getAttribute('href'));

        config()->set('website.url', 'https://user:password@attacker.invalid/path?return=elsewhere');
        $response = $this->get('https://admin.example.invalid/en/__synthetic_error/admin')->assertForbidden();
        $xpath = $this->assertSafeDocument($response, 'en', '403');
        $this->assertSame(1, $xpath->query('//nav//a')->length);
        $this->assertSame('https://admin.example.invalid/', $xpath->query('//nav//a')->item(0)->getAttribute('href'));
        $response->assertDontSee('attacker.invalid')->assertDontSee('user:password');
    }

    public function test_unknown_locale_does_not_reflect_path_or_query_into_navigation(): void
    {
        $response = $this->get('https://rent.example.invalid/zz/no-such-page?return=https://attacker.invalid')->assertNotFound();
        $xpath = $this->assertSafeDocument($response, 'en', '404');
        $this->assertSame('https://rent.example.invalid/en', $xpath->query('//nav//a')->item(0)->getAttribute('href'));
        $response->assertDontSee('attacker.invalid')->assertDontSee('/zz/');
    }

    public function test_private_json_404_is_not_replaced_by_html(): void
    {
        $response = $this->getJson('https://rent.example.invalid/en/requests/00000000-0000-4000-8000-000000000000')
            ->assertNotFound()->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringNotContainsString('<html', $response->getContent());
    }

    private function assertSafeDocument(TestResponse $response, string $locale, string $code): DOMXPath
    {
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/style-src 'self' 'nonce-[^']+'/", $policy);
        $this->assertStringNotContainsString("'unsafe-inline'", $policy);
        $html = $response->getContent();
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            $document->loadHTML($html, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document);
        $this->assertSame(0, $xpath->query('//style | //*[@style] | //script')->length);
        $this->assertSame(1, $xpath->query('//html[@lang="'.$locale.'"]')->length);
        $this->assertSame(1, $xpath->query('//meta[@name="robots" and @content="noindex, nofollow"]')->length);
        $this->assertSame(1, $xpath->query('//h1[@id="error-title"]')->length);
        $this->assertStringContainsString('Drive Phangan · '.$code, $html);
        $this->assertStringNotContainsString('website.nav_', $html);
        $this->assertStringNotContainsString('App\\Models', $html);
        $this->assertStringNotContainsString('SQLSTATE', $html);

        return $xpath;
    }
}
