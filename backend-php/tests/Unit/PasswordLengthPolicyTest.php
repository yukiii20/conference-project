<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Auth\AuthValidation;
use PHPUnit\Framework\TestCase;

/**
 * SEC-06: passwords are refused beyond bcrypt's 72-byte input limit instead of being silently
 * truncated. The message must stay identical to src/lib/validation.ts (PASSWORD_TOO_LONG_MESSAGE,
 * checked by src/lib/validation.test.ts).
 */
final class PasswordLengthPolicyTest extends TestCase
{
    private const MESSAGE = 'Password must be at most 72 bytes long.';

    /** @return list<string> */
    private static function messages(string $password): array
    {
        $r = AuthValidation::password()->safeParse($password);
        return array_map(static fn (array $i): string => (string) $i['message'], $r['issues']);
    }

    public function test_seventy_two_bytes_is_accepted(): void
    {
        $p = str_repeat('Aa1!', 18);
        self::assertSame(72, strlen($p));
        self::assertSame([], self::messages($p));
    }

    public function test_longer_password_is_refused_with_the_shared_message(): void
    {
        self::assertSame([self::MESSAGE], self::messages(str_repeat('Aa1!', 18) . 'x'));
    }

    public function test_limit_counts_utf8_bytes_like_bcrypt(): void
    {
        // 4 ASCII + 25 x 3-byte characters = 79 bytes but only 29 characters.
        self::assertSame([self::MESSAGE], self::messages('Aa1!' . str_repeat('€', 25)));
    }

    public function test_sign_in_schema_has_no_maximum(): void
    {
        // Existing accounts can always sign in; the limit applies only where a password is set.
        $r = AuthValidation::adminLogin()->safeParse(['email' => 'a@b.co', 'password' => str_repeat('x', 200)]);
        self::assertTrue($r['success']);
    }
}
