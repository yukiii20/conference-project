<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\BadRequestError;
use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Email\InlineEmail;
use App\Http\AfterResponse;
use App\Http\Res;
use App\Support\Audit;
use App\Support\Crypto;

/**
 * Email-address verification (PHP-only; the frozen Node reference has none).
 *
 * Uses the existing schema: users.email_verified_at and auth_tokens purpose 'email_verification'.
 * Tokens are 32 random bytes, stored only as SHA-256, valid for 24 hours, single-use (consumed
 * atomically), and every new token invalidates the user's earlier ones.
 *
 * Who must verify: accounts created at or after EMAIL_VERIFICATION_ENFORCED_FROM (default
 * DEFAULT_ENFORCED_FROM). Earlier accounts are grandfathered, so no existing account is locked out,
 * and platform administrators are always exempt, so administrator access is never blocked.
 * Following an invitation or password-reset link also proves the address and marks it verified.
 */
final class EmailVerification
{
    public const TOKEN_TTL_MS = 24 * 60 * 60 * 1000;
    public const DEFAULT_ENFORCED_FROM = '2026-12-01 00:00:00.000';
    public const NOT_VERIFIED_CODE = 'email_not_verified';
    public const NOT_VERIFIED_MESSAGE = 'Confirm your email address before signing in. Use the link we emailed you, or ask for a new one.';
    public const TEMPLATE_KEY = 'email_verification';
    /** Minimum gap between two verification emails to the same account. */
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const INVALID_MESSAGE = 'This confirmation link is invalid or has expired. Ask for a new one.';

    /** Built-in body used when no email_templates row exists for this key (admins may add one). */
    public const DEFAULT_SUBJECT = 'Confirm your email address';
    public const DEFAULT_BODY = '<p>Hello {{full_name}},</p>'
        . '<p>Please confirm the email address for your {{platform_name}} account by opening the link below within 24 hours.</p>'
        . '<p><a href="{{verify_url}}">Confirm my email address</a></p>'
        . '<p>If you did not create this account, you can ignore this email.</p>';

    public static function enforcedFrom(): string
    {
        $value = Env::get('EMAIL_VERIFICATION_ENFORCED_FROM');
        return is_string($value) && $value !== '' ? $value : self::DEFAULT_ENFORCED_FROM;
    }

    /**
     * @param array{id: string, email_verified_at: mixed, created_at: mixed} $user
     * @param (callable(string): bool)|null $isPlatformAdmin defaults to the database lookup
     */
    public static function mustVerify(array $user, ?callable $isPlatformAdmin = null): bool
    {
        if ($user['email_verified_at'] !== null) {
            return false;
        }
        $created = Crypto::toMs($user['created_at']);
        $from = Crypto::toMs(new \DateTimeImmutable(self::enforcedFrom(), new \DateTimeZone('UTC')));
        if ($created < $from) {
            return false;
        }
        $isPlatformAdmin ??= AuthService::hasPlatformAdminRole(...);
        return !$isPlatformAdmin((string) $user['id']);
    }

    /**
     * Invalidates earlier tokens, stores a new one and queues the email inside the caller's
     * transaction. Returns the queued email_logs id; callers deliver it with deliverAfterResponse().
     */
    public static function issue(Connection $conn, string $userId, string $email, string $fullName, ?string $conferenceSlug = null, ?string $conferenceId = null): int
    {
        $conn->run(
            "UPDATE auth_tokens SET used_at = NOW(3) WHERE user_id = ? AND purpose = 'email_verification' AND used_at IS NULL",
            [$userId],
        );
        $rawToken = Crypto::generateToken();
        $conn->run(
            "INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at) VALUES (?, 'email_verification', ?, ?)",
            [$userId, Crypto::sha256($rawToken), Crypto::nowPlusMs(self::TOKEN_TTL_MS)],
        );
        $url = Env::get('APP_URL') . '/verify-email?token=' . $rawToken
            . ($conferenceSlug !== null && $conferenceSlug !== '' ? '&conference=' . Res::encodeURIComponent($conferenceSlug) : '');
        $data = ['full_name' => $fullName, 'platform_name' => AuthService::PLATFORM_NAME, 'verify_url' => $url];
        $template = $conn->first(
            'SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = ? LIMIT 1',
            [self::TEMPLATE_KEY],
        );
        return EmailQueue::queue($conn, [
            'userId' => $userId,
            'conferenceId' => $conferenceId,
            'recipientEmail' => $email,
            'templateKey' => self::TEMPLATE_KEY,
            'subject' => EmailQueue::render($template['subject'] ?? self::DEFAULT_SUBJECT, $data),
            'templateData' => $data,
            'entityType' => 'users',
            'entityId' => $userId,
        ]);
    }

