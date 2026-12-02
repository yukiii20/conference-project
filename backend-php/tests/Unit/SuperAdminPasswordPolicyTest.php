<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Admin\SuperAdminProvisioner;
use PHPUnit\Framework\TestCase;

/** The CLI-provisioned administrator password policy (DB-backed checks: run-integration.php [6]). */
final class SuperAdminPasswordPolicyTest extends TestCase
{
    public function test_strong_password_is_accepted(): void
    {
        self::assertSame([], SuperAdminProvisioner::passwordProblems('Correct-Horse-9-Battery', 'owner@university.edu'));
    }

    public function test_weak_passwords_are_refused(): void
    {
        foreach ([
            'Short!1a',                       // under 12 characters
            'alllowercase-123',               // no uppercase
            'NoDigitsHere!!x',                // no number
            'NoSymbolsHere123',               // no symbol
            'Owner-Password-1',               // contains the email name
        ] as $password) {
            self::assertNotSame([], SuperAdminProvisioner::passwordProblems($password, 'owner@university.edu'), $password);
        }
    }

    public function test_passwords_beyond_bcrypt_limit_are_refused(): void
    {
        $seventyTwo = str_repeat('Aa1!', 18);
        self::assertSame(72, strlen($seventyTwo));
        self::assertSame([], SuperAdminProvisioner::passwordProblems($seventyTwo, 'owner@university.edu'));
        self::assertNotSame([], SuperAdminProvisioner::passwordProblems($seventyTwo . 'x', 'owner@university.edu'));
        // Multi-byte characters count in bytes, as bcrypt does: 25 x 3 bytes = 75 bytes.
        self::assertNotSame([], SuperAdminProvisioner::passwordProblems('Aa1!' . str_repeat('€', 25), 'owner@university.edu'));
    }
}
