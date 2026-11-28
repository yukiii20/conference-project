<?php

declare(strict_types=1);

namespace App\Modules\Me;

use App\Core\BadRequestError;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Re-encodes supported raster uploads and applies a deterministic square center crop. */
final class ProfilePhoto
{
    /** @return array{bytes:string,ext:string} */
    public static function process(UploadedFile $file): array
    {
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            throw new BadRequestError('This file is too large.');
        }
        if (!$file->isValid()) {
            throw new BadRequestError('Could not read the uploaded file.');
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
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
        $width = imagesx($source); $height = imagesy($source);
        $side = min($width, $height); $x = intdiv($width - $side, 2); $y = intdiv($height - $side, 2);
        $square = imagecreatetruecolor(512, 512);
        imagealphablending($square, false); imagesavealpha($square, true);
        imagecopyresampled($square, $source, 0, 0, $x, $y, 512, 512, $side, $side);
        ob_start();
        $ok = match ($ext) { 'png' => imagepng($square), 'webp' => imagewebp($square, null, 80), default => imagejpeg($square, null, 90) };
        $bytes = ob_get_clean(); imagedestroy($source); imagedestroy($square);
        if (!$ok || !is_string($bytes)) throw new \RuntimeException('Could not process the uploaded image.');
        return ['bytes'=>$bytes, 'ext'=>$ext];
    }
}
