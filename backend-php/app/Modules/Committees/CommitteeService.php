<?php

declare(strict_types=1);

namespace App\Modules\Committees;

use App\Core\BadRequestError;
use App\Core\DbError;
use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class CommitteeService
{
    private const COLUMNS = 'id, name, committee_type, description, display_order, is_public';
    private const MISSING = 'This committee does not exist.';
    private const DUPLICATE = 'A committee with this name already exists.';

    public static function lookup(string $email): ?array
    {
        return Db::pool()->first("SELECT id, full_name, email FROM users WHERE email = ? AND status = 'active' LIMIT 1", [$email]);
    }

    public static function list(string $conferenceId): array
    {
        $committees = Db::query('SELECT ' . self::COLUMNS . ' FROM committees WHERE conference_id = ? ORDER BY display_order', [$conferenceId]);
        if ($committees === []) {
            return [];
        }
        $members = Db::query(
            'SELECT cm.committee_id, cm.id, cm.user_id, cm.display_name, cm.affiliation, cm.country, cm.member_role, cm.display_order,
                u.full_name, u.email, u.photo_path FROM committee_members cm LEFT JOIN users u ON u.id = cm.user_id
            WHERE cm.committee_id IN (?) ORDER BY cm.display_order',
            [array_column($committees, 'id')],
        );
        $seats = [];
        foreach ($members as $member) {
            $id = $member['committee_id'];
            unset($member['committee_id']);
            $seats[$id][] = $member;
        }
        foreach ($committees as &$committee) {
            $committee['members'] = $seats[$committee['id']] ?? [];
        }
        return $committees;
    }

    public static function create(string $actor, string $conferenceId, array $input): string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input): string {
            $order = $conn->first('SELECT MAX(display_order) AS max_order FROM committees WHERE conference_id = ?',
                [$conferenceId])['max_order'] ?? -1;
            $id = Crypto::uuid();
            self::write($conn, 'INSERT INTO committees (id, conference_id, name, committee_type, description, is_public, display_order)
                VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $input['name'], $input['committee_type'], $input['description'] ?? null, $input['is_public'], $order + 1],
                self::DUPLICATE);
            self::audit($conn, $actor, $conferenceId, 'create', 'committees', $id, $input);
            return $id;
        });
    }

    public static function addMember(string $actor, string $conferenceId, string $committeeId, array $input): string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $committeeId, $input): string {
            self::committee($conn, $conferenceId, $committeeId);
            $userId = $input['user_id'] ?? null;
            if ($userId !== null && $conn->first('SELECT id FROM users WHERE id = ? LIMIT 1', [$userId]) === null) {
                throw new BadRequestError('That user does not exist.');
            }
            $order = $conn->first('SELECT MAX(display_order) AS max_order FROM committee_members WHERE committee_id = ?',
                [$committeeId])['max_order'] ?? -1;
            $id = Crypto::uuid();
            self::write($conn, 'INSERT INTO committee_members (id, committee_id, user_id, display_name, affiliation, country, member_role, display_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $committeeId, $userId, $input['display_name'] ?? null, $input['affiliation'] ?? null, $input['country'] ?? null,
                    $input['member_role'], $order + 1],
                'This person is already a member of this committee.');
            self::audit($conn, $actor, $conferenceId, 'add_member', 'committee_members', $id, $input);
            return $id;
        });
    }

    public static function update(string $actor, string $conferenceId, string $committeeId, ?string $memberId, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $committeeId, $memberId, $input): void {
            [$table, $id, $current] = self::locked($conn, $conferenceId, $committeeId, $memberId);
            $before = [];
            $after = [];
            foreach ($input as $column => $value) {
                if ($value === null || $value !== $current[$column]) {
                    $before[$column] = $current[$column];
                    $after[$column] = $value;
                }
            }
            if ($after === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn ($column) => "$column = ?", array_keys($after)));
            self::write($conn, "UPDATE $table SET $assignments WHERE id = ?", [...array_values($after), $id],
                $memberId === null ? self::DUPLICATE : null);
            self::audit($conn, $actor, $conferenceId, $memberId === null ? 'update' : 'update_member', $table, $id, $after, $before);
        });
    }

    public static function remove(string $actor, string $conferenceId, string $committeeId, ?string $memberId): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $committeeId, $memberId): void {
            [$table, $id, $current] = self::locked($conn, $conferenceId, $committeeId, $memberId);
            $conn->run("DELETE FROM $table WHERE id = ?", [$id]);
            self::audit($conn, $actor, $conferenceId, $memberId === null ? 'delete' : 'remove_member', $table, $id, null, $current);
        });
    }

    public static function reorder(string $actor, string $conferenceId, ?string $committeeId, array $ids): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $committeeId, $ids): void {
            if ($committeeId !== null) {
                self::committee($conn, $conferenceId, $committeeId);
            }
            $table = $committeeId === null ? 'committees' : 'committee_members';
            $scope = $committeeId === null ? 'conference_id' : 'committee_id';
            $parent = $committeeId ?? $conferenceId;
            $existing = array_fill_keys(array_column($conn->query("SELECT id FROM $table WHERE $scope = ?", [$parent]), 'id'), true);
            foreach ($ids as $id) {
                if (!isset($existing[$id])) {
                    throw new NotFoundError($committeeId === null ? 'One of these committees does not exist.' : 'One of these members does not exist.');
                }
            }
            foreach ($ids as $index => $id) {
                $conn->run("UPDATE $table SET display_order = ? WHERE id = ? AND $scope = ?", [$index, $id, $parent]);
            }
            $new = $committeeId === null ? ['committee_ids' => $ids] : ['committee_id' => $committeeId, 'member_ids' => $ids];
            self::audit($conn, $actor, $conferenceId, $committeeId === null ? 'reorder' : 'reorder_members', $table, null, $new);
        });
    }

    private static function committee(Connection $conn, string $conferenceId, string $id, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        return $conn->first(
            'SELECT ' . self::COLUMNS . ' FROM committees WHERE id = ? AND conference_id = ? LIMIT 1' . $suffix,
            [$id, $conferenceId],
        ) ?? throw new NotFoundError(self::MISSING);
    }

    private static function locked(Connection $conn, string $conferenceId, string $committeeId, ?string $memberId): array
    {
        $committee = self::committee($conn, $conferenceId, $committeeId, $memberId === null);
        if ($memberId === null) {
            return ['committees', $committeeId, $committee];
        }
        $member = $conn->first('SELECT id, display_name, affiliation, country, member_role FROM committee_members
            WHERE id = ? AND committee_id = ? LIMIT 1 FOR UPDATE', [$memberId, $committeeId])
            ?? throw new NotFoundError('This committee member does not exist.');
        return ['committee_members', $memberId, $member];
    }

    private static function write(Connection $conn, string $sql, array $params, ?string $duplicate): void
    {
        try {
            $conn->run($sql, $params);
        } catch (DbError $error) {
            if ($error->errno === 1062 && $duplicate !== null) {
                throw new BadRequestError($duplicate);
            }
            throw $error;
        }
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $action, string $table,
        ?string $id, ?array $new, ?array $old = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => "committee.$action",
            'entityType' => $table, 'entityId' => $id, 'oldValues' => $old,
            'newValues' => $new === null ? null : Json::obj(array_filter($new, static fn ($value) => $value !== null)),
        ]);
    }
}
