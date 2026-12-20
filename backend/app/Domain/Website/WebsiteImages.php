<?php

namespace App\Domain\Website;

use App\Domain\Administration\Services\AdminCapabilityAuthorizer;
use App\Domain\Shared\Services\AdminAuditService;
use App\Domain\Website\Media\WebsiteDesignRaster;
use App\Models\User;
use App\Models\WebsiteDesignImageSetting;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pictures of the new (v2) public design that the owner can replace in the admin panel.
 *
 * Each slot has a built-in file in public/website/images/v2, used until the owner uploads a
 * replacement and again after "back to default". Uploads are converted to WebP in the exact
 * sizes the page needs ("detail" for computers, "card" for phones) and kept on the private disk
 * under a fresh ID; the site serves them through the existing /website-media/{id}/{variant}/{sha256}.webp
 * address, so a new picture always has a new address and no cache can show the old one.
 */
class WebsiteImages
{
    public const CACHE_KEY = 'website.images.v1';

    public const DISK = 'private';

    public const DEFAULT_DIRECTORY = '/website/images/v2/';

    /**
     * fit "cover" fills the frame and is cropped around the owner's focus point; "contain" keeps the
     * whole picture on a transparent background (logo, glowing masks). Each variant is
     * [width, height, built-in file name]. "phone" says the "card" variant is the phone picture.
     *
     * @var array<string, array{fit: 'cover'|'contain', phone: bool, variants: array<string, array{0: int, 1: int, 2: string}>}>
     */
    public const SLOTS = [
        'hero' => ['fit' => 'cover', 'phone' => true, 'variants' => [
            'detail' => [2000, 1000, 'hero-island'], 'card' => [1080, 1500, 'hero-island-mobile']]],
        'footerRoad' => ['fit' => 'cover', 'phone' => true, 'variants' => [
            'detail' => [2000, 740, 'footer-road'], 'card' => [1080, 1500, 'footer-road-mobile']]],
        'footerViewpoint' => ['fit' => 'cover', 'phone' => true, 'variants' => [
            'detail' => [2000, 740, 'footer-viewpoint'], 'card' => [1080, 1500, 'footer-viewpoint-mobile']]],
        'termsHero' => ['fit' => 'cover', 'phone' => true, 'variants' => [
            'detail' => [2000, 773, 'terms-hero-robot'], 'card' => [1080, 1500, 'terms-hero-mobile']]],
        'contactBg' => ['fit' => 'cover', 'phone' => true, 'variants' => [
            'detail' => [2000, 1000, 'hero-island'], 'card' => [1080, 1500, 'hero-island-mobile']]],
        'ridesCircle' => ['fit' => 'cover', 'phone' => false, 'variants' => [
            'detail' => [1300, 1300, 'rides-circle']]],
        'maskScooters' => ['fit' => 'contain', 'phone' => false, 'variants' => [
            'detail' => [1300, 1300, 'mask-scooters']]],
        'maskCars' => ['fit' => 'contain', 'phone' => false, 'variants' => [
            'detail' => [1300, 1300, 'mask-cars']]],
        // The logo has no phone picture: "detail" is the 3x file, "card" the 2x file.
        'logo' => ['fit' => 'contain', 'phone' => false, 'variants' => [
            'detail' => [876, 231, 'brand-logo-3x'], 'card' => [583, 154, 'brand-logo-2x']]],
        // The picture messengers (WhatsApp, Telegram, Facebook) show when a link to the site is shared.
        'share' => ['fit' => 'cover', 'phone' => false, 'variants' => [
            'detail' => [1200, 630, 'share-preview']]],
    ];

    /** @var array<string, string> footer picture choice => slot */
    public const FOOTER_CHOICES = ['road' => 'footerRoad', 'viewpoint' => 'footerViewpoint'];

    /** @var array<string, string> page => footer picture as designed */
    public const FOOTER_DEFAULTS = [
        'home' => 'viewpoint', 'scooters' => 'road', 'cars' => 'road', 'vehicle' => 'road',
        'island-guide' => 'road', 'how-it-works' => 'road', 'terms' => 'road', 'contact' => 'road', 'other' => 'road',
    ];

    /** @var array{slots: array<string, array<string, mixed>>, footer: array<string, string>}|null */
    private ?array $current = null;

    public function __construct(
        private readonly WebsiteDesignRaster $raster,
        private readonly AdminAuditService $audit,
        private readonly AdminCapabilityAuthorizer $authorizer,
    ) {}

    // ---- public website

    /** Address of a slot's picture: the owner's upload, or the built-in file. */
    public function src(string $slot, string $variant = 'detail'): string
    {
        $definition = self::SLOTS[$slot] ?? null;
        if ($definition === null || ! isset($definition['variants'][$variant])) {
            throw new \InvalidArgumentException("Unknown website image $slot/$variant.");
        }
        $stored = $this->current()['slots'][$slot] ?? null;
        if (is_array($stored)) {
            return route('website.media', ['asset' => $stored['id'], 'variant' => $variant, 'sha256' => $stored['variants'][$variant]['sha256']]);
        }

        return self::defaultSrc($slot, $variant);
    }

