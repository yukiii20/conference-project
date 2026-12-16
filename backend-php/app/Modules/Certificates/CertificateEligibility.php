<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\NotFoundError;
use App\Db\Connection;

/**
 * The participation rule, in one place, for issuing (SQL) and for explaining it to people (checks).
 * Confirmed registration + checked in at least once + certificate_min_sessions (existing rule) + every session a
 * convenor marked "required for the certificate" (new; none by default, so existing conferences are unchanged).
 * Voided (corrected) attendance never counts. Other certificate types keep their own existing rules.
 */
final class CertificateEligibility
{
    /** SQL condition on registrations r (conference = r.conference_id, person = r.user_id). */
    public const PARTICIPATION_SQL = "r.status = 'confirmed'
        AND EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL)
        AND (cs.certificate_min_sessions IS NULL OR (SELECT COUNT(*) FROM session_attendance sa
             WHERE sa.user_id = r.user_id AND sa.conference_id = r.conference_id AND sa.voided_at IS NULL) >= cs.certificate_min_sessions)
        AND NOT EXISTS (SELECT 1 FROM session_live_settings l JOIN conference_sessions s ON s.id = l.session_id
             WHERE l.conference_id = r.conference_id AND l.required_for_certificate = 1 AND s.status <> 'cancelled'
               AND NOT EXISTS (SELECT 1 FROM session_attendance sa2 WHERE sa2.session_id = l.session_id
                               AND sa2.user_id = r.user_id AND sa2.voided_at IS NULL))";

    /** @return array{eligible:bool, checks:list<array{key:string,label:string,met:bool,detail:string}>, evidence:array} */
    public static function participation(Connection $conn, string $conferenceId, string $userId): array
    {
        $settings = $conn->first('SELECT certificate_min_sessions FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $min = $settings['certificate_min_sessions'] ?? null;
        $registration = $conn->first(
            "SELECT r.id, r.status FROM registrations r WHERE r.conference_id = ? AND r.user_id = ? AND r.status <> 'cancelled' ORDER BY r.registered_at DESC LIMIT 1",
            [$conferenceId, $userId],
        );
        $days = $registration === null ? 0 : (int) ($conn->first(
            'SELECT COUNT(*) n FROM conference_attendance WHERE registration_id = ? AND voided_at IS NULL', [$registration['id']],
        )['n'] ?? 0);
        $sessions = (int) ($conn->first(
            'SELECT COUNT(*) n FROM session_attendance WHERE conference_id = ? AND user_id = ? AND voided_at IS NULL', [$conferenceId, $userId],
        )['n'] ?? 0);
        $required = $conn->query(
            "SELECT s.id, s.title, EXISTS (SELECT 1 FROM session_attendance sa WHERE sa.session_id = s.id AND sa.user_id = ? AND sa.voided_at IS NULL) AS attended
             FROM session_live_settings l JOIN conference_sessions s ON s.id = l.session_id
             WHERE l.conference_id = ? AND l.required_for_certificate = 1 AND s.status <> 'cancelled' ORDER BY s.starts_at",
            [$userId, $conferenceId],
        );
        $confirmed = ($registration['status'] ?? null) === 'confirmed';
        $checks = [
            ['key' => 'registration', 'label' => 'Confirmed registration', 'met' => $confirmed,
                'detail' => $registration === null ? 'No registration.' : 'Registration is ' . $registration['status'] . '.'],
            ['key' => 'checked_in', 'label' => 'Checked in at the conference', 'met' => $days > 0,
                'detail' => $days > 0 ? "Checked in on {$days} day(s)." : 'Not checked in yet.'],
        ];
        if ($min !== null) {
            $checks[] = ['key' => 'min_sessions', 'label' => "Attended at least {$min} session(s)", 'met' => $sessions >= (int) $min,
                'detail' => "Attended {$sessions}."];
        }
        foreach ($required as $session) {
            $checks[] = ['key' => 'session:' . $session['id'], 'label' => 'Attended "' . $session['title'] . '" (required)',
                'met' => (bool) $session['attended'], 'detail' => $session['attended'] ? 'Attended.' : 'Not attended.'];
        }
        $eligible = !in_array(false, array_column($checks, 'met'), true);
        return [
            'eligible' => $eligible,
            'checks' => $checks,
            'evidence' => [
                'rule' => 'participation', 'confirmed' => $confirmed, 'checked_in_days' => $days, 'sessions_attended' => $sessions,
                'min_sessions' => $min === null ? null : (int) $min,
                'required_sessions' => array_map(static fn (array $s): array => ['id' => $s['id'], 'attended' => (bool) $s['attended']], $required),
            ],
        ];
    }

    /** participation()['evidence'] for every confirmed registrant of the conference, in four grouped queries. */
    public static function participationEvidenceMap(Connection $conn, string $conferenceId): array
    {
        $min = $conn->first('SELECT certificate_min_sessions FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId])['certificate_min_sessions'] ?? null;
        $days = $conn->query(
            "SELECT r.user_id, COUNT(ca.id) AS days FROM registrations r
             LEFT JOIN conference_attendance ca ON ca.registration_id = r.id AND ca.voided_at IS NULL
             WHERE r.conference_id = ? AND r.status = 'confirmed' GROUP BY r.user_id",
            [$conferenceId],
        );
        $sessions = array_column($conn->query(
            'SELECT user_id, COUNT(*) AS n FROM session_attendance WHERE conference_id = ? AND voided_at IS NULL GROUP BY user_id', [$conferenceId],
        ), 'n', 'user_id');
        $required = array_column($conn->query(
            "SELECT l.session_id FROM session_live_settings l JOIN conference_sessions s ON s.id = l.session_id
             WHERE l.conference_id = ? AND l.required_for_certificate = 1 AND s.status <> 'cancelled' ORDER BY s.starts_at",
            [$conferenceId],
        ), 'session_id');
        $attendedRequired = [];
        if ($required !== []) {
            foreach ($conn->query(
                'SELECT user_id, session_id FROM session_attendance WHERE session_id IN (' . implode(',', array_fill(0, count($required), '?')) . ') AND voided_at IS NULL',
                $required,
            ) as $row) {
                $attendedRequired[$row['user_id']][$row['session_id']] = true;
            }
        }
        $map = [];
        foreach ($days as $row) {
            $user = (string) $row['user_id'];
            $map[$user] = [
                'rule' => 'participation', 'confirmed' => true, 'checked_in_days' => (int) $row['days'],
                'sessions_attended' => (int) ($sessions[$user] ?? 0), 'min_sessions' => $min === null ? null : (int) $min,
                'required_sessions' => array_map(static fn (string $id): array => ['id' => $id, 'attended' => isset($attendedRequired[$user][$id])], $required),
            ];
        }
        return $map;
    }

    /** A recipient for a manual override must belong to this conference (registration or membership). */
    public static function assertBelongsToConference(Connection $conn, string $conferenceId, string $userId): array
    {
        $row = $conn->first(
            "SELECT u.id, u.full_name FROM users u WHERE u.id = ? AND u.status <> 'deactivated' AND u.anonymized_at IS NULL
               AND (EXISTS (SELECT 1 FROM registrations r WHERE r.user_id = u.id AND r.conference_id = ? AND r.status <> 'cancelled')
                 OR EXISTS (SELECT 1 FROM conference_members m WHERE m.user_id = u.id AND m.conference_id = ? AND m.status = 'active'))
             LIMIT 1",
            [$userId, $conferenceId, $conferenceId],
        );
        if ($row === null) {
            throw new NotFoundError('This person is not registered for or a member of this conference.');
        }
        return $row;
    }
}
