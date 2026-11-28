<?php

declare(strict_types=1);

namespace App\Storage;

use GdImage;

/** Reads the EXIF orientation tag from the supported image containers before re-encoding. */
final class ImageOrientation
{
    public static function apply(GdImage $image, string $bytes, string $extension): GdImage
    {
        $exif = match ($extension) {
            'jpg' => self::jpegExif($bytes),
            'png' => self::chunkExif($bytes, true),
            'webp' => self::chunkExif($bytes, false),
        };
        $orientation = self::orientation($exif);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $background = imagecolorallocatealpha($image, 0, 0, 0, 127);
        return imagerotate($image, $angle, $background) ?: throw new \RuntimeException('Could not orient the image.');
    }

    private static function jpegExif(string $bytes): string
    {
        $length = strlen($bytes);
        $offset = 2;
        while ($offset + 4 <= $length && ord($bytes[$offset++]) === 0xff) {
            while ($offset < $length && ord($bytes[$offset]) === 0xff) {
                $offset++;
            }
            if ($offset + 3 > $length) {
                break;
            }
            $marker = ord($bytes[$offset++]);
            if ($marker === 0xda || $marker === 0xd9) {
                break;
            }
            $size = unpack('n', $bytes, $offset)[1];
            if ($size < 2 || $size > $length - $offset) {
                break;
            }
            if ($marker === 0xe1 && substr($bytes, $offset + 2, 6) === "Exif\0\0") {
                return substr($bytes, $offset + 2, $size - 2);
            }
            $offset += $size;
        }
        return '';
    }

    private static function chunkExif(string $bytes, bool $png): string
    {
        $offset = $png ? 8 : 12;
        $length = strlen($bytes);
        while ($offset + 8 <= $length) {
            $type = substr($bytes, $offset + ($png ? 4 : 0), 4);
            $size = unpack($png ? 'N' : 'V', $bytes, $offset + ($png ? 0 : 4))[1];
            $offset += 8;
            if ($size > $length - $offset) {
                break;
            }
            if ($type === ($png ? 'eXIf' : 'EXIF')) {
                return substr($bytes, $offset, $size);
            }
            $offset += $size + ($png ? 4 : $size % 2);
        }
        return '';
    }

    private static function orientation(string $exif): int
    {
        if (str_starts_with($exif, "Exif\0\0")) {
            $exif = substr($exif, 6);
        }
        $length = strlen($exif);
        $order = substr($exif, 0, 4);
        if ($length < 8 || !in_array($order, ["II*\0", "MM\0*"], true)) {
            return 1;
        }
        $little = $order[0] === 'I';
        $short = $little ? 'v' : 'n';
        $long = $little ? 'V' : 'N';
        $offset = unpack($long, $exif, 4)[1];
        if ($offset < 8 || $offset + 2 > $length) {
            return 1;
        }
        $count = unpack($short, $exif, $offset)[1];
        $offset += 2;
        for ($index = 0; $index < $count && $offset + 12 <= $length; $index++, $offset += 12) {
            $entry = unpack($short . 'tag/' . $short . 'format/' . $long . 'count/' . $short . 'value', $exif, $offset);
            if ($entry['tag'] === 0x0112 && $entry['format'] === 3 && $entry['count'] === 1) {
                return $entry['value'];
            }
        }
        return 1;
    }
}
