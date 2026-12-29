<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Core\BadRequestError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

final class MemberService
{
    public static function list(string $conferenceId, array $query): array
    {
        $filters = ['cm.conference_id = ?'];
        $params = [$conferenceId];
        if (($query['q'] ?? '') !== '') {
            $filters[] = "(u.full_name LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!')";
            $pattern = '%' . strtr($query['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            array_push($params, $pattern, $pattern);
        }
        if (isset($query['role'])) {
            $filters[] = 'cm.role_code = ?';
            $params[] = $query['role'];
        }
        $where = implode(' AND ', $filters);
        return Db::query(
            "SELECT cm.id, cm.user_id, u.full_name, u.email, u.photo_path, cm.role_code, cm.status, cm.max_review_load, cm.created_at
            FROM conference_members cm JOIN users u ON u.id = cm.user_id WHERE $where ORDER BY u.full_name",
            $params,
        );
    }

    public static function changeRole(string $actor, string $conferenceId, string $id, string $role): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $role): void {
            $member = self::lockMember($conn, $conferenceId, $id);
            $blocked = match ($member['role_code']) {
                'convenor' => 'The convenor role can only be changed by a platform administrator.',
                'author' => "An author's role can't be changed here because the person would lose access to their submissions. Use Invite member to give them an additional role instead.",
                'attendee' => "An Audience member's role can't be changed here because it comes from their registration. Use Invite member to give them an additional role instead.",
                default => null,
            };
            if ($blocked !== null) {
                throw new BadRequestError($blocked);
            }
            if ($member['role_code'] === $role) {
                return;
            }
            if ($conn->first(
                'SELECT 1 FROM conference_members WHERE conference_id = ? AND user_id = ? AND role_code = ? LIMIT 1',
                [$conferenceId, $member['user_id'], $role],
            ) !== null) {
                throw new BadRequestError('This person already has that role in this conference.');
            }
            $conn->run('UPDATE conference_members SET role_code = ? WHERE id = ?', [$role, $id]);
            self::audit($conn, $actor, $conferenceId, $id, 'change_role', 'role_code', $member['role_code'], $role);
        });
    }

    public static function remove(string $actor, string $conferenceId, string $id): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id): void {
            $member = self::lockMember($conn, $conferenceId, $id);
            if ($member['role_code'] === 'convenor') {
                throw new BadRequestError('The convenor cannot be removed here — ask a platform administrator.');
            }
            if ($member['user_id'] === $actor) {
                throw new BadRequestError('You cannot remove yourself.');
            }
            if ($member['status'] === 'removed') {
                return;
            }
            $conn->run("UPDATE conference_members SET status = 'removed' WHERE id = ?", [$id]);
            self::audit($conn, $actor, $conferenceId, $id, 'remove', 'status', $member['status'], 'removed');
        });
    }

    public static function setMaxReviewLoad(string $actor, string $conferenceId, string $id, ?int $load): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $load): void {
            $member = self::lockMember($conn, $conferenceId, $id);
            if ($member['max_review_load'] === $load) {
                return;
            }
            $conn->run('UPDATE conference_members SET max_review_load = ? WHERE id = ?', [$load, $id]);
            self::audit($conn, $actor, $conferenceId, $id, 'set_max_review_load', 'max_review_load', $member['max_review_load'], $load);
        });
    }

    public static function reviewerTracks(string $conferenceId, string $userId): array
    {
        return array_column(Db::query('SELECT track_id FROM reviewer_tracks WHERE conference_id = ? AND user_id = ?',
            [$conferenceId, $userId]), 'track_id');
    }

    public static function setReviewerTracks(string $actor, string $conferenceId, string $userId, array $ids): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $userId, $ids): void {
            if ($ids !== []) {
                $valid = array_fill_keys(array_column($conn->query(
                    'SELECT id FROM conference_tracks WHERE conference_id = ? AND id IN (?)', [$conferenceId, $ids],
                ), 'id'), true);
                foreach ($ids as $id) {
                    if (!isset($valid[$id])) {
                        throw new BadRequestError('One of these tracks does not belong to this conference.');
                    }
                }
            }
            $conn->run('DELETE FROM reviewer_tracks WHERE conference_id = ? AND user_id = ?', [$conferenceId, $userId]);
            foreach ($ids as $id) {
                $conn->run('INSERT INTO reviewer_tracks (conference_id, user_id, track_id) VALUES (?, ?, ?)',
                    [$conferenceId, $userId, $id]);
            }
            Audit::insert($conn, [
                'actorUserId' => $actor,
                'conferenceId' => $conferenceId,
                'action' => 'member.set_reviewer_tracks',
                'entityType' => 'reviewer_tracks',
                'entityId' => $userId,
                'newValues' => ['track_ids' => $ids],
            ]);
        });
    }

    private static function lockMember(Connection $conn, string $conferenceId, string $id): array
    {
        return $conn->first(
            'SELECT id, user_id, role_code, status, max_review_load FROM conference_members
            WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE',
            [$id, $conferenceId],
        ) ?? throw new NotFoundError('This member does not exist.');
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $id,
        string $action, string $field, mixed $before, mixed $after): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor,
            'conferenceId' => $conferenceId,
            'action' => "member.$action",
            'entityType' => 'conference_members',
            'entityId' => $id,
            'oldValues' => [$field => $before],
            'newValues' => [$field => $after],
        ]);
    }
}
