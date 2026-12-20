<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\BadRequestError;
use App\Storage\RasterImage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** An image is refused from its declared size before GD decodes it (code review audit, CR-8). */
final class RasterImagePixelLimitTest extends TestCase
{
    /** A PNG signature + IHDR chunk only: enough for getimagesizefromstring, a few dozen bytes on disk. */
    private function pngHeader(int $width, int $height): UploadedFile
    {
        $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $bytes = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr));
        $path = tempnam(sys_get_temp_dir(), 'px');
        file_put_contents($path, $bytes);
        return new UploadedFile($path, 'big.png', 'image/png', null, true);
    }

    public function test_an_image_declaring_more_than_25_megapixels_is_refused_before_decoding(): void
    {
        $memoryBefore = memory_get_usage();
        try {
            RasterImage::process($this->pngHeader(6000, 6000), 5 * 1024 * 1024);
            self::fail('expected a refusal');
        } catch (BadRequestError $e) {
            self::assertStringContainsString('25 megapixels', $e->getMessage());
        }
        self::assertLessThan(8 * 1024 * 1024, memory_get_usage() - $memoryBefore, 'nothing was decoded');
    }

    public function test_the_limit_is_25_million_pixels(): void
    {
        self::assertSame(25_000_000, RasterImage::MAX_PIXELS);
    }
}
