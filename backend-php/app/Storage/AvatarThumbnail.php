<?php

declare(strict_types=1);

namespace App\Storage;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The small copy of a profile photo that lists show in 28-36 px circles (members, users, role requests,
 * registrations, the portal header). It sits beside the photo as avatars/<user>/<uuid>-96.<ext>: same public
 * disk, same random never-reused key (so the 30-day immutable cache is safe and a replaced photo is a new URL),
 * same lifetime. src/components/Avatar.tsx derives the same name and falls back to the full photo when a photo
 * uploaded before thumbnails existed has none (backfill: scripts/avatar-thumbnails.php).
 */
final class AvatarThumbnail
{
    public const SIZE = 96;

    /** The thumbnail key of an uploaded avatar key, or null for anything that is not one. */
    public static function key(?string $photoPath): ?string
    {
        if ($photoPath === null || preg_match('~^(avatars/[0-9a-f-]{36}/[0-9a-f-]{36})\.(jpg|png|webp)$~', $photoPath, $m) !== 1) {
            return null;
        }
        return $m[1] . '-' . self::SIZE . '.' . $m[2];
    }

    /** Writes the thumbnail of a just-stored avatar (same decoding and checks as the photo itself). */
    public static function storeFor(string $photoPath, UploadedFile $file): void
    {
        $key = self::key($photoPath);
        if ($key !== null) {
            Storage::driver()->put('public', $key, RasterImage::process($file, 5 * 1024 * 1024, self::SIZE)['bytes']);
        }
    }

    /** Builds the thumbnail from stored photo bytes (backfill). @return bool whether one was written */
    public static function storeFromBytes(string $photoPath, string $bytes): bool
    {
        $key = self::key($photoPath);
        $image = $key === null ? false : @imagecreatefromstring($bytes);
        if ($image === false) {
            return false;
        }
        $square = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagealphablending($square, false);
        imagesavealpha($square, true);
        $side = min(imagesx($image), imagesy($image));
        imagecopyresampled($square, $image, 0, 0, intdiv(imagesx($image) - $side, 2), intdiv(imagesy($image) - $side, 2), self::SIZE, self::SIZE, $side, $side);
        ob_start();
        try {
            $ok = match (pathinfo($key, PATHINFO_EXTENSION)) {
                'png' => imagepng($square),
                'webp' => imagewebp($square, null, 80),
                default => imagejpeg($square, null, 90),
            };
            $out = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !is_string($out)) {
            return false;
        }
        Storage::driver()->put('public', $key, $out);
        return true;
    }

    /** Deletes the thumbnail that belongs to a deleted avatar (missing is fine). */
    public static function deleteFor(?string $photoPath): void
    {
        $key = self::key($photoPath);
        if ($key !== null) {
            Storage::driver()->delete('public', $key);
        }
    }
}
