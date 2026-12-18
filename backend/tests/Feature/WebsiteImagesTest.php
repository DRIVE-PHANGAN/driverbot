<?php

namespace Tests\Feature;

use App\Domain\Website\WebsiteImages;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WebsiteDesignImageSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebsiteImagesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Queue::fake();
        Http::preventStrayRequests();
        Storage::fake('private');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('w', 32)),
            'app.url' => 'http://localhost',
            'website.enabled' => true, 'website.url' => 'http://localhost', 'website.domain' => null,
            'website.demo' => false, 'website.indexable' => false, 'website.design' => 'v2',
            'website.accepting_requests' => true, 'website.policy_mode' => 'terms-only',
            'website.terms_version' => '2026-11-19', 'website.rental_terms_release' => '2026-11-19',
            'website.policies' => [],
            'security.csp.enabled' => true,
        ]);
        $this->seed();
        $this->owner = User::factory()->create();
    }

    /** A real JPEG with an EXIF block that carries a private marker. */
    private function photo(int $width = 900, int $height = 600, string $name = 'beach.jpg'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 30, 140, 200));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);
        $exif = "Exif\0\0".'GPS-SECRET-52.3676,4.9041';
        $segment = "\xFF\xE1".pack('n', strlen($exif) + 2).$exif;
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, substr($jpeg, 0, 2).$segment.substr($jpeg, 2));

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    private function png(int $width, int $height, string $name = 'logo.png'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 255, 120, 0));
        $path = tempnam(sys_get_temp_dir(), 'img');
        imagepng($image, $path);
        imagedestroy($image);

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /** @return array<string, mixed> */
    private function slots(): array
    {
        return WebsiteDesignImageSetting::query()->findOrFail(WebsiteDesignImageSetting::ID)->slots;
    }

    public function test_admin_panel_lists_every_slot_with_its_default_picture(): void
    {
        $this->actingAs($this->owner)->get(route('website-design.edit'))->assertOk()
            ->assertInertia(fn ($page) => $page->component('website-design/Edit')
                ->has('images.slots', count(WebsiteImages::SLOTS))
                ->where('images.slots.0.key', 'hero')
                ->where('images.slots.0.custom', false)
                ->where('images.slots.0.variants.detail.url', '/website/images/v2/hero-island.webp')
                ->where('images.slots.0.variants.card.url', '/website/images/v2/hero-island-mobile.webp')
                ->where('images.footer.home', 'viewpoint')
                ->where('images.maxBytes', 10 * 1024 * 1024));

        foreach (WebsiteImages::SLOTS as $slot => $definition) {
            foreach (array_keys($definition['variants']) as $variant) {
                $this->assertFileExists(public_path(ltrim(WebsiteImages::defaultSrc($slot, $variant), '/')), "$slot/$variant default file");
            }
        }
    }

    public function test_owner_replaces_the_home_picture_and_visitors_get_webp_in_both_sizes(): void
    {
        $this->actingAs($this->owner)
            ->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo(), 'focus_x' => 30, 'focus_y' => 60])
            ->assertRedirect(route('website-design.edit'))->assertSessionHasNoErrors();

        $stored = $this->slots()['hero'];
        $this->assertSame([30, 60], $stored['focus']);
        $sizes = ['detail' => [2000, 1000], 'card' => [1080, 1500]];
        foreach ($sizes as $variant => [$width, $height]) {
            $path = 'website-design/'.$stored['id'].'/'.$variant.'.webp';
            Storage::disk('private')->assertExists($path);
            $bytes = (string) Storage::disk('private')->get($path);
            $info = getimagesizefromstring($bytes);
            $this->assertNotFalse($info);
            $this->assertSame([$width, $height, 'image/webp'], [$info[0], $info[1], $info['mime']]);
            $this->assertSame(hash('sha256', $bytes), $stored['variants'][$variant]['sha256']);
            // The picture is drawn again from its pixels: EXIF and GPS never reach the site.
            $this->assertStringNotContainsString('GPS-SECRET', $bytes);
            $this->assertStringNotContainsString('Exif', $bytes);
        }
        $this->assertTrue(AuditLog::query()->where('action', 'website_image_replaced')->where('actor_admin_id', $this->owner->id)->exists());

        $desktop = route('website.media', ['asset' => $stored['id'], 'variant' => 'detail', 'sha256' => $stored['variants']['detail']['sha256']]);
        $phone = route('website.media', ['asset' => $stored['id'], 'variant' => 'card', 'sha256' => $stored['variants']['card']['sha256']]);
        auth()->logout();
        $this->get('/en')->assertOk()
            ->assertSee('srcset="'.$phone.'"><img class="v2-hero-img" src="'.$desktop.'"', false)
            ->assertDontSee('/website/images/v2/hero-island.webp', false);

        $image = $this->get($desktop)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->assertStringContainsString('immutable', (string) $image->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('private')->get('website-design/'.$stored['id'].'/detail.webp'), $image->getContent());
        // Any other checksum or variant is unknown.
        $this->get(route('website.media', ['asset' => $stored['id'], 'variant' => 'detail', 'sha256' => str_repeat('a', 64)]))->assertNotFound();
        $this->get(route('website.media', ['asset' => $stored['id'], 'variant' => 'card_2x', 'sha256' => $stored['variants']['detail']['sha256']]))->assertNotFound();
    }

    public function test_focus_point_decides_which_part_of_a_wide_photo_phones_see(): void
    {
        // Left half red, right half blue; the phone cut is narrow, so the focus picks the colour.
        $make = function (): UploadedFile {
            $image = imagecreatetruecolor(1200, 500);
            imagefilledrectangle($image, 0, 0, 599, 499, (int) imagecolorallocate($image, 255, 0, 0));
            imagefilledrectangle($image, 600, 0, 1199, 499, (int) imagecolorallocate($image, 0, 0, 255));
            $path = tempnam(sys_get_temp_dir(), 'img');
            imagepng($image, $path);
            imagedestroy($image);

            return new UploadedFile($path, 'split.png', 'image/png', null, true);
        };
        $phoneColour = function (): array {
            $stored = $this->slots()['hero'];
            $image = imagecreatefromstring((string) Storage::disk('private')->get('website-design/'.$stored['id'].'/card.webp'));
            $this->assertNotFalse($image);
            $rgb = imagecolorat($image, 540, 750);

            return [($rgb >> 16) & 0xFF, $rgb & 0xFF];
        };

        $this->actingAs($this->owner)->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $make(), 'focus_x' => 5, 'focus_y' => 50])->assertSessionHasNoErrors();
        [$red, $blue] = $phoneColour();
        $this->assertGreaterThan(200, $red);
        $this->assertLessThan(60, $blue);

        $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $make(), 'focus_x' => 95, 'focus_y' => 50])->assertSessionHasNoErrors();
        [$red, $blue] = $phoneColour();
        $this->assertLessThan(60, $red);
        $this->assertGreaterThan(200, $blue);
    }

    public function test_logo_keeps_transparency_and_fits_inside_its_frame(): void
    {
        $this->actingAs($this->owner)->post(route('website-design.images.store', ['slot' => 'logo']), ['image' => $this->png(800, 400)])
            ->assertSessionHasNoErrors();
        $stored = $this->slots()['logo'];
        $this->assertNull($stored['focus']);
        $image = imagecreatefromstring((string) Storage::disk('private')->get('website-design/'.$stored['id'].'/detail.webp'));
        $this->assertNotFalse($image);
        $this->assertSame([876, 231], [imagesx($image), imagesy($image)]);
        $this->assertSame(127, (imagecolorat($image, 2, 2) >> 24) & 0x7F, 'corner stays transparent');

        auth()->logout();
        $this->get('/en')->assertOk()
            ->assertSee(route('website.media', ['asset' => $stored['id'], 'variant' => 'card', 'sha256' => $stored['variants']['card']['sha256']]).' 2x', false)
            ->assertDontSee('/website/images/v2/brand-logo-2x.webp', false);
    }

    public function test_owner_sets_the_link_preview_picture_that_messengers_show(): void
    {
        $this->get('/en')->assertOk()
            ->assertSee('<meta property="og:image" content="http://localhost/website/images/v2/share-preview.webp">', false);

        $this->actingAs($this->owner)
            ->post(route('website-design.images.store', ['slot' => 'share']), ['image' => $this->photo(), 'focus_x' => 50, 'focus_y' => 40])
            ->assertRedirect(route('website-design.edit'))->assertSessionHasNoErrors();
        $stored = $this->slots()['share'];
        $info = getimagesizefromstring((string) Storage::disk('private')->get('website-design/'.$stored['id'].'/detail.webp'));
        $this->assertNotFalse($info);
        $this->assertSame([1200, 630], [$info[0], $info[1]]);

        auth()->logout();
        $url = route('website.media', ['asset' => $stored['id'], 'variant' => 'detail', 'sha256' => $stored['variants']['detail']['sha256']]);
        foreach (['/en', '/ru/scooters'] as $page) {
            $this->get($page)->assertOk()->assertSee('<meta property="og:image" content="'.$url.'">', false);
        }
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');

        $this->actingAs($this->owner)->delete(route('website-design.images.destroy', ['slot' => 'share']))->assertRedirect(route('website-design.edit'));
        auth()->logout();
        $this->get('/en')->assertOk()->assertSee('content="http://localhost/website/images/v2/share-preview.webp"', false);
    }

    public function test_back_to_default_restores_the_built_in_file_and_removes_the_upload(): void
    {
        $this->actingAs($this->owner)->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo()]);
        $id = $this->slots()['hero']['id'];
        Storage::disk('private')->assertExists("website-design/$id/detail.webp");

        // A second upload replaces the first and cleans its files up.
        $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo()])->assertSessionHasNoErrors();
        $second = $this->slots()['hero']['id'];
        $this->assertNotSame($id, $second);
        Storage::disk('private')->assertMissing("website-design/$id/detail.webp");

        $this->delete(route('website-design.images.destroy', ['slot' => 'hero']))->assertRedirect(route('website-design.edit'));
        $this->assertArrayNotHasKey('hero', $this->slots());
        Storage::disk('private')->assertMissing("website-design/$second/detail.webp");
        $this->assertTrue(AuditLog::query()->where('action', 'website_image_reset')->exists());

        auth()->logout();
        $this->get('/en')->assertOk()->assertSee('src="/website/images/v2/hero-island.webp"', false);
    }

    public function test_uploads_are_checked_by_their_bytes_not_by_name_or_browser_type(): void
    {
        $this->actingAs($this->owner);
        $fake = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($fake, '<?php echo "not a picture";');
        $cases = [
            'text named .jpg' => new UploadedFile($fake, 'photo.jpg', 'image/jpeg', null, true),
            'gif' => UploadedFile::fake()->image('anim.gif', 800, 800),
            'too small' => $this->photo(300, 300),
            'over 10 MB' => UploadedFile::fake()->create('huge.jpg', 11 * 1024, 'image/jpeg'),
        ];
        foreach ($cases as $case => $file) {
            $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $file])
                ->assertSessionHasErrors('image', null, 'default');
            $this->assertSame([], $this->slots(), $case);
        }
        $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo(), 'focus_x' => 140])
            ->assertSessionHasErrors('focus_x');
        $this->post('/settings/website-design/images/unknown', ['image' => $this->photo()])->assertNotFound();
        $this->assertSame([], Storage::disk('private')->allFiles('website-design'));
    }

    public function test_owner_chooses_the_footer_picture_for_each_page(): void
    {
        $this->get('/en')->assertOk()->assertSee('src="/website/images/v2/footer-viewpoint.webp"', false);
        $this->get('/en/island-guide')->assertOk()->assertSee('src="/website/images/v2/footer-road.webp"', false);

        $footer = [...WebsiteImages::FOOTER_DEFAULTS, 'home' => 'road', 'island-guide' => 'viewpoint'];
        $this->actingAs($this->owner)->patch(route('website-design.images.footer'), ['footer' => $footer])->assertSessionHasNoErrors();
        $this->patch(route('website-design.images.footer'), ['footer' => [...$footer, 'home' => 'beach']])->assertSessionHasErrors('footer.home');
        $this->assertTrue(AuditLog::query()->where('action', 'website_footer_images_updated')->exists());

        auth()->logout();
        $this->get('/en')->assertOk()->assertSee('src="/website/images/v2/footer-road.webp"', false)
            ->assertSee('srcset="/website/images/v2/footer-road-mobile.webp"', false);
        $this->get('/en/island-guide')->assertOk()->assertSee('src="/website/images/v2/footer-viewpoint.webp"', false);
    }

    public function test_a_damaged_setting_falls_back_to_the_built_in_pictures(): void
    {
        WebsiteDesignImageSetting::query()->whereKey(WebsiteDesignImageSetting::ID)->update([
            'slots' => json_encode(['hero' => ['id' => '../../etc', 'variants' => []], 'logo' => 'x']),
            'footer' => json_encode(['home' => 'nowhere']),
        ]);
        Cache::forget(WebsiteImages::CACHE_KEY);

        $this->get('/en')->assertOk()
            ->assertSee('src="/website/images/v2/hero-island.webp"', false)
            ->assertSee('src="/website/images/v2/brand-logo-2x.webp"', false)
            ->assertSee('src="/website/images/v2/footer-viewpoint.webp"', false);
    }

    public function test_only_full_admins_change_pictures_and_partners_cannot_reset(): void
    {
        $reviewer = User::factory()->create(['role' => 'booking_reviewer']);
        $this->actingAs($reviewer);
        $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo()])->assertForbidden();
        $this->delete(route('website-design.images.destroy', ['slot' => 'hero']))->assertForbidden();
        $this->patch(route('website-design.images.footer'), ['footer' => WebsiteImages::FOOTER_DEFAULTS])->assertForbidden();
        $this->assertSame([], $this->slots());

        auth()->logout();
        $this->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo()])->assertRedirect(route('login'));

        // Partner administrators may not delete records, but replacing a picture keeps one.
        $partner = User::factory()->withTwoFactor()->create(['can_delete_records' => false, 'requires_two_factor' => true]);
        $this->actingAs($partner)->post(route('website-design.images.store', ['slot' => 'hero']), ['image' => $this->photo()])
            ->assertSessionHasNoErrors()->assertRedirect(route('website-design.edit'));
        $stored = $this->slots()['hero'];

        $thumbnail = route('website-design.images.show', ['slot' => 'hero', 'variant' => 'detail', 'sha256' => $stored['variants']['detail']['sha256']]);
        $this->get($thumbnail)->assertOk()->assertHeader('Content-Type', 'image/webp');
        // "Back to default" removes the upload, and partners may not delete anything.
        $this->actingAs($partner)->delete(route('website-design.images.destroy', ['slot' => 'hero']))->assertForbidden();
        $this->assertArrayHasKey('hero', $this->slots());
        $this->actingAs($reviewer)->get($thumbnail)->assertForbidden();
    }
}
