<?php

declare(strict_types=1);

namespace App\Storage;

use App\Core\BadRequestError;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Re-encodes supported raster uploads and optionally crops to a square. */
final class RasterImage
{
    /** Decoded size limit; 25 MP covers ordinary 12-24 MP photos and bounds memory to about 100 MB per copy. */
    public const MAX_PIXELS = 25_000_000;

    /** Longest side for pictures shown on screen (UI_UX_IMPROVEMENT_REPORT: a 12 MP phone photo used as a logo was
     *  stored and sent at 4000 × 3000, 3.5 MB, for a 36–160 px display). Print images (certificate background,
     *  signatures) pass no limit and keep their full resolution. */
    public const LOGO_MAX_SIDE = 1024;
    public const BANNER_MAX_SIDE = 2400;
    public const PHOTO_MAX_SIDE = 800;

    /**
     * @param int|null $maxSide When set, an image whose longer side is larger is scaled down (aspect ratio kept);
     *                          smaller images are never enlarged.
     * @return array{bytes:string,ext:string}
     */
    public static function process(UploadedFile $file, int $maxBytes, ?int $squareSize = null, ?int $maxSide = null): array
    {
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            throw new BadRequestError('This file is too large.');
        }
        if (!$file->isValid()) {
            throw new BadRequestError('Could not read the uploaded file.');
        }
        if ($file->getSize() > $maxBytes) {
            throw new BadRequestError('This file is too large.');
        }
        $data = @file_get_contents($file->getPathname());
        $info = $data === false ? false : @getimagesizefromstring($data);
        $mime = $info['mime'] ?? '';
        $ext = match ($mime) { 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', default => null };
        if ($ext === null || $data === false) {
            throw new BadRequestError('Use a PNG, JPEG, or WEBP image.');
        }
        if (($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw new BadRequestError('Use a PNG, JPEG, or WEBP image.');
        }
        // GD decodes to ~4 bytes per pixel in PHP memory (and rotation makes a second copy). A small, highly
        // compressed file can declare 268M pixels (the old sharp-derived cap): each such upload drove a worker to
        // memory_limit (512M) and two at once exceeded the 640 MB container (code review audit, CR-8).
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new BadRequestError('This image has too many pixels. Use an image of at most 25 megapixels (for example 5000 × 5000).');
        }
        $source = @imagecreatefromstring($data);
        if ($source === false) {
            throw new BadRequestError('Use a PNG, JPEG, or WEBP image.');
        }
        $source = ImageOrientation::apply($source, $data, $ext);
        $image = $source;
        if ($squareSize !== null) {
            $width = imagesx($source);
            $height = imagesy($source);
            $side = min($width, $height);
            $x = intdiv($width - $side, 2);
            $y = intdiv($height - $side, 2);
            $image = imagecreatetruecolor($squareSize, $squareSize);
            imagealphablending($image, false);
            imagecopyresampled($image, $source, 0, 0, $x, $y, $squareSize, $squareSize, $side, $side);
        }
        if ($squareSize === null && $maxSide !== null) {
            $image = self::fitWithin($image, $maxSide);
        }
        imagesavealpha($image, true);
        ob_start();
        try {
            $ok = match ($ext) {
                'png' => imagepng($image),
                'webp' => imagewebp($image, null, 80),
                'jpg' => imagejpeg($image, null, 90),
            };
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !is_string($bytes)) throw new \RuntimeException('Could not process the uploaded image.');
        return ['bytes'=>$bytes, 'ext'=>$ext];
    }

    /** Scales $image down so its longer side is at most $maxSide, keeping transparency. */
    public static function fitWithin(\GdImage $image, int $maxSide): \GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($maxSide < 1 || max($width, $height) <= $maxSide) {
            return $image;
        }
        $scale = $maxSide / max($width, $height);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagefill($resized, 0, 0, imagecolorallocatealpha($resized, 0, 0, 0, 127));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        return $resized;
    }
}
