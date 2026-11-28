<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseThreeAuthorizationTest extends TestCase
{
    #[DataProvider('protectedRoutes')]
    public function test_protected_route_requires_a_session(string $method, string $path): void
    {
        $this->call($method, '/api/' . $path)
            ->assertStatus(401)
            ->assertJsonPath('error.message', 'You must be signed in.');
    }

    public static function protectedRoutes(): array
    {
        return [
            ['GET', 'me/profile'],
            ['PATCH', 'me/profile'],
            ['POST', 'me/photo'],
            ['DELETE', 'me/photo'],
            ['GET', 'me/notifications'],
            ['POST', 'me/notifications/read-all'],
            ['POST', 'me/notifications/unknown/read'],
            ['GET', 'me/chair-sessions'],
            ['GET', 'me/certificates'],
            ['GET', 'admin/platform-settings'],
            ['PATCH', 'admin/platform-settings'],
        ];
    }
}