    public static function defaultSrc(string $slot, string $variant = 'detail'): string
    {
        return self::DEFAULT_DIRECTORY.self::SLOTS[$slot]['variants'][$variant][2].'.webp';
    }

    /** The footer slot for a page key (home, scooters, cars, vehicle, island-guide, how-it-works, terms, contact). */
    public function footerSlot(string $page): string
    {
        $page = array_key_exists($page, self::FOOTER_DEFAULTS) ? $page : 'other';

        return self::FOOTER_CHOICES[$this->current()['footer'][$page]];
    }

    /** Bytes of an uploaded picture for /website-media/{id}/{variant}/{sha256}.webp, or null. */
    public function publishedBytes(string $id, string $variant, string $sha256): ?string
    {
        foreach ($this->current()['slots'] as $stored) {
            if ($stored['id'] === $id && ($stored['variants'][$variant]['sha256'] ?? null) === $sha256) {
                return $this->read($id, $variant, $sha256);
            }
        }

        return null;
    }

    /** @return array{slots: array<string, array<string, mixed>>, footer: array<string, string>} */
    public function current(): array
    {
        if ($this->current !== null) {
            return $this->current;
        }
        try {
            $current = Cache::rememberForever(self::CACHE_KEY, function (): array {
                $setting = WebsiteDesignImageSetting::query()->find(WebsiteDesignImageSetting::ID);

                return ['slots' => self::normalizeSlots($setting === null ? [] : $setting->slots),
                    'footer' => self::normalizeFooter($setting === null ? [] : $setting->footer)];
            });
        } catch (QueryException) {
            // Before the migration has run the site keeps its built-in pictures.
            $current = ['slots' => [], 'footer' => self::FOOTER_DEFAULTS];
        }

        return $this->current = $current;
    }

    // ---- admin panel

    /**
     * What the "Website images" section shows.
     *
     * @return array{slots: list<array<string, mixed>>, footer: array<string, string>, footerDefaults: array<string, string>, maxBytes: int, minSide: int}
     */
    public function configuration(): array
    {
        $setting = WebsiteDesignImageSetting::query()->findOrFail(WebsiteDesignImageSetting::ID);
        $slots = self::normalizeSlots($setting->slots);
        $list = [];
        foreach (self::SLOTS as $key => $definition) {
            $stored = $slots[$key] ?? null;
            $variants = [];
            foreach ($definition['variants'] as $variant => [$width, $height]) {
                $variants[$variant] = [
                    'width' => $width, 'height' => $height,
                    'default' => self::defaultSrc($key, $variant),
                    'url' => $stored === null ? self::defaultSrc($key, $variant)
                        : route('website-design.images.show', ['slot' => $key, 'variant' => $variant, 'sha256' => $stored['variants'][$variant]['sha256']]),
                ];
            }
            $list[] = ['key' => $key, 'fit' => $definition['fit'], 'phone' => $definition['phone'], 'custom' => $stored !== null,
                'focus' => $stored['focus'] ?? null, 'uploadedAt' => $stored['uploaded_at'] ?? null, 'variants' => $variants];
        }

        return ['slots' => $list, 'footer' => self::normalizeFooter($setting->footer), 'footerDefaults' => self::FOOTER_DEFAULTS,
            'maxBytes' => WebsiteDesignRaster::MAX_BYTES, 'minSide' => WebsiteDesignRaster::MIN_SIDE];
    }

    /** Bytes of the current upload of a slot for the admin thumbnails, or null. */
    public function adminBytes(string $slot, string $variant, string $sha256): ?string
    {
        $setting = WebsiteDesignImageSetting::query()->findOrFail(WebsiteDesignImageSetting::ID);
        $stored = self::normalizeSlots($setting->slots)[$slot] ?? null;
        if ($stored === null || ($stored['variants'][$variant]['sha256'] ?? null) !== $sha256) {
            return null;
        }

        return $this->read($stored['id'], $variant, $sha256);
    }

