<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Env;
use App\Email\EmailRenderer;
use App\Modules\Auth\EmailVerification;
use Tests\TestCase;

/** Who must confirm their email, and how the built-in message renders. No database needed. */
final class EmailVerificationPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        Env::reset();
        parent::tearDown();
    }

    private static function user(?string $verifiedAt, string $createdAt): array
    {
        return ['id' => 'u-1', 'email_verified_at' => $verifiedAt, 'created_at' => $createdAt];
    }

    public function test_existing_accounts_before_the_cutoff_are_never_locked_out(): void
    {
        Env::override(['EMAIL_VERIFICATION_ENFORCED_FROM' => '2026-12-01 00:00:00.000']);
        $noAdmin = static fn (): bool => false;
        self::assertFalse(EmailVerification::mustVerify(self::user(null, '2026-11-30 23:59:59.999'), $noAdmin));
        self::assertFalse(EmailVerification::mustVerify(self::user(null, '2025-01-01 00:00:00.000'), $noAdmin));
    }

    public function test_new_unverified_accounts_must_verify(): void
    {
        Env::override(['EMAIL_VERIFICATION_ENFORCED_FROM' => '2026-12-01 00:00:00.000']);
        self::assertTrue(EmailVerification::mustVerify(self::user(null, '2026-12-01 00:00:00.000'), static fn (): bool => false));
        self::assertFalse(EmailVerification::mustVerify(self::user('2026-12-02 10:00:00.000', '2026-12-02 09:00:00.000'), static fn (): bool => false));
    }

    public function test_platform_administrators_are_never_blocked(): void
    {
        Env::override(['EMAIL_VERIFICATION_ENFORCED_FROM' => '2026-12-01 00:00:00.000']);
        self::assertFalse(EmailVerification::mustVerify(self::user(null, '2026-12-05 00:00:00.000'), static fn (): bool => true));
    }

    public function test_default_cutoff_applies_when_unset(): void
    {
        Env::override(['EMAIL_VERIFICATION_ENFORCED_FROM' => null]);
        self::assertSame(EmailVerification::DEFAULT_ENFORCED_FROM, EmailVerification::enforcedFrom());
    }

    public function test_production_refuses_a_future_cutoff(): void
    {
        $saved = [$_SERVER['NODE_ENV'] ?? null, $_SERVER['EMAIL_VERIFICATION_ENFORCED_FROM'] ?? null];
        try {
            $_SERVER['NODE_ENV'] = 'production';
            $_SERVER['EMAIL_VERIFICATION_ENFORCED_FROM'] = '2099-01-01T00:00:00Z';
            self::assertContains('EMAIL_VERIFICATION_ENFORCED_FROM', array_column(Env::parse()[1], 0));
            $_SERVER['EMAIL_VERIFICATION_ENFORCED_FROM'] = 'next week';
            self::assertContains('EMAIL_VERIFICATION_ENFORCED_FROM', array_column(Env::parse()[1], 0));
        } finally {
            [$_SERVER['NODE_ENV'], $_SERVER['EMAIL_VERIFICATION_ENFORCED_FROM']] = $saved;
            if ($saved[1] === null) {
                unset($_SERVER['EMAIL_VERIFICATION_ENFORCED_FROM']);
            }
        }
    }

    public function test_built_in_message_escapes_the_name_and_carries_the_link(): void
    {
        $body = EmailRenderer::render(EmailVerification::DEFAULT_BODY, [
            'full_name' => '<script>x</script>',
            'platform_name' => 'Conference CMS',
            'verify_url' => 'https://cms.example.org/verify-email?token=abc&conference=c1',
        ]);
        self::assertStringNotContainsString('<script>', $body['html']);
        self::assertStringContainsString('href="https://cms.example.org/verify-email?token=abc&amp;conference=c1"', $body['html']);
        self::assertStringContainsString('within 24 hours', $body['text']);
    }
}
