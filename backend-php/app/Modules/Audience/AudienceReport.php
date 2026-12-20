<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\Json;
use App\Db\Db;
use App\Support\Csv;
use DateTimeInterface;

final class AudienceReport
{
    public static function get(string $conference): array
    {
        $rows = Db::query(
            "SELECT u.id AS user_id, u.full_name, u.email, r.registration_number, rc.name AS category,
                r.status AS registration_status,
                EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS checked_in,
                (SELECT COUNT(*) FROM session_attendance sa WHERE sa.conference_id = cm.conference_id AND sa.user_id = u.id AND sa.voided_at IS NULL) AS sessions_attended,
                (SELECT COUNT(*) FROM session_attendance sa WHERE sa.conference_id = cm.conference_id AND sa.user_id = u.id AND sa.method = 'online' AND sa.voided_at IS NULL) AS sessions_online,
                (SELECT COUNT(*) FROM session_questions q WHERE q.conference_id = cm.conference_id AND q.user_id = u.id AND q.status <> 'deleted') AS questions_asked,
                EXISTS (SELECT 1 FROM conference_feedback f WHERE f.conference_id = cm.conference_id AND f.audience_user_id = u.id AND f.status <> 'deleted') AS gave_conference_feedback,
                (SELECT COUNT(*) FROM session_ratings sr WHERE sr.conference_id = cm.conference_id AND sr.user_id = u.id AND sr.status <> 'deleted') AS sessions_rated,
                cs.certificate_min_sessions
             FROM conference_members cm JOIN users u ON u.id = cm.user_id
             LEFT JOIN registrations r ON r.id = (
                 SELECT r2.id FROM registrations r2 WHERE r2.conference_id = cm.conference_id AND r2.user_id = cm.user_id
                 ORDER BY r2.created_at DESC LIMIT 1
             )
             LEFT JOIN registration_categories rc ON rc.id = r.category_id
             LEFT JOIN conference_settings cs ON cs.conference_id = cm.conference_id
             WHERE cm.conference_id = ? AND cm.role_code = 'attendee' AND cm.status = 'active'
             ORDER BY u.full_name",
            [$conference],
        );
        $summary = [
            'audience_members' => count($rows), 'confirmed' => 0, 'checked_in' => 0, 'attended_online' => 0,
            'questions' => 0, 'conference_feedback' => 0, 'session_ratings' => 0, 'certificate_eligible' => 0,
        ];
        $members = [];
        // Required-for-certificate sessions (2026-12-15) are part of eligibility; the report ignored them and could show
        // "eligible" for someone the certificate rules refuse. Same grouped evidence as issuance (code review audit, CR-20).
        $evidence = \App\Modules\Certificates\CertificateEligibility::participationEvidenceMap(Db::pool(), $conference);
        foreach ($rows as $row) {
            $confirmed = $row['registration_status'] === 'confirmed';
            $checkedIn = (bool) $row['checked_in'];
            $attended = (int) $row['sessions_attended'];
            $minimum = $row['certificate_min_sessions'];
            $required = $evidence[(string) $row['user_id']]['required_sessions'] ?? [];
            $eligible = $confirmed && $checkedIn && ($minimum === null || $attended >= (int) $minimum)
                && !in_array(false, array_column($required, 'attended'), true);
            $member = [
                'full_name' => $row['full_name'], 'email' => $row['email'],
                'registration_number' => $row['registration_number'] ?? '', 'category' => $row['category'] ?? '',
                'registration_status' => $row['registration_status'] ?? 'none', 'checked_in' => $checkedIn,
                'sessions_attended' => $attended, 'sessions_online' => (int) $row['sessions_online'],
                'questions_asked' => (int) $row['questions_asked'], 'gave_conference_feedback' => (bool) $row['gave_conference_feedback'],
                'sessions_rated' => (int) $row['sessions_rated'], 'certificate_eligible' => $eligible,
            ];
            $members[] = $member;
            $summary['confirmed'] += (int) $confirmed;
            $summary['checked_in'] += (int) $checkedIn;
            $summary['attended_online'] += (int) ($member['sessions_online'] > 0);
            $summary['questions'] += $member['questions_asked'];
            $summary['conference_feedback'] += (int) $member['gave_conference_feedback'];
            $summary['session_ratings'] += $member['sessions_rated'];
            $summary['certificate_eligible'] += (int) $eligible;
        }
        return ['summary' => $summary, 'rows' => $members];
    }

    public static function csv(string $conference): string
    {
        $lines = [Csv::row(['Name', 'Email', 'Ticket number', 'Category', 'Registration status', 'Checked in',
            'Sessions attended', 'Of which online', 'Questions asked', 'Conference feedback', 'Sessions rated', 'Certificate eligible'])];
        foreach (self::get($conference)['rows'] as $row) {
            $lines[] = Csv::row(array_map(static fn (mixed $value) => is_bool($value) ? self::yesNo($value) : $value, $row));
        }
        return implode("\r\n", $lines);
    }

    public static function questionsCsv(string $conference): string
    {
        $rows = Db::query(
            "SELECT s.title AS session_title, s.starts_at, p.title AS presentation_title, q.body, q.vote_count, q.status,
                q.is_anonymous, u.full_name, q.created_at
             FROM session_questions q JOIN conference_sessions s ON s.id = q.session_id
             LEFT JOIN presentations p ON p.id = q.presentation_id JOIN users u ON u.id = q.user_id
             WHERE q.conference_id = ? AND q.status <> 'deleted'
             ORDER BY s.starts_at, s.title, q.vote_count DESC, q.created_at",
            [$conference],
        );
        $lines = [Csv::row(['Session', 'Session starts (UTC)', 'Presentation', 'Question', 'Votes', 'Status',
            'Asked by', 'Asked anonymously', 'Asked at (UTC)'])];
        foreach ($rows as $row) {
            $lines[] = Csv::row([
                $row['session_title'], self::utcMinute($row['starts_at']), $row['presentation_title'] ?? '',
                $row['body'], (int) $row['vote_count'], $row['status'], $row['full_name'],
                self::yesNo((bool) $row['is_anonymous']), self::utcMinute($row['created_at']),
            ]);
        }
        return implode("\r\n", $lines);
    }

    private static function yesNo(bool $value): string
    {
        return $value ? 'Yes' : 'No';
    }

    private static function utcMinute(?DateTimeInterface $value): string
    {
        return $value === null ? '' : str_replace('T', ' ', substr(Json::isoDate($value), 0, 16));
    }
}
