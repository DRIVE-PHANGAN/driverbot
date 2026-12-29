<?php

namespace App\Domain\Vehicles\Services;

use GdImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Smaller WebP copies of a vehicle photo for the website. Phone photos are about
 * 3000×4000 pixels: a browser shrinking one into a 400-pixel frame in a single
 * step shows jagged edges and moiré. These copies are shrunk once on the server
 * with area averaging, so the page shows them sharp (and loads far less).
 */
final class VehiclePhotoVariants
{
    /** Name => target width in pixels. */
    public const WIDTHS = ['large' => 1600, 'small' => 640];

    private const QUALITY = 84;

    public function path(string $originalPath, int $width): string
    {
        $directory = trim((string) pathinfo($originalPath, PATHINFO_DIRNAME), '.');
        $filename = (string) pathinfo($originalPath, PATHINFO_FILENAME);

        return ltrim("{$directory}/web/{$filename}-{$width}.webp", '/');
    }

    /** @return list<string> */
    public function paths(string $originalPath): array
    {
        return array_values(array_map(fn (int $width): string => $this->path($originalPath, $width), self::WIDTHS));
    }

    /**
     * Ready copies by name; a missing one is left out so the page falls back to the original.
     *
     * @return array<string, string>
     */
    public function existing(string $disk, string $originalPath): array
    {
        $storage = Storage::disk($disk);
        $found = [];

        foreach (self::WIDTHS as $name => $width) {
            $path = $this->path($originalPath, $width);

            if ($storage->exists($path)) {
                $found[$name] = $path;
            }
        }

        return $found;
    }

    /**
     * Makes the missing copies. Never throws: the original photo still works.
     * The photo is shrunk first and turned upright after, so a 12-megapixel
     * phone picture is held in memory once, not twice.
     */
    public function ensure(string $disk, string $originalPath): void
    {
        $storage = Storage::disk($disk);
        $missing = array_filter(self::WIDTHS, fn (int $width): bool => ! $storage->exists($this->path($originalPath, $width)));

        if ($missing === [] || ! $storage->exists($originalPath)) {
            return;
        }

        rsort($missing);
        $source = null;
        $largest = null;

        try {
            $contents = $storage->get($originalPath);
            if (! is_string($contents) || ! $this->fitsInMemory($contents)) {
                // Running out of memory would stop the whole page: keep the original instead.
                return;
            }

            $orientation = $this->orientation($contents, $storage->path($originalPath));
            $source = @imagecreatefromstring($contents);
            unset($contents);

            if (! $source instanceof GdImage) {
                return;
            }

            // Width on screen: a sideways camera picture is shown turned by 90°.
            $sideways = $orientation >= 5;
            $shownWidth = $sideways ? imagesy($source) : imagesx($source);
            $largest = $this->scaled($source, min(1.0, $missing[0] / max(1, $shownWidth)));
            imagedestroy($source);
            $source = null;

            if (! $largest instanceof GdImage) {
                return;
            }

            $largest = $this->upright($largest, $orientation);

            foreach ($missing as $width) {
                $copy = $width === $missing[0] ? $largest : $this->scaled($largest, min(1.0, $width / imagesx($largest)));

                if (! $copy instanceof GdImage) {
                    continue;
                }

                $webp = $this->webp($copy);

                if ($copy !== $largest) {
                    imagedestroy($copy);
                }

                if ($webp !== null) {
                    $storage->put($this->path($originalPath, $width), $webp);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Vehicle photo web copy failed', ['path' => $originalPath, 'error' => $exception->getMessage()]);
        } finally {
            foreach ([$source, $largest] as $image) {
                if ($image instanceof GdImage) {
                    imagedestroy($image);
                }
            }
        }
    }

    public function delete(string $disk, string $originalPath): void
    {
        Storage::disk($disk)->delete($this->paths($originalPath));
    }

    /** Whether decoding the photo and its largest copy fits in the memory PHP has left. */
    private function fitsInMemory(string $contents): bool
    {
        $size = @getimagesizefromstring($contents);

        if ($size === false) {
            return false;
        }

        $limit = $this->bytes((string) ini_get('memory_limit'));

        if ($limit <= 0) {
            return true;
        }

        // About 5 bytes a pixel for the decoded photo, plus the 1600-pixel copy and headroom.
        $needed = (int) ($size[0] * $size[1] * 5) + 24 * 1024 * 1024;

        return memory_get_usage() + $needed < $limit;
    }

    private function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** JPEG camera orientation (1 = as stored). */
    private function orientation(string $contents, string $absolutePath): int
    {
        $size = @getimagesizefromstring($contents);

        if ($size === false || $size[2] !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($absolutePath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /** Turns the picture as the camera meant, the way browsers show it. */
    private function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        if ($rotated === false) {
            return $image;
        }

        imagedestroy($image);

        return $rotated;
    }

    /** A new image scaled by the factor with area averaging (never enlarged). */
    private function scaled(GdImage $source, float $factor): ?GdImage
    {
        $width = max(1, (int) round(imagesx($source) * $factor));
        $height = max(1, (int) round(imagesy($source) * $factor));
        $target = imagecreatetruecolor($width, $height);

        if ($target === false) {
            return null;
        }

        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        return $target;
    }

    private function webp(GdImage $image): ?string
    {
        ob_start();
        $written = imagewebp($image, null, self::QUALITY);
        $webp = (string) ob_get_clean();

        return $written && $webp !== '' ? $webp : null;
    }
}
