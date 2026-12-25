<?php

declare(strict_types=1);

namespace App\Storage;

use App\Core\BadRequestError;
use App\Support\Crypto;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PublicImage
{
    /** The callback persists the new key and returns the previous key. */
    public static function replace(array $files, string $folder, int $maxBytes, callable $set, ?int $square = null, ?int $maxSide = null): string
    {
        $file = $files['file'] ?? null;
        if (array_diff_key($files, ['file' => true]) || is_array($file)) {
            throw new BadRequestError('Could not read the uploaded file.');
        }
        if (!$file instanceof UploadedFile) {
            throw new BadRequestError('Choose an image to upload.');
        }
        $image = RasterImage::process($file, $maxBytes, $square, $maxSide);
        $key = $folder . '/' . Crypto::uuid() . '.' . $image['ext'];
        $driver = Storage::driver();
        $driver->put('public', $key, $image['bytes']);
        try {
            $previous = $set($key);
        } catch (\Throwable $error) {
            $driver->delete('public', $key);
            throw $error;
        }
        self::delete($previous);
        return $key;
    }

    public static function delete(?string $key): void
    {
        if ($key !== null && $key !== '') {
            Storage::driver()->delete('public', $key);
        }
    }
}