    public function replace(User $admin, string $slot, UploadedFile $file, int $focusX, int $focusY, ?string $requestId): void
    {
        abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
        $definition = self::SLOTS[$slot] ?? abort(404);
        $sizes = array_map(fn (array $variant): array => [$variant[0], $variant[1]], $definition['variants']);
        // The decoder runs outside the transaction: it can take a few seconds for a big photo.
        $files = $this->raster->build($file, $sizes, $definition['fit'], $focusX, $focusY);
        $id = strtolower((string) Str::uuid());
        $variants = [];
        foreach ($files as $variant => $bytes) {
            $this->disk()->put($this->path($id, $variant), $bytes);
            $variants[$variant] = ['sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];
        }
        $record = ['id' => $id, 'focus' => $definition['fit'] === 'cover' ? [max(0, min(100, $focusX)), max(0, min(100, $focusY))] : null,
            'uploaded_at' => now()->toIso8601String(), 'variants' => $variants];
        try {
            $this->change($admin, $requestId, 'website_image_replaced', fn (array $slots): array => [...$slots, $slot => $record]);
        } catch (\Throwable $exception) {
            $this->disk()->deleteDirectory($this->directory($id));

            throw $exception;
        }
    }

    public function reset(User $admin, string $slot, ?string $requestId): void
    {
        abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
        abort_unless(array_key_exists($slot, self::SLOTS), 404);
        $this->change($admin, $requestId, 'website_image_reset', function (array $slots) use ($slot): array {
            unset($slots[$slot]);

            return $slots;
        });
    }

    /** @param array<string, mixed> $footer */
    public function updateFooter(User $admin, array $footer, ?string $requestId): void
    {
        DB::transaction(function () use ($admin, $footer, $requestId): void {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            $setting = WebsiteDesignImageSetting::query()->lockForUpdate()->findOrFail(WebsiteDesignImageSetting::ID);
            $previous = self::normalizeFooter($setting->footer);
            $next = self::normalizeFooter($footer);
            if ($previous === $next) {
                return;
            }
            $setting->footer = $next;
            $setting->revision++;
            $setting->save();
            $this->audit->record($admin, $setting, 'website_footer_images_updated', ['footer' => $previous], ['footer' => $next], $requestId);
        }, 3);
        $this->forget();
    }

    /**
     * Keep only well-formed uploads; a slot with anything unexpected shows its built-in picture.
     *
     * @param  array<mixed>  $slots
     * @return array<string, array{id: string, focus: list<int>|null, uploaded_at: string|null, variants: array<string, array{sha256: string, bytes: int}>}>
     */
    public static function normalizeSlots(array $slots): array
    {
        $clean = [];
        foreach (self::SLOTS as $key => $definition) {
            $stored = $slots[$key] ?? null;
            if (! is_array($stored) || ! is_string($stored['id'] ?? null)
                || preg_match('/\A[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\z/', $stored['id']) !== 1
                || ! is_array($stored['variants'] ?? null)) {
                continue;
            }
            $variants = [];
            foreach (array_keys($definition['variants']) as $variant) {
                $file = $stored['variants'][$variant] ?? null;
                if (! is_array($file) || ! is_string($file['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $file['sha256']) !== 1
                    || ! is_int($file['bytes'] ?? null) || $file['bytes'] < 1) {
                    continue 2;
                }
                $variants[$variant] = ['sha256' => $file['sha256'], 'bytes' => $file['bytes']];
            }
            $focus = $stored['focus'] ?? null;
            $clean[$key] = [
                'id' => $stored['id'],
                'focus' => is_array($focus) && count($focus) === 2 && is_int($focus[0] ?? null) && is_int($focus[1] ?? null)
                    ? [max(0, min(100, $focus[0])), max(0, min(100, $focus[1]))] : null,
                'uploaded_at' => is_string($stored['uploaded_at'] ?? null) ? $stored['uploaded_at'] : null,
                'variants' => $variants,
            ];
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $footer
     * @return array<string, string>
     */
    public static function normalizeFooter(array $footer): array
    {
        $clean = self::FOOTER_DEFAULTS;
        foreach (array_keys(self::FOOTER_DEFAULTS) as $page) {
            if (is_string($footer[$page] ?? null) && array_key_exists($footer[$page], self::FOOTER_CHOICES)) {
                $clean[$page] = $footer[$page];
            }
        }

        return $clean;
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $mutate */
    private function change(User $admin, ?string $requestId, string $action, callable $mutate): void
    {
        $obsolete = DB::transaction(function () use ($admin, $requestId, $action, $mutate): array {
            abort_unless($this->authorizer->allows($admin->id, 'manage'), 403);
            $setting = WebsiteDesignImageSetting::query()->lockForUpdate()->findOrFail(WebsiteDesignImageSetting::ID);
            $previous = self::normalizeSlots($setting->slots);
            $next = self::normalizeSlots($mutate($previous));
            if ($previous === $next) {
                return [];
            }
            $setting->slots = $next;
            $setting->revision++;
            $setting->save();
            $changed = array_keys(array_diff_key($previous, $next) + array_diff_key($next, $previous)
                + array_filter($next, fn (array $stored, string $key): bool => ($previous[$key]['id'] ?? null) !== $stored['id'], ARRAY_FILTER_USE_BOTH));
            $this->audit->record($admin, $setting, $action,
                ['slots' => array_intersect_key($previous, array_flip($changed))],
                ['slots' => array_intersect_key($next, array_flip($changed))], $requestId);

            // Files of the pictures that are no longer used.
            return array_values(array_diff(array_column($previous, 'id'), array_column($next, 'id')));
        }, 3);
        $this->forget();
        foreach ($obsolete as $id) {
            $this->disk()->deleteDirectory($this->directory($id));
        }
    }

    private function read(string $id, string $variant, string $sha256): ?string
    {
        $bytes = $this->disk()->get($this->path($id, $variant));
        if (! is_string($bytes) || ! hash_equals($sha256, hash('sha256', $bytes))) {
            return null;
        }

        return $bytes;
    }

    private function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
        $this->current = null;
    }

    private function directory(string $id): string
    {
        return 'website-design/'.$id;
    }

    private function path(string $id, string $variant): string
    {
        return $this->directory($id).'/'.$variant.'.webp';
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
