<?php

declare(strict_types=1);

namespace App\Modules\Supporters;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class SupporterService
{
    private const COLUMNS = 'id, name, tier, logo_path, website_url, display_order, is_active';

    public static function list(string $conferenceId): array
    {
        return Db::query('SELECT ' . self::COLUMNS . ' FROM conference_supporters WHERE conference_id = ?
            ORDER BY tier, display_order', [$conferenceId]);
    }

    public static function create(string $actor, string $conferenceId, array $input): string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input): string {
            $order = $conn->first(
                'SELECT MAX(display_order) AS max_order FROM conference_supporters WHERE conference_id = ? AND tier = ?',
                [$conferenceId, $input['tier']],
            )['max_order'] ?? -1;
            $id = Crypto::uuid();
            $conn->run(
                'INSERT INTO conference_supporters (id, conference_id, name, tier, website_url, display_order)
                VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $input['name'], $input['tier'], $input['website_url'] ?? null, $order + 1],
            );
            self::audit($conn, $actor, $conferenceId, 'create', $id, $input);
            return $id;
        });
    }

    public static function update(string $actor, string $conferenceId, string $id, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $input): void {
            $current = self::locked($conn, $conferenceId, $id);
            $before = [];
            $after = [];
            foreach (['name', 'tier', 'website_url'] as $column) {
                if (array_key_exists($column, $input) && $input[$column] !== $current[$column]) {
                    $before[$column] = $current[$column];
                    $after[$column] = $input[$column];
                }
            }
            if ($after === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn (string $column) => "$column = ?", array_keys($after)));
            $conn->run("UPDATE conference_supporters SET $assignments WHERE id = ?", [...array_values($after), $id]);
            self::audit($conn, $actor, $conferenceId, 'update', $id, $after, $before);
        });
    }

    public static function setActive(string $actor, string $conferenceId, string $id, bool $active): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $active): void {
            $current = self::locked($conn, $conferenceId, $id);
            if ($current['is_active'] === $active) {
                return;
            }
            $conn->run('UPDATE conference_supporters SET is_active = ? WHERE id = ?', [$active, $id]);
            self::audit($conn, $actor, $conferenceId, 'set_active', $id, ['is_active' => $active], ['is_active' => $current['is_active']]);
        });
    }

    public static function remove(string $actor, string $conferenceId, string $id): ?string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id): ?string {
            $current = self::locked($conn, $conferenceId, $id);
            $conn->run('DELETE FROM conference_supporters WHERE id = ?', [$id]);
            self::audit($conn, $actor, $conferenceId, 'delete', $id, null, $current);
            return $current['logo_path'];
        });
    }

    public static function setLogo(string $actor, string $conferenceId, string $id, ?string $key): ?string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $key): ?string {
            $current = self::locked($conn, $conferenceId, $id);
            $conn->run('UPDATE conference_supporters SET logo_path = ? WHERE id = ?', [$key, $id]);
            self::audit($conn, $actor, $conferenceId, 'logo_path', $id, ['logo_path' => $key], ['logo_path' => $current['logo_path']]);
            return $current['logo_path'];
        });
    }

    public static function reorder(string $actor, string $conferenceId, string $tier, array $ids): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $tier, $ids): void {
            $existing = array_fill_keys(array_column($conn->query(
                'SELECT id FROM conference_supporters WHERE conference_id = ? AND tier = ?', [$conferenceId, $tier],
            ), 'id'), true);
            foreach ($ids as $id) {
                if (!isset($existing[$id])) {
                    throw new NotFoundError('One of these supporters does not exist.');
                }
            }
            foreach ($ids as $index => $id) {
                $conn->run('UPDATE conference_supporters SET display_order = ? WHERE id = ? AND conference_id = ?', [$index, $id, $conferenceId]);
            }
            self::audit($conn, $actor, $conferenceId, 'reorder', null, ['tier' => $tier, 'supporter_ids' => $ids]);
        });
    }

    private static function locked(Connection $conn, string $conferenceId, string $id): array
    {
        return $conn->first('SELECT ' . self::COLUMNS . ' FROM conference_supporters
            WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$id, $conferenceId])
            ?? throw new NotFoundError('This supporter does not exist.');
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $action,
        ?string $id, ?array $new, ?array $old = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => "supporter.$action",
            'entityType' => 'conference_supporters', 'entityId' => $id, 'oldValues' => $old, 'newValues' => $new,
        ]);
    }
}
