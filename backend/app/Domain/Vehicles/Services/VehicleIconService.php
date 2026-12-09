<?php

namespace App\Domain\Vehicles\Services;

use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The small admin-only picture of a vehicle. It never reaches the bot or the public site.
 */
class VehicleIconService
{
    private const DISK = 'public';

    private const MAX_WIDTH = 320;

    private const MAX_HEIGHT = 220;

    public function store(Vehicle $vehicle, UploadedFile $file): string
    {
        $path = "vehicles/{$vehicle->id}/icon-".Str::uuid()->toString().'.webp';

        if (! Storage::disk(self::DISK)->put($path, $this->resized($file))) {
            throw new RuntimeException('Vehicle icon could not be stored.');
        }

        $previous = $this->path($vehicle);

        try {
            $vehicle->forceFill(['icon_path' => $path])->save();
        } catch (\Throwable $exception) {
            Storage::disk(self::DISK)->delete($path);

            throw $exception;
        }

        if ($previous !== null) {
            DB::afterCommit(fn () => Storage::disk(self::DISK)->delete($previous));
        }

        return $path;
    }

    public function delete(Vehicle $vehicle): void
    {
        $previous = $this->path($vehicle);

        if ($previous === null) {
            return;
        }

        $vehicle->forceFill(['icon_path' => null])->save();
        DB::afterCommit(fn () => Storage::disk(self::DISK)->delete($previous));
    }

    public function url(Vehicle $vehicle): ?string
    {
        $path = $this->path($vehicle);

        return $path === null ? null : Storage::disk(self::DISK)->url($path);
    }

    private function path(Vehicle $vehicle): ?string
    {
        $path = $vehicle->getAttribute('icon_path');

        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Scales the picture down to fit the icon box and keeps a transparent background transparent. */
    private function resized(UploadedFile $file): string
    {
        $contents = file_get_contents($file->getRealPath());
        $source = is_string($contents) ? imagecreatefromstring($contents) : false;

        if ($source === false) {
            throw new RuntimeException('Vehicle icon could not be decoded.');
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, self::MAX_WIDTH / $sourceWidth, self::MAX_HEIGHT / $sourceHeight);
        $width = max(1, (int) round($sourceWidth * $scale));
        $height = max(1, (int) round($sourceHeight * $scale));
        $target = imagecreatetruecolor($width, $height);

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        ob_start();
        $written = imagewebp($target, null, 86);
        $icon = ob_get_clean();

        if (! $written || $icon === '') {
            throw new RuntimeException('Vehicle icon could not be created.');
        }

        return $icon;
    }
}
