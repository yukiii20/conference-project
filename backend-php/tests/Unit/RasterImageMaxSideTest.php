<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Storage\RasterImage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Pictures shown on screen are stored at a sensible size (UI_UX_IMPROVEMENT_REPORT, image performance): a 12 MP
 * phone photo uploaded as a conference logo used to be stored and served at full resolution (≈ 3.5 MB).
 */
final class RasterImageMaxSideTest extends TestCase
{
    private function upload(int $width, int $height, string $type = 'png'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 120, 200, 64));   // half transparent
        $path = tempnam(sys_get_temp_dir(), 'img');
        $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path, 90);
        return new UploadedFile($path, "test.$type", "image/$type", null, true);
    }

    /** @return array{0:int,1:int} */
    private function dimensions(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);
        self::assertIsArray($info);
        return [$info[0], $info[1]];
    }

    public function test_a_large_logo_is_scaled_down_to_the_logo_limit_keeping_its_aspect_ratio(): void
    {
        $out = RasterImage::process($this->upload(3000, 1500, 'jpeg'), 5 * 1024 * 1024, null, RasterImage::LOGO_MAX_SIDE);
        self::assertSame([1024, 512], $this->dimensions($out['bytes']));
        self::assertSame('jpg', $out['ext']);
    }

    public function test_a_tall_image_is_limited_by_its_height(): void
    {
        $out = RasterImage::process($this->upload(600, 2000), 5 * 1024 * 1024, null, RasterImage::PHOTO_MAX_SIDE);
        self::assertSame([240, 800], $this->dimensions($out['bytes']));
    }

    public function test_a_small_image_is_never_enlarged(): void
    {
        $out = RasterImage::process($this->upload(300, 200), 5 * 1024 * 1024, null, RasterImage::BANNER_MAX_SIDE);
        self::assertSame([300, 200], $this->dimensions($out['bytes']));
    }

    public function test_transparency_survives_the_resize(): void
    {
        $out = RasterImage::process($this->upload(2000, 2000), 5 * 1024 * 1024, null, RasterImage::PHOTO_MAX_SIDE);
        $image = imagecreatefromstring($out['bytes']);
        self::assertNotFalse($image);
        $alpha = (imagecolorat($image, 10, 10) >> 24) & 0x7F;
        self::assertGreaterThan(0, $alpha, 'the half-transparent fill is still transparent');
    }

    public function test_without_a_limit_print_images_keep_their_full_resolution(): void
    {
        $out = RasterImage::process($this->upload(3508, 2480, 'jpeg'), 5 * 1024 * 1024);
        self::assertSame([3508, 2480], $this->dimensions($out['bytes']));
    }
}
