<?php

declare(strict_types=1);

namespace App\Modules\Invitations;

use App\Core\AppError;
use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Email\InlineEmail;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Timezone;
use DateTimeImmutable;
use DateTimeZone;

final class ManageInvitationService
{
    public static function create(string $actor, string $conferenceId, array $input, array $context): array
    {
        [$id, $emailLogId, $created] = Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input, $context): array {
            if ($conn->first('SELECT id FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId]) === null) {
                throw new NotFoundError('This conference does not exist.');
            }
            $email = $input['email'];
            $role = $input['role_code'];
            $user = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]);
            $created = $user === null;
            if ($created) {
                $conn->run('INSERT INTO users (email, full_name, phone) VALUES (?, ?, ?)',
                    [$email, $input['full_name'], $input['phone']]);
                $user = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$email]);
            }
            $userId = $user['id'];
            $identity = [$conferenceId, $userId, $role];
            if ($conn->first(
                "SELECT 1 FROM conference_members WHERE conference_id = ? AND user_id = ? AND role_code = ? AND status = 'active' LIMIT 1",
                $identity,
            ) !== null) {
                throw new BadRequestError('This person already has that role in this conference.');
            }
            if ($conn->first(
                "SELECT id FROM conference_invitations WHERE conference_id = ? AND user_id = ? AND role_code = ?
                    AND status = 'pending' LIMIT 1 FOR UPDATE",
                $identity,
            ) !== null) {
                throw new AppError(409, 'This person has already been invited with that role. Use "Resend invitation" to send the email again.',
                    null, 'invitation_pending');
            }
            $id = Crypto::uuid();
            $conn->run(
                'INSERT INTO conference_invitations (id, conference_id, user_id, email, role_code, token_hash, expires_at, invited_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $userId, $email, $role, Crypto::sha256(Crypto::generateToken()), self::expiry(), $actor],
            );
            $emailLogId = self::issue($conn, [
                'id' => $id, 'conference_id' => $conferenceId, 'user_id' => $userId, 'email' => $email, 'role_code' => $role,
            ], $actor);
            self::audit($conn, $actor, $conferenceId, $id, 'member.invite', $context, [
                'email' => $email, 'role_code' => $role, 'new_account' => $created, 'user_id' => $userId,
            ]);
            return [$id, $emailLogId, $created];
        });
        return ['invitation_id' => $id, 'new_account' => $created, 'email' => self::deliver($emailLogId)];
    }

    public static function list(string $conferenceId): array
    {
        $rows = Db::query(
            "SELECT i.id, i.user_id, i.email, u.full_name, i.role_code, i.status, (i.expires_at <= NOW(3)) AS expired,
                i.expires_at, i.created_at, i.responded_at, inv.full_name AS invited_by_name,
                e.status AS email_status, e.error_message AS email_error
            FROM conference_invitations i JOIN users u ON u.id = i.user_id
            LEFT JOIN users inv ON inv.id = i.invited_by LEFT JOIN email_logs e ON e.id = i.email_log_id
            WHERE i.conference_id = ? ORDER BY i.status = 'pending' DESC, i.created_at DESC LIMIT 200",
            [$conferenceId],
        );
        foreach ($rows as &$row) {
            $row['expired'] = (bool) $row['expired'];
        }
        return $rows;
    }

    public static function resend(string $actor, string $conferenceId, string $id, array $context): array
    {
        $emailLogId = Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $context): int {
            $row = self::lock($conn, $conferenceId, $id);
            if ($row['status'] !== 'pending') {
                throw new ConflictError("This invitation was already {$row['status']}. Invite the person again instead.");
            }
            $emailLogId = self::issue($conn, $row, $actor);
            self::audit($conn, $actor, $conferenceId, $id, 'member.invitation_resend', $context);
            return $emailLogId;
        });
        return ['email' => self::deliver($emailLogId)];
    }

    public static function cancel(string $actor, string $conferenceId, string $id, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $context): void {
            $row = self::lock($conn, $conferenceId, $id);
            if ($row['status'] !== 'pending') {
                throw new ConflictError("This invitation was already {$row['status']}.");
            }
            $conn->run("UPDATE conference_invitations SET status = 'cancelled', responded_at = NOW(3) WHERE id = ?", [$id]);
            self::audit($conn, $actor, $conferenceId, $id, 'member.invitation_cancel', $context,
                ['status' => 'cancelled'], ['status' => 'pending']);
        });
    }

    private static function lock(Connection $conn, string $conferenceId, string $id): array
    {
        return $conn->first(
            'SELECT id, conference_id, user_id, email, role_code, status
            FROM conference_invitations WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE',
            [$id, $conferenceId],
        ) ?? throw new NotFoundError('This invitation does not exist.');
    }

    private static function issue(Connection $conn, array $invitation, string $actor): int
    {
        $token = Crypto::generateToken();
        $expires = self::expiry();
        $info = $conn->first(
            'SELECT c.name AS conference_name, c.code AS conference_code, c.slug, u.full_name, inv.full_name AS inviter_name
            FROM conferences c JOIN users u ON u.id = ? LEFT JOIN users inv ON inv.id = ? WHERE c.id = ? LIMIT 1',
            [$invitation['user_id'], $actor, $invitation['conference_id']],
        ) ?? throw new NotFoundError('This conference does not exist.');
        $roleName = AuthService::roleLabel($invitation['role_code']);
        $base = Env::get('APP_URL');
        $data = [
            'full_name' => $info['full_name'],
            'conference_name' => $info['conference_name'],
            'conference_code' => $info['conference_code'],
            'role_name' => $roleName,
            'inviter_name' => $info['inviter_name'] ?? 'The organisers',
            'accept_url' => "$base/invitations/accept?token=$token",
            'sign_in_url' => $base . '/c/' . rawurlencode($info['slug']) . '/login',
            'expires_at' => $expires->setTimezone(new DateTimeZone(Timezone::PLATFORM))->format('j F Y \a\t g:i a'),
        ];
        $template = $conn->first(
            "SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'member_invitation' LIMIT 1",
        );
        $subject = $template === null
            ? "[{$info['conference_code']}] You are invited to {$info['conference_name']} as $roleName"
            : EmailQueue::render($template['subject'], $data);
        $emailLogId = EmailQueue::queue($conn, [
            'userId' => $invitation['user_id'], 'conferenceId' => $invitation['conference_id'],
            'recipientEmail' => $invitation['email'], 'templateKey' => 'member_invitation',
            'subject' => $subject, 'templateData' => $data, 'entityType' => 'conference_invitations', 'entityId' => $invitation['id'],
        ]);
        $conn->run('UPDATE conference_invitations SET token_hash = ?, expires_at = ?, email_log_id = ?, invited_by = ? WHERE id = ?',
            [Crypto::sha256($token), $expires, $emailLogId, $actor, $invitation['id']]);
        return $emailLogId;
    }

    private static function expiry(): DateTimeImmutable
    {
        return Crypto::now()->modify('+7 days');
    }

    private static function deliver(int $emailLogId): array
    {
        $warning = Env::isProduction() && Env::get('EMAIL_MODE') === 'console'
            ? 'Email sending is not set up on the server (EMAIL_MODE=console), so the invitation email was only written to the server log. Set up Brevo (EMAIL_MODE=brevo) to deliver it.'
            : null;
        return InlineEmail::sendQueued($emailLogId) + ['warning' => $warning];
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $id, string $action,
        array $context, ?array $new = null, ?array $old = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => $action,
            'entityType' => 'conference_invitations', 'entityId' => $id, 'oldValues' => $old, 'newValues' => $new,
            'ipAddress' => $context['ipAddress'] ?? null, 'userAgent' => $context['userAgent'] ?? null,
        ]);
    }
}
