<?php

declare(strict_types=1);

namespace App\Modules\Speakers;

use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class SpeakerService
{
    private const COLUMNS = 'id, full_name, designation, affiliation, bio, research_topics, photo_path, speaker_type, display_order, is_public';
    private const EDITABLE = ['full_name', 'designation', 'affiliation', 'bio', 'research_topics', 'speaker_type', 'is_public'];

    public static function list(string $conferenceId): array
    {
        return Db::query('SELECT ' . self::COLUMNS . ' FROM conference_speakers WHERE conference_id = ? ORDER BY display_order',
            [$conferenceId]);
    }

    public static function create(string $actor, string $conferenceId, array $input): string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input): string {
            $order = $conn->first('SELECT MAX(display_order) AS max_order FROM conference_speakers WHERE conference_id = ?',
                [$conferenceId])['max_order'] ?? -1;
            $id = Crypto::uuid();
            $conn->run(
                'INSERT INTO conference_speakers (id, conference_id, full_name, designation, affiliation, bio, research_topics,
                    speaker_type, is_public, display_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $input['full_name'], $input['designation'] ?? null, $input['affiliation'] ?? null,
                    $input['bio'] ?? null, $input['research_topics'] ?? null, $input['speaker_type'], $input['is_public'], $order + 1],
            );
            self::audit($conn, $actor, $conferenceId, 'create', $id, self::withoutUndefined($input));
            return $id;
        });
    }

    public static function update(string $actor, string $conferenceId, string $id, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $input): void {
            $current = self::locked($conn, $conferenceId, $id);
            $before = [];
            $after = [];
            foreach (self::EDITABLE as $column) {
                if (array_key_exists($column, $input) && ($input[$column] === null || $input[$column] !== $current[$column])) {
                    $before[$column] = $current[$column];
                    $after[$column] = $input[$column];
                }
            }
            if ($after === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn (string $column) => "$column = ?", array_keys($after)));
            $conn->run("UPDATE conference_speakers SET $assignments WHERE id = ?", [...array_values($after), $id]);
            self::audit($conn, $actor, $conferenceId, 'update', $id, self::withoutUndefined($after), $before);
        });
    }

    public static function remove(string $actor, string $conferenceId, string $id): ?string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id): ?string {
            $current = self::locked($conn, $conferenceId, $id);
            $conn->run('DELETE FROM conference_speakers WHERE id = ?', [$id]);
            self::audit($conn, $actor, $conferenceId, 'delete', $id, null, $current);
            return $current['photo_path'];
        });
    }

    public static function setPhoto(string $actor, string $conferenceId, string $id, ?string $key): ?string
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $id, $key): ?string {
            $current = self::locked($conn, $conferenceId, $id);
            $conn->run('UPDATE conference_speakers SET photo_path = ? WHERE id = ?', [$key, $id]);
            self::audit($conn, $actor, $conferenceId, 'photo_path', $id, ['photo_path' => $key], ['photo_path' => $current['photo_path']]);
            return $current['photo_path'];
        });
    }

    public static function reorder(string $actor, string $conferenceId, array $ids): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $ids): void {
            $existing = array_fill_keys(array_column($conn->query(
                'SELECT id FROM conference_speakers WHERE conference_id = ?', [$conferenceId],
            ), 'id'), true);
            foreach ($ids as $id) {
                if (!isset($existing[$id])) {
                    throw new NotFoundError('One of these speakers does not exist.');
                }
            }
            foreach ($ids as $index => $id) {
                $conn->run('UPDATE conference_speakers SET display_order = ? WHERE id = ? AND conference_id = ?', [$index, $id, $conferenceId]);
            }
            self::audit($conn, $actor, $conferenceId, 'reorder', null, ['speaker_ids' => $ids]);
        });
    }

    private static function locked(Connection $conn, string $conferenceId, string $id): array
    {
        return $conn->first('SELECT ' . self::COLUMNS . ' FROM conference_speakers
            WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$id, $conferenceId])
            ?? throw new NotFoundError('This speaker does not exist.');
    }

    private static function withoutUndefined(array $fields): object
    {
        return Json::obj(array_filter($fields, static fn ($value) => $value !== null));
    }

    private static function audit(Connection $conn, string $actor, string $conferenceId, string $action,
        ?string $id, array|object|null $new, ?array $old = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => "speaker.$action",
            'entityType' => 'conference_speakers', 'entityId' => $id, 'oldValues' => $old, 'newValues' => $new,
        ]);
    }
}
