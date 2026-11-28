<?php

declare(strict_types=1);

namespace App\Modules\Tracks;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

final class TrackService
{
    private const COLUMNS = 'id, code, name, description, display_order, is_active';

    public static function list(string $conferenceId): array
    {
        return Db::query('SELECT ' . self::COLUMNS . ' FROM conference_tracks WHERE conference_id = ? ORDER BY display_order',
            [$conferenceId]);
    }

    public static function create(string $actor, string $conferenceId, array $input): string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input): string {
            $maxOrder = $conn->first('SELECT MAX(display_order) AS max_order FROM conference_tracks WHERE conference_id = ?',
                [$conferenceId])['max_order'] ?? -1;
            $conn->run(
                'INSERT INTO conference_tracks (conference_id, name, code, description, display_order) VALUES (?, ?, ?, ?, ?)',
                [$conferenceId, $input['name'], $input['code'], $input['description'], $maxOrder + 1],
            );
            $track = $conn->first(
                'SELECT id FROM conference_tracks WHERE conference_id = ? AND name = ? LIMIT 1',
                [$conferenceId, $input['name']],
            ) ?? throw new \RuntimeException('Could not create the track.');
            self::audit($conn, $actor, $conferenceId, 'track.create', $track['id'], $input);
            return $track['id'];
        });
    }

    public static function update(string $actor, string $conferenceId, string $trackId, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $trackId, $input): void {
            $current = self::lockedTrack($conn, $conferenceId, $trackId);
            $before = [];
            $after = [];
            foreach (['name', 'code', 'description'] as $column) {
                if (array_key_exists($column, $input) && $input[$column] !== $current[$column]) {
                    $before[$column] = $current[$column];
                    $after[$column] = $input[$column];
                }
            }
            if ($after === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn (string $column) => "$column = ?", array_keys($after)));
            $conn->run("UPDATE conference_tracks SET $assignments WHERE id = ?", [...array_values($after), $trackId]);
            self::audit($conn, $actor, $conferenceId, 'track.update', $trackId, $after, $before);
        });
    }

    public static function setActive(string $actor, string $conferenceId, string $trackId, bool $active): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $trackId, $active): void {
            $current = self::lockedTrack($conn, $conferenceId, $trackId);
            if ($current['is_active'] === $active) {
                return;
            }
            $conn->run('UPDATE conference_tracks SET is_active = ? WHERE id = ?', [$active, $trackId]);
            self::audit($conn, $actor, $conferenceId, 'track.set_active', $trackId,
                ['is_active' => $active], ['is_active' => $current['is_active']]);
        });
    }

    public static function reorder(string $actor, string $conferenceId, array $trackIds): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $trackIds): void {
            $existing = array_fill_keys(array_column(
                $conn->query('SELECT id FROM conference_tracks WHERE conference_id = ?', [$conferenceId]),
                'id',
            ), true);
            foreach ($trackIds as $id) {
                if (!isset($existing[$id])) {
                    throw new NotFoundError('One of these tracks does not exist.');
                }
            }
            foreach ($trackIds as $index => $id) {
                $conn->run('UPDATE conference_tracks SET display_order = ? WHERE id = ? AND conference_id = ?',
                    [$index, $id, $conferenceId]);
            }
            self::audit($conn, $actor, $conferenceId, 'track.reorder', null, ['track_ids' => $trackIds]);
        });
    }

    private static function lockedTrack(Connection $conn, string $conferenceId, string $trackId): array
    {
        return $conn->first('SELECT ' . self::COLUMNS . ' FROM conference_tracks
            WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$trackId, $conferenceId])
            ?? throw new NotFoundError('This track does not exist.');
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $action, ?string $id, array $new, ?array $old = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor,
            'conferenceId' => $conferenceId,
            'action' => $action,
            'entityType' => 'conference_tracks',
            'entityId' => $id,
            'oldValues' => $old,
            'newValues' => $new,
        ]);
    }
}
