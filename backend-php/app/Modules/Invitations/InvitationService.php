<?php

declare(strict_types=1);

namespace App\Modules\Invitations;

use App\Auth\SessionUser;
use App\Core\AppError;
use App\Core\BadRequestError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\AuthValidation;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Notifications;
use DateTimeImmutable;
use DateTimeZone;

/** Public conference invitation flows from server/src/modules/invitations/service.ts. */
final class InvitationService
{
    /** @return array<string,mixed> */
    private static function load(string $token, bool $forUpdate = false, ?Connection $conn = null): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,200}$/D', $token)) {
            throw self::invalidLink();
        }
        $sql = "SELECT i.id, i.conference_id, i.user_id, i.email, i.role_code, i.status, i.expires_at, i.invited_by,
                       inv.full_name AS inviter_name, u.full_name, u.password_hash, u.status AS user_status,
                       u.failed_login_count, u.locked_until
                FROM conference_invitations i
                JOIN users u ON u.id = i.user_id
                LEFT JOIN users inv ON inv.id = i.invited_by
                WHERE i.token_hash = ? LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
        $row = ($conn ?? Db::pool())->first($sql, [Crypto::sha256($token)]);
        if ($row === null) {
            throw self::invalidLink();
        }
        return $row;
    }

    private static function invalidLink(): AppError
    {
        return new AppError(404, 'This invitation link is not valid. It may have been replaced by a newer invitation email.', null, 'invitation_invalid');
    }

    private static function dateTime(mixed $value): DateTimeImmutable
    {
        return $value instanceof DateTimeImmutable
            ? $value->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
    }

    /** @param array<string,mixed> $row */
    private static function assertUsable(array $row): void
    {
        if ($row['status'] === 'accepted') {
            throw new AppError(410, 'This invitation has already been accepted. Sign in at the conference to continue.', null, 'invitation_used');
        }
        if ($row['status'] === 'declined') {
            throw new AppError(410, 'This invitation was declined. Ask the organisers to invite you again.', null, 'invitation_used');
        }
        if ($row['status'] === 'cancelled') {
            throw new AppError(410, 'The organisers cancelled this invitation.', null, 'invitation_cancelled');
        }
        $expiresAt = self::dateTime($row['expires_at']);
        if ($expiresAt->getTimestamp() * 1000 + (int) $expiresAt->format('v') <= Crypto::nowMs()) {
            throw new AppError(410, 'This invitation has expired. Ask the organisers to send it again.', null, 'invitation_expired');
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function conference(array $row): array
    {
        $conference = AuthService::findConference((string) $row['conference_id'], false);
        if ($conference === null) {
            throw new AppError(410, 'This conference is no longer available.', null, 'invitation_cancelled');
        }
        return $conference;
    }

    /** @return array<string,mixed> */
    public static function getByToken(string $token): array
    {
        $row = self::load($token);
        self::assertUsable($row);
        $conference = self::conference($row);
        $expiry = self::dateTime($row['expires_at']);
        return [
            'conference' => [
                'id' => $conference['id'], 'name' => $conference['name'], 'slug' => $conference['slug'],
                'logo_path' => $conference['logo_path'], 'primary_color' => $conference['primary_color'],
            ],
            'role_code' => $row['role_code'],
            'role_name' => AuthService::roleLabel((string) $row['role_code']),
            'inviter_name' => $row['inviter_name'],
            'email' => $row['email'],
            'full_name' => $row['full_name'],
            'expires_at' => $expiry->format('Y-m-d\TH:i:s.v\Z'),
            'needs_password' => !$row['password_hash'],
        ];
    }

    /** @return array{userId:string,conference:array<string,mixed>} */
    public static function accept(string $token, ?string $password, ?SessionUser $sessionUser, array $ctx = []): array
    {
        $preview = self::load($token);
        self::assertUsable($preview);
        $conference = self::conference($preview);
        if ($preview['user_status'] !== 'active') {
            throw new AppError(403, 'This account is not active. Contact the organisers.', null, 'account_inactive');
        }

        $newPasswordHash = null;
        if (!$preview['password_hash']) {
            if ($password === null || $password === '') {
                throw new BadRequestError('Choose a password to create your account.', ['password' => 'Choose a password.']);
            }
            $parsed = AuthValidation::password()->safeParse($password);
            if (!$parsed['success']) {
                $message = $parsed['issues'][0]['message'] ?? 'Choose a stronger password.';
                throw new BadRequestError($message, ['password' => $message]);
            }
            $newPasswordHash = AuthService::hashPassword($password);
        } elseif ($sessionUser?->id !== $preview['user_id'] || $sessionUser->isAdminSession) {
            $wrong = static fn () => new AppError(401, 'Sign in with the password of this account to accept.', ['password' => 'This password is not correct for this account.'], 'sign_in_required');
            if ($password === null || $password === '') {
                throw $wrong();
            }
            if ($preview['locked_until'] !== null && self::dateTime($preview['locked_until'])->getTimestamp() * 1000 + (int) self::dateTime($preview['locked_until'])->format('v') > Crypto::nowMs()) {
                throw new AppError(429, 'Too many wrong passwords. Try again later, or reset your password.', null, 'account_locked');
            }
            if (!AuthService::verifyPassword($password, (string) $preview['password_hash'])) {
                AuthService::recordFailedLogin((string) $preview['user_id']);
                throw $wrong();
            }
        }

        Db::tx((string) $preview['user_id'], static function (Connection $conn) use ($token, $newPasswordHash, $ctx): void {
            $row = self::load($token, true, $conn);
            self::assertUsable($row);
            if ($newPasswordHash !== null) {
                $conn->run('UPDATE users SET password_hash = ? WHERE id = ? AND password_hash IS NULL', [$newPasswordHash, $row['user_id']]);
            }
            $conn->run("UPDATE conference_invitations SET status = 'accepted', responded_at = NOW(3) WHERE id = ?", [$row['id']]);
            // The invitation was e-mailed to this address, so following it proves the address (EmailVerification's
            // rule). Without this an account created by the invitation could sign in now but was refused at its next
            // sign-in as "not confirmed" (code review coverage audit, CR-3).
            \App\Modules\Auth\EmailVerification::markVerified($conn, (string) $row['user_id']);
            $updated = $conn->run(
                "UPDATE conference_members SET status = 'active' WHERE conference_id = ? AND user_id = ? AND role_code = ?",
                [$row['conference_id'], $row['user_id'], $row['role_code']],
            );
            if ($updated->affectedRows === 0) {
                $conn->run(
                    'INSERT INTO conference_members (conference_id, user_id, role_code, added_by) VALUES (?, ?, ?, ?)',
                    [$row['conference_id'], $row['user_id'], $row['role_code'], $row['invited_by']],
                );
            }
            Audit::insert($conn, [
                'actorUserId' => $row['user_id'], 'conferenceId' => $row['conference_id'],
                'action' => 'member.invitation_accept', 'entityType' => 'conference_invitations', 'entityId' => $row['id'],
                'newValues' => ['role_code' => $row['role_code'], 'set_password' => $newPasswordHash !== null],
                'ipAddress' => $ctx['ipAddress'] ?? null, 'userAgent' => $ctx['userAgent'] ?? null,
            ]);
            if ($row['invited_by']) {
                Notifications::notifyUser($conn, [
                    'userId' => $row['invited_by'], 'conferenceId' => $row['conference_id'], 'type' => 'system',
                    'title' => 'Invitation accepted',
                    'body' => $row['full_name'] . ' accepted your invitation as ' . AuthService::roleLabel((string) $row['role_code']) . '.',
                ]);
            }
        });
        return ['userId' => (string) $preview['user_id'], 'conference' => $conference];
    }

    /** @return array{conference_slug:string} */
    public static function decline(string $token, array $ctx = []): array
    {
        $preview = self::load($token);
        self::assertUsable($preview);
        $conference = self::conference($preview);
        Db::tx((string) $preview['user_id'], static function (Connection $conn) use ($token, $conference, $ctx): void {
            $row = self::load($token, true, $conn);
            self::assertUsable($row);
            $conn->run("UPDATE conference_invitations SET status = 'declined', responded_at = NOW(3) WHERE id = ?", [$row['id']]);
            Audit::insert($conn, [
                'actorUserId' => $row['user_id'], 'conferenceId' => $row['conference_id'],
                'action' => 'member.invitation_decline', 'entityType' => 'conference_invitations', 'entityId' => $row['id'],
                'ipAddress' => $ctx['ipAddress'] ?? null, 'userAgent' => $ctx['userAgent'] ?? null,
            ]);
            if ($row['invited_by']) {
                Notifications::notifyUser($conn, [
                    'userId' => $row['invited_by'], 'conferenceId' => $row['conference_id'], 'type' => 'system',
                    'title' => 'Invitation declined',
                    'body' => $row['full_name'] . ' declined the invitation as ' . AuthService::roleLabel((string) $row['role_code']) . '.',
                    'linkPath' => '/c/' . rawurlencode((string) $conference['slug']) . '/login',
                ]);
            }
        });
        return ['conference_slug' => (string) $conference['slug']];
    }
}