    /**
     * Sends the just-queued message after the response is flushed: the client cannot time the
     * difference between "sent" and "nothing to send", and the email safety guards still apply.
     */
    public static function deliverAfterResponse(int $emailLogId): void
    {
        AfterResponse::defer(static fn () => InlineEmail::sendQueued($emailLogId));
    }

    /** Consumes a token and marks the address verified. @return array{userId: string} */
    public static function verify(string $token, array $ctx = []): array
    {
        return Db::tx(null, static function (Connection $conn) use ($token, $ctx): array {
            $row = $conn->first(
                "SELECT id, user_id FROM auth_tokens
                 WHERE token_hash = ? AND purpose = 'email_verification' AND used_at IS NULL AND expires_at > NOW(3)
                 LIMIT 1 FOR UPDATE",
                [Crypto::sha256($token)],
            );
            if ($row === null) {
                throw new BadRequestError(self::INVALID_MESSAGE);
            }
            $consumed = $conn->run(
                'UPDATE auth_tokens SET used_at = NOW(3) WHERE id = ? AND used_at IS NULL AND expires_at > NOW(3)',
                [$row['id']],
            );
            if ($consumed->affectedRows !== 1) {
                throw new BadRequestError(self::INVALID_MESSAGE);
            }
            $conn->run('SET @app_user_id = ?', [$row['user_id']]);
            self::markVerified($conn, (string) $row['user_id']);
            Audit::insert($conn, [
                'actorUserId' => $row['user_id'],
                'action' => 'user.verify_email',
                'entityType' => 'users',
                'entityId' => $row['user_id'],
                'ipAddress' => $ctx['ipAddress'] ?? null,
                'userAgent' => $ctx['userAgent'] ?? null,
            ]);
            return ['userId' => (string) $row['user_id']];
        });
    }

    /** A followed invitation, reset or verification link proves the address. Idempotent. */
    public static function markVerified(Connection $conn, string $userId): void
    {
        $conn->run('UPDATE users SET email_verified_at = NOW(3) WHERE id = ? AND email_verified_at IS NULL', [$userId]);
        $conn->run(
            "UPDATE auth_tokens SET used_at = NOW(3) WHERE user_id = ? AND purpose = 'email_verification' AND used_at IS NULL",
            [$userId],
        );
    }

    /**
     * Resend: always the same outcome for the caller. A new link is sent only when the account
     * exists, is active, must verify, is unverified, and the last link is older than the cooldown.
     */
    public static function resend(string $email, ?string $conferenceRef = null): void
    {
        $user = Db::pool()->first(
            'SELECT id, email, full_name, status, email_verified_at, created_at FROM users WHERE email = ? LIMIT 1',
            [$email],
        );
        if ($user === null || $user['status'] !== 'active' || !self::mustVerify($user)) {
            return;
        }
        $recent = Db::pool()->first(
            "SELECT 1 FROM auth_tokens WHERE user_id = ? AND purpose = 'email_verification'
             AND created_at > NOW(3) - INTERVAL ? SECOND LIMIT 1",
            [$user['id'], self::RESEND_COOLDOWN_SECONDS],
        );
        if ($recent !== null) {
            return;
        }
        $conference = $conferenceRef !== null && $conferenceRef !== '' ? AuthService::findConference($conferenceRef, true) : null;
        $logId = Db::tx((string) $user['id'], static fn (Connection $conn): int => self::issue(
            $conn, (string) $user['id'], (string) $user['email'], (string) $user['full_name'],
            $conference['slug'] ?? null, $conference['id'] ?? null,
        ));
        self::deliverAfterResponse($logId);
    }
}
