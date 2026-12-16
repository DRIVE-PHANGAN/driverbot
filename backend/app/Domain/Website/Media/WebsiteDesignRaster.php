<?php

namespace App\Domain\Website\Media;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Turns an uploaded design picture into the WebP files the public website shows. The file is
 * decoded and drawn again from its pixels, so EXIF, GPS and any other metadata never reach
 * the site, and only the bytes are trusted, never the browser's file name or type.
 */
class WebsiteDesignRaster
{
    /** The admin server accepts requests up to 12 MB, so the picture itself must stay below that. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const MIN_SIDE = 400;

    public const MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    private const MAX_SIDE = 12_000;

    private const MAX_PIXELS = 40_000_000;

    /** Big photos are first reduced to this longest side, which keeps memory use low. */
    private const WORKING_SIDE = 3200;

    private const MAX_OUTPUT_BYTES = 4 * 1024 * 1024;

    public function __construct(private readonly WebsiteRasterVariants $raster) {}

    /**
     * @param  array<string, array{0: int<1, max>, 1: int<1, max>}>  $sizes  variant => [width, height]
     * @param  'cover'|'contain'  $fit  cover: fill the frame, cropped around the focus point; contain: whole picture on transparent background
     * @return array<string, string> variant => WebP bytes
     */
    public function build(UploadedFile $file, array $sizes, string $fit, int $focusX = 50, int $focusY = 50): array
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_BYTES) {
            $this->invalid('The picture must be a JPG, PNG or WebP file up to 10 MB.');
        }
        $contents = file_get_contents($file->getRealPath(), false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($contents) || $contents === '' || strlen($contents) > self::MAX_BYTES) {
            $this->invalid('The picture must be a JPG, PNG or WebP file up to 10 MB.');
        }
        $size = @getimagesizefromstring($contents);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if ($size === false || ! is_string($mime) || ! in_array($mime, self::MIME_TYPES, true) || $size['mime'] !== $mime) {
            $this->invalid('Only JPG, PNG and WebP pictures can be uploaded.');
        }
        [$width, $height] = $size;
        if ($width < self::MIN_SIDE || $height < self::MIN_SIDE) {
            $this->invalid('The picture is too small: it needs at least '.self::MIN_SIDE.' pixels on each side.');
        }
        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            $this->invalid('The picture has too many pixels. Please use one up to 40 megapixels.');
        }
        $this->raster->assertStill($contents, $mime);
        // A decoded picture takes 4 bytes per pixel. At the peak there is the decoded picture, one
        // working or turned copy (at most WORKING_SIDE squared), one output frame and the file itself.
        $pixels = $width * $height;
        $peak = $pixels * 4 + min($pixels, self::WORKING_SIDE ** 2) * 4 + strlen($contents) * 2 + 16 * 1024 * 1024;
        if (memory_get_usage(true) + $peak > $this->memoryLimit()) {
            $this->invalid('The picture has too many pixels for this server. Please use a smaller one.');
        }
        $source = @imagecreatefromstring($contents);
        unset($contents);
        if (! $source instanceof GdImage || imagesx($source) !== $width || imagesy($source) !== $height) {
            $this->invalid('The picture could not be read. Please save it again as JPG or PNG.');
        }
        try {
            $source = $this->working($source);
            if ($mime === 'image/jpeg') {
                $source = $this->orient($source, $file->getRealPath());
            }
            $focusX = max(0, min(100, $focusX)) / 100;
            $focusY = max(0, min(100, $focusY)) / 100;
            $files = [];
            foreach ($sizes as $variant => [$targetWidth, $targetHeight]) {
                $files[$variant] = $this->render($source, $targetWidth, $targetHeight, $fit, $focusX, $focusY);
            }

            return $files;
        } finally {
            imagedestroy($source);
        }
    }

    /** True colour with transparency, reduced to the working size when it is bigger. */
    private function working(GdImage $source): GdImage
    {
        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }
        imagealphablending($source, false);
        imagesavealpha($source, true);
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = self::WORKING_SIDE / max($width, $height);
        if ($scale >= 1) {
            return $source;
        }
        $copy = $this->canvas(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagecopyresampled($copy, $source, 0, 0, 0, 0, imagesx($copy), imagesy($copy), $width, $height);
        imagedestroy($source);

        return $copy;
    }

    /** Phone photos keep their rotation in EXIF; turn the pixels so the picture stands upright. */
    private function orient(GdImage $source, string $path): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $source;
        }
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($source, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180, 5, 8 => 90, 6, 7 => -90, default => 0
        };
        if ($angle === 0) {
            return $source;
        }
        $rotated = imagerotate($source, $angle, 0);
        if (! $rotated instanceof GdImage) {
            $this->invalid('The picture could not be turned upright.');
        }
        imagedestroy($source);
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    /**
     * @param  int<1, max>  $targetWidth
     * @param  int<1, max>  $targetHeight
     */
    private function render(GdImage $source, int $targetWidth, int $targetHeight, string $fit, float $focusX, float $focusY): string
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = $this->canvas($targetWidth, $targetHeight);
        try {
            if ($fit === 'cover') {
                $scale = max($targetWidth / $width, $targetHeight / $height);
                $cropWidth = min($width, max(1, (int) round($targetWidth / $scale)));
                $cropHeight = min($height, max(1, (int) round($targetHeight / $scale)));
                $left = (int) round(max(0, min($width - $cropWidth, $focusX * $width - $cropWidth / 2)));
                $top = (int) round(max(0, min($height - $cropHeight, $focusY * $height - $cropHeight / 2)));
                imagecopyresampled($canvas, $source, 0, 0, $left, $top, $targetWidth, $targetHeight, $cropWidth, $cropHeight);
            } else {
                $scale = min($targetWidth / $width, $targetHeight / $height);
                $drawWidth = max(1, (int) round($width * $scale));
                $drawHeight = max(1, (int) round($height * $scale));
                imagecopyresampled($canvas, $source, intdiv($targetWidth - $drawWidth, 2), intdiv($targetHeight - $drawHeight, 2),
                    0, 0, $drawWidth, $drawHeight, $width, $height);
            }
            ob_start();
            try {
                $encoded = imagewebp($canvas, null, 82);
                $bytes = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        } finally {
            imagedestroy($canvas);
        }
        $final = @getimagesizefromstring($bytes);
        if (! $encoded || $bytes === '' || strlen($bytes) > self::MAX_OUTPUT_BYTES || $final === false
            || $final['mime'] !== 'image/webp' || $final[0] !== $targetWidth || $final[1] !== $targetHeight
            || (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== 'image/webp') {
            $this->invalid('The picture could not be converted. Please try another file.');
        }

        return $bytes;
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        if (! $canvas instanceof GdImage) {
            $this->invalid('The picture could not be processed.');
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefill($canvas, 0, 0, $transparent);
        }

        return $canvas;
    }

    private function memoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '-1') {
            return PHP_INT_MAX;
        }
        $factor = match (strtolower(substr($value, -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1
        };

        return (int) $value * $factor;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['image' => $message]);
    }
}
