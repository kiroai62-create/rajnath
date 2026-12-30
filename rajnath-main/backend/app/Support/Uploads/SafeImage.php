<?php

namespace App\Support\Uploads;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Accepts an uploaded image only if PHP's GD can decode it as JPEG/PNG/WebP, then re-encodes it
 * to JPEG. Re-encoding drops EXIF (including GPS location), embedded scripts and polyglot payloads.
 * Client-supplied names and MIME types are never trusted.
 */
class SafeImage
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_SIDE = 2400;

    public const THUMB_SIDE = 720;

    public static function store(UploadedFile $file, string $disk, string $dir, string $field = 'photo'): string
    {
        $path = trim($dir, '/').'/'.Str::ulid().'.jpg';
        Storage::disk($disk)->put($path, self::jpeg(self::resize(self::decode($file, $field), self::MAX_SIDE)));

        return $path;
    }

    /**
     * Public web image: a full-size JPEG (longest side 2400 px) and a thumbnail (720 px), each with a
     * WebP sibling that the <x-photo> component serves to browsers that support it.
     *
     * @return array{path: string, thumb: string, width: int, height: int}
     */
    public static function storeForWeb(UploadedFile $file, string $disk, string $dir, string $field = 'photo'): array
    {
        $src = self::decode($file, $field);
        $base = trim($dir, '/').'/'.Str::ulid();
        $full = self::resize($src, self::MAX_SIDE);
        $thumb = self::resize($src, self::THUMB_SIDE);
        $d = Storage::disk($disk);
        $d->put($base.'.jpg', self::jpeg($full));
        $d->put($base.'-thumb.jpg', self::jpeg($thumb, 82));
        if (function_exists('imagewebp')) {
            $d->put($base.'.webp', self::webp($full));
            $d->put($base.'-thumb.webp', self::webp($thumb, 78));
        }

        return ['path' => $base.'.jpg', 'thumb' => $base.'-thumb.jpg', 'width' => imagesx($full), 'height' => imagesy($full)];
    }

    /** Deletes a stored web image and its thumbnail and WebP siblings. */
    public static function deleteForWeb(string $disk, ?string $path): void
    {
        if (! $path) {
            return;
        }
        $base = preg_replace('/(-thumb)?\.jpg$/', '', $path);
        Storage::disk($disk)->delete([$base.'.jpg', $base.'.webp', $base.'-thumb.jpg', $base.'-thumb.webp']);
    }

    private static function decode(UploadedFile $file, string $field): GdImage
    {
        if (! $file->isValid() || $file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages([$field => 'Upload a photo under 8 MB.']);
        }
        $info = @getimagesize($file->getRealPath());
        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages([$field => 'Upload a JPG, PNG or WebP photo.']);
        }
        if ($info[0] < 400 || $info[1] < 400) {
            throw ValidationException::withMessages([$field => 'The photo is too small. Please take a clearer, closer photo (at least 400×400 pixels).']);
        }
        if (self::maxPixels() < $info[0] * $info[1]) {
            throw ValidationException::withMessages([$field => 'The photo resolution is too large. Please send a smaller photo (for example a screenshot of it, or the "large" size from your phone).']);
        }
        $src = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $src) {
            throw ValidationException::withMessages([$field => 'This photo could not be read. Please try another.']);
        }
        // Shrink first and free the full-size decode, then rotate the small copy: only one full-size bitmap is ever
        // in memory.
        if (max(imagesx($src), imagesy($src)) > self::MAX_SIDE) {
            $small = self::resize($src, self::MAX_SIDE);
            imagedestroy($src);
            $src = $small;
        }
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $o = (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1);
            $angle = match ($o) {
                3 => 180, 6 => -90, 8 => 90, default => 0
            };
            if ($angle !== 0 && ($rotated = imagerotate($src, $angle, 0))) {
                imagedestroy($src);
                $src = $rotated;
            }
        }

        return $src;
    }

    /**
     * Largest photo (in pixels) that can be decoded within PHP's memory limit: GD needs about 5 bytes a pixel, and
     * room is kept for the resized copy and the rest of the request. Never more than 40 megapixels.
     */
    public static function maxPixels(): int
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return 40_000_000;
        }
        $free = $limit - memory_get_usage(true) - 48 * 1024 * 1024;

        return (int) max(4_000_000, min(40_000_000, intdiv(max(0, $free), 5)));
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int) $v;

        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n,
        };
    }

    private static function resize(GdImage $src, int $maxSide): GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1, $maxSide / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);

        return $dst;
    }

    private static function jpeg(GdImage $img, int $quality = 86): string
    {
        ob_start();
        imagejpeg($img, null, $quality);

        return (string) ob_get_clean();
    }

    private static function webp(GdImage $img, int $quality = 80): string
    {
        ob_start();
        imagewebp($img, null, $quality);

        return (string) ob_get_clean();
    }
}
