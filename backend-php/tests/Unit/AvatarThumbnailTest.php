<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Storage\AvatarThumbnail;
use PHPUnit\Framework\TestCase;

/** The list thumbnail of a profile photo: same folder, same random key, "-96" suffix; nothing else gets one. */
final class AvatarThumbnailTest extends TestCase
{
    public function test_only_uploaded_avatars_have_a_thumbnail_key(): void
    {
        $u = '11111111-1111-4111-8111-111111111111';
        $k = '22222222-2222-4222-8222-222222222222';
        self::assertSame("avatars/$u/$k-96.jpg", AvatarThumbnail::key("avatars/$u/$k.jpg"));
        self::assertSame("avatars/$u/$k-96.webp", AvatarThumbnail::key("avatars/$u/$k.webp"));
        self::assertNull(AvatarThumbnail::key("avatars/$u/$k-96.jpg"), 'a thumbnail has no thumbnail');
        self::assertNull(AvatarThumbnail::key('speakers/abc/photo.jpg'), 'speaker photos are not avatars');
        self::assertNull(AvatarThumbnail::key("avatars/$u/../logos/$k.jpg"), 'traversal');
        self::assertNull(AvatarThumbnail::key("avatars/$u/$k.gif"));
        self::assertNull(AvatarThumbnail::key(null));
    }
}
