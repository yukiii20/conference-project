<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Storage\FileSend;
use PHPUnit\Framework\TestCase;

/**
 * Public images are stored under a fresh random key per upload and never overwritten, so they may be cached long and
 * marked immutable; private files stay `private, no-store` (sendStoredFile). UI_UX_IMPROVEMENT_REPORT.
 */
final class PublicFileCacheTest extends TestCase
{
    public function test_public_files_are_cached_for_30_days_as_immutable(): void
    {
        self::assertSame('public, max-age=2592000, immutable', FileSend::PUBLIC_FILE_CACHE_CONTROL);
    }

    public function test_every_public_image_upload_writes_a_new_random_key(): void
    {
        foreach ([
            'app/Storage/PublicImage.php',
            'app/Modules/Conferences/ManageRoutes.php',
            'app/Modules/Me/MeRoutes.php',
            'app/Modules/Certificates/CertificateService.php',
        ] as $file) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            self::assertMatchesRegularExpression('/Crypto::uuid\(\)/', $source, "$file names public files with a UUID");
        }
    }
}
