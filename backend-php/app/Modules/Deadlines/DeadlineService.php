<?php

declare(strict_types=1);

namespace App\Modules\Deadlines;

use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\DateInput;

final class DeadlineService
{
    public static function list(string $conferenceId): array
    {
        $rows = Db::query(
            'SELECT t.code, t.name, t.is_window, t.sort_order, d.opens_at, d.closes_at, d.is_public
            FROM deadline_types t
            LEFT JOIN conference_deadlines d ON d.deadline_type = t.code AND d.conference_id = ?
            ORDER BY t.sort_order',
            [$conferenceId],
        );
        foreach ($rows as &$row) {
            $row['is_window'] = (bool) $row['is_window'];
            $row['is_public'] = $row['is_public'] === null ? null : (bool) $row['is_public'];
        }
        return $rows;
    }

    public static function update(string $actor, string $conferenceId, array $deadlines): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $deadlines): void {
            $existing = array_column($conn->query(
                'SELECT deadline_type, opens_at, closes_at, is_public FROM conference_deadlines WHERE conference_id = ?',
                [$conferenceId],
            ), null, 'deadline_type');
            foreach ($deadlines as $row) {
                $type = $row['deadline_type'];
                $open = DateInput::parse($row['opens_at']);
                $close = $row['closes_at'] === null ? null : DateInput::parse($row['closes_at']);
                $conn->run(
                    'INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, closes_at, is_public)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE opens_at = VALUES(opens_at), closes_at = VALUES(closes_at), is_public = VALUES(is_public)',
                    [$conferenceId, $type, $open, $close, $row['is_public']],
                );
                $previous = $existing[$type] ?? null;
                if ($previous !== null && $previous['opens_at'] == $open && $previous['closes_at'] == $close
                    && (bool) $previous['is_public'] === $row['is_public']) {
                    continue;
                }
                Audit::insert($conn, [
                    'actorUserId' => $actor,
                    'conferenceId' => $conferenceId,
                    'action' => 'conference.deadline.update',
                    'entityType' => 'conference_deadlines',
                    'entityId' => $type,
                    'oldValues' => $previous,
                    'newValues' => $row,
                ]);
            }
        });
    }
}
