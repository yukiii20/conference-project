<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Me\MeRoutes;
use PHPUnit\Framework\TestCase;

/** Replacing or removing a profile photo deletes only that user's own stored avatar (code review audit, CR-2). */
final class OwnAvatarGuardTest extends TestCase
{
    private function own(string $user, mixed $path): bool
    {
        $method = new \ReflectionMethod(MeRoutes::class, 'isOwnAvatar');
        return $method->invoke(null, $user, $path);
    }

    public function test_only_the_users_own_avatar_keys_are_deletable(): void
    {
        $u = '11111111-1111-4111-8111-111111111111';
        self::assertTrue($this->own($u, "avatars/$u/22222222-2222-4222-8222-222222222222.png"));
        self::assertFalse($this->own($u, 'avatars/33333333-3333-4333-8333-333333333333/x.png'), 'another user');
        self::assertFalse($this->own($u, 'logos/conference.png'), 'a conference logo');
        self::assertFalse($this->own($u, "avatars/$u/../../logos/conference.png"), 'traversal');
        self::assertFalse($this->own($u, "avatars/{$u}x/a.png"), 'prefix of a longer id');
        self::assertFalse($this->own($u, null));
        self::assertFalse($this->own($u, ''));
    }
}
