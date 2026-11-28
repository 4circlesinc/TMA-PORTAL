<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores uploaded profile photos: centre-crops to a square, resizes to a
 * consistent size, and writes a JPEG to public storage. Uses GD (bundled with
 * PHP) so there's no extra image dependency.
 */
class AvatarService
{
    private const SIZE = 320;

    /**
     * Process an uploaded image and return its public URL (/storage/avatars/…).
     * Deletes the previous uploaded photo when replacing one.
     */
    public static function storeUploaded(UploadedFile $file, ?string $previousUrl = null, bool $contain = false): string
    {
        $data = @file_get_contents($file->getRealPath());
        if ($data === false) {
            abort(422, 'That image could not be read. Try a JPG, PNG, or WebP.');
        }

        return self::store($data, $previousUrl, $contain);
    }

    /**
     * Store raw image bytes (e.g. a provider photo fetched from Graph). Returns
     * null when the bytes aren't a readable image, so callers can skip quietly.
     */
    public static function storeBinary(string $binary, ?string $previousUrl = null, bool $contain = false): ?string
    {
        if ($binary === '' || ! @imagecreatefromstring($binary)) {
            return null;
        }

        return self::store($binary, $previousUrl, $contain);
    }

    /**
     * $contain: a logo. Fitted whole inside the square on white, never
     * cropped (a wide wordmark would lose its ends), and transparency lands
     * on white rather than JPEG black.
     */
    private static function store(string $binary, ?string $previousUrl, bool $contain = false): string
    {
        $src = @imagecreatefromstring($binary);
        if (! $src) {
            abort(422, 'That image could not be read. Try a JPG, PNG, or WebP.');
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $dst = imagecreatetruecolor(self::SIZE, self::SIZE);

        if ($contain) {
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            $box = (int) round(self::SIZE * 0.84); // a little breathing room
            $scale = min($box / $w, $box / $h);
            $dw = max(1, (int) round($w * $scale));
            $dh = max(1, (int) round($h * $scale));
            imagecopyresampled($dst, $src, (int) ((self::SIZE - $dw) / 2), (int) ((self::SIZE - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
        } else {
            $side = min($w, $h);
            $srcX = (int) (($w - $side) / 2);
            $srcY = (int) (($h - $side) / 2);
            imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, self::SIZE, self::SIZE, $side, $side);
        }

        $name = 'avatars/'.Str::uuid()->toString().'.jpg';
        ob_start();
        imagejpeg($dst, null, 88);

        // No explicit visibility argument: the bucket stays private and photos
        // are served through the app (AvatarController), so confidential file
        // manager documents in the same bucket are never publicly reachable.
        $disk = config('filesystems.avatar_disk', 'local');
        Storage::disk($disk)->put($name, (string) ob_get_clean());

        self::deletePrevious($previousUrl);

        // App route that streams the photo (never a public bucket URL).
        return '/media/'.$name;
    }

    /** Remove a previously uploaded photo (leaves provider/system URLs alone). */
    public static function deletePrevious(?string $url): void
    {
        if (! $url) {
            return;
        }

        // Legacy uploads written to the local public disk (/storage/avatars/…).
        if (str_starts_with($url, '/storage/')) {
            Storage::disk('public')->delete(substr($url, strlen('/storage/')));

            return;
        }

        // Uploads on the configured avatar disk all live under avatars/. This
        // only matches our own objects, so provider/system URLs are left alone.
        $path = parse_url($url, PHP_URL_PATH) ?: '';
        if (preg_match('#(?:^|/)(avatars/[^/]+\.jpg)$#', $path, $m)) {
            Storage::disk(config('filesystems.avatar_disk', 'local'))->delete($m[1]);
        }
    }
}
