<?php

declare(strict_types=1);

namespace App\Modules\RoleRequests;

use App\Core\BadRequestError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Http\Middleware\Guards;
use App\Support\Audit;
use App\Support\Notifications;

final class RoleRequestService
{
    private const PERMISSION = 'members.manage';
    private const MISSING = 'This role request no longer exists.';

    public static function list(string $actorId, string $conferenceId, ?string $status): array
    {
        Guards::assertConferencePermission($actorId, $conferenceId, self::PERMISSION);
        $clause = $status === null ? '' : 'AND rr.status = ?';
        $params = $status === null ? [$conferenceId] : [$conferenceId, $status];
        return Db::query(
            "SELECT rr.id, rr.role_code, rr.status, rr.reject_reason, rr.created_at, rr.reviewed_at,
                u.id AS applicant_id, u.full_name AS applicant_name, u.email AS applicant_email, u.phone AS applicant_phone
            FROM role_requests rr JOIN users u ON u.id = rr.user_id
            WHERE rr.conference_id = ? $clause ORDER BY rr.created_at DESC",
            $params,
        );
    }

    public static function approve(string $actorId, string $requestId): void
    {
        $target = Db::pool()->first('SELECT conference_id FROM role_requests WHERE id = ? LIMIT 1', [$requestId]);
        if ($target === null) {
            throw new NotFoundError(self::MISSING);
        }
        Guards::assertConferencePermission($actorId, $target['conference_id'], self::PERMISSION);

        Db::tx($actorId, static function (Connection $conn) use ($actorId, $requestId): void {
            $row = $conn->first(
                'SELECT user_id, conference_id, role_code, status FROM role_requests WHERE id = ? FOR UPDATE',
                [$requestId],
            );
            if ($row === null) {
                throw new NotFoundError(self::MISSING);
            }
            if ($row['status'] !== 'pending') {
                throw new BadRequestError('This request has already been reviewed.');
            }
            $conn->run("UPDATE role_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(3) WHERE id = ?",
                [$actorId, $requestId]);
            $membership = [$row['conference_id'], $row['user_id'], $row['role_code']];
            $update = $conn->run(
                "UPDATE conference_members SET status = 'active' WHERE conference_id = ? AND user_id = ? AND role_code = ?",
                $membership,
            );
            if ($update->affectedRows === 0) {
                $conn->run('INSERT INTO conference_members (conference_id, user_id, role_code, added_by) VALUES (?, ?, ?, ?)',
                    [...$membership, $actorId]);
            }
            Audit::insert($conn, [
                'actorUserId' => $actorId,
                'conferenceId' => $row['conference_id'],
                'action' => 'role_request.approve',
                'entityType' => 'role_requests',
                'entityId' => $requestId,
                'newValues' => ['role_code' => $row['role_code'], 'user_id' => $row['user_id']],
            ]);
            self::notifyApproval($conn, $requestId, $row);
        });
    }

    private static function notifyApproval(Connection $conn, string $requestId, array $row): void
    {
        $target = $conn->first(
            'SELECT u.full_name, u.email, c.name, c.code, c.slug FROM role_requests rr
            JOIN users u ON u.id = rr.user_id JOIN conferences c ON c.id = rr.conference_id
            WHERE rr.id = ? LIMIT 1',
            [$requestId],
        );
        if ($target === null) {
            throw new NotFoundError(self::MISSING);
        }
        $template = $conn->first(
            "SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'role_request_approved' LIMIT 1",
        );
        $role = $row['role_code'];
        $name = $target['name'];
        $path = '/c/' . strtr(rawurlencode($target['slug']), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']) . '/login';
        $data = [
            'full_name' => $target['full_name'],
            'role_name' => $role,
            'conference_name' => $name,
            'conference_code' => $target['code'] ?: $name,
            'sign_in_url' => Env::get('APP_URL') . $path,
        ];
        $entity = [
            'userId' => $row['user_id'],
            'conferenceId' => $row['conference_id'],
            'entityType' => 'role_requests',
            'entityId' => $requestId,
        ];
        EmailQueue::queue($conn, $entity + [
            'recipientEmail' => $target['email'],
            'templateKey' => 'role_request_approved',
            'subject' => $template === null ? "Your $role request was approved" : EmailQueue::render($template['subject'], $data),
            'templateData' => $data,
        ]);
        Notifications::notifyUser($conn, $entity + [
            'type' => 'system',
            'title' => 'Role request approved',
            'body' => "You're now approved as $role for $name.",
            'linkPath' => $path,
        ]);
    }
}
