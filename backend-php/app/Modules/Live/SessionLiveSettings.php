<?php

declare(strict_types=1);

namespace App\Modules\Live;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

/**
 * Per-session live settings (attendance and Q&A). A session without a row behaves exactly as before this table
 * existed: conference-wide attendance switch, no check-in window, not mandatory, Q&A open during the scheduled
 * window, no moderation before display.
 */
final class SessionLiveSettings
{
    public const DEFAULTS = [
        'attendance_enabled' => null, 'checkin_window_enforced' => false, 'checkin_opens_minutes_before' => 30,
        'checkin_closes_minutes_after' => 30, 'required_for_certificate' => false, 'qa_state' => 'scheduled', 'qa_premoderation' => false,
    ];

    /** Settings of one session of this conference (404 when the session belongs elsewhere). */
    public static function get(Connection $conn, string $conferenceId, string $sessionId): array
    {
        $row = $conn->first(
            'SELECT s.id, s.status, l.attendance_enabled, l.checkin_window_enforced, l.checkin_opens_minutes_before,
                    l.checkin_closes_minutes_after, l.required_for_certificate, l.qa_state, l.qa_premoderation,
                    l.session_id IS NOT NULL AS has_row
             FROM conference_sessions s LEFT JOIN session_live_settings l ON l.session_id = s.id
             WHERE s.id = ? AND s.conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($row === null) {
            throw new NotFoundError('This session does not exist.');
        }
        return self::shape($row);
    }

    public static function shape(array $row): array
    {
        if (empty($row['has_row'])) {
            return self::DEFAULTS;
        }
        return [
            'attendance_enabled' => $row['attendance_enabled'] === null ? null : (bool) $row['attendance_enabled'],
            'checkin_window_enforced' => (bool) $row['checkin_window_enforced'],
            'checkin_opens_minutes_before' => (int) $row['checkin_opens_minutes_before'],
            'checkin_closes_minutes_after' => (int) $row['checkin_closes_minutes_after'],
            'required_for_certificate' => (bool) $row['required_for_certificate'],
            'qa_state' => (string) $row['qa_state'],
            'qa_premoderation' => (bool) $row['qa_premoderation'],
        ];
    }

    /** Writes the given keys (others keep their value), audited with old and new values. */
    public static function update(string $actor, string $conferenceId, string $sessionId, array $changes, string $action, array $ctx): array
    {
        return Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $changes, $action, $ctx): array {
            $conn->first('SELECT id FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$sessionId, $conferenceId]);
            $old = self::get($conn, $conferenceId, $sessionId);
            $new = array_merge($old, array_intersect_key($changes, self::DEFAULTS));
            $conn->run(
                'INSERT INTO session_live_settings (session_id, conference_id, attendance_enabled, checkin_window_enforced,
                     checkin_opens_minutes_before, checkin_closes_minutes_after, required_for_certificate, qa_state, qa_premoderation, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE attendance_enabled = VALUES(attendance_enabled), checkin_window_enforced = VALUES(checkin_window_enforced),
                     checkin_opens_minutes_before = VALUES(checkin_opens_minutes_before), checkin_closes_minutes_after = VALUES(checkin_closes_minutes_after),
                     required_for_certificate = VALUES(required_for_certificate), qa_state = VALUES(qa_state),
                     qa_premoderation = VALUES(qa_premoderation), updated_by = VALUES(updated_by)',
                [
                    $sessionId, $conferenceId, $new['attendance_enabled'] === null ? null : ($new['attendance_enabled'] ? 1 : 0),
                    $new['checkin_window_enforced'] ? 1 : 0, $new['checkin_opens_minutes_before'], $new['checkin_closes_minutes_after'],
                    $new['required_for_certificate'] ? 1 : 0, $new['qa_state'], $new['qa_premoderation'] ? 1 : 0, $actor,
                ],
            );
            $changed = array_diff_assoc(array_map(self::scalar(...), $new), array_map(self::scalar(...), $old));
            if ($changed !== []) {
                Audit::insert($conn, [
                    'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => $action,
                    'entityType' => 'conference_sessions', 'entityId' => $sessionId,
                    'oldValues' => array_intersect_key($old, $changed), 'newValues' => array_intersect_key($new, $changed),
                ] + $ctx);
            }
            return $new;
        });
    }

    private static function scalar(mixed $v): string
    {
        return $v === null ? '~' : (is_bool($v) ? ($v ? '1' : '0') : (string) $v);
    }
}
