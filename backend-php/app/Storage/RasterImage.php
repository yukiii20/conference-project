<?php

declare(strict_types=1);

namespace App\Storage;

use App\Core\BadRequestError;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Re-encodes supported raster uploads and optionally crops to a square. */
final class RasterImage
{
    /** @return array{bytes:string,ext:string} */
    public static function process(UploadedFile $file, int $maxBytes, ?int $squareSize = null): array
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
        if (($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1 || $info[0] * $info[1] > 268435456) {
            throw new BadRequestError('Use a PNG, JPEG, or WEBP image.');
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
}
