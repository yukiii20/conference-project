<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Auth\AuthService;
use PHPUnit\Framework\TestCase;

/** Unknown, inactive and locked accounts must cost one full bcrypt check, like a wrong password. */
final class LoginTimingTest extends TestCase
{
    public function test_timing_equaliser_hash_is_bcrypt_at_the_account_cost(): void
    {
        $hash = (new \ReflectionClassConstant(AuthService::class, 'TIMING_EQUALISER_HASH'))->getValue();
        $info = password_get_info($hash);
        self::assertSame('bcrypt', $info['algoName']);
        self::assertSame(AuthService::BCRYPT_COST, $info['options']['cost']);
        self::assertFalse(password_verify('', $hash));
    }
}
