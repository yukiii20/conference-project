<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Live\SessionLiveSettings;
use App\Support\Audit;
use App\Support\Csv;
use App\Support\LiveCache;
use App\Support\Timezone;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Attendance dashboard, attendee list and export, audited corrections and per-session attendance settings.
 * Every query is scoped by conference id and uses the existing indexes (registrations_conf_status_idx,
 * conference_attendance_registration_fk, session_attendance_registration_fk); voided rows never count.
 */
final class AttendanceAdmin
{
    public const PAGE_MAX = 100;
    private const EXPORT_MAX = 20000;
    /** Highest page number accepted: keeps OFFSET an integer (a huge page made it a float, an SQL error, a 500). */
    private const PAGE_LIMIT = 100000;

    private static function page(array $q): int
    {
        return min(self::PAGE_LIMIT, max(1, (int) ($q['page'] ?? 1)));
    }

    private static function timezone(string $conferenceId): string
    {
        $row = Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId]);
        if ($row === null) {
            throw new NotFoundError('This conference does not exist.');
        }
        return (string) $row['timezone'];
    }

    /**
     * Totals for the attendance dashboard. Shared by every organiser of the conference, so cached for 15 s
     * (cleared by corrections, ticket changes and session settings; scans only age out, so a busy desk does not
     * force a recount after every check-in). ≈ 0.3 s of database work at 10,000 participants.
     */
    public static function summary(string $conferenceId, ?string $date): array
    {
        $zone = self::timezone($conferenceId);
        $day = $date ?? Timezone::localDateKey($zone);
        return LiveCache::remember(LiveCache::attendanceKey($conferenceId, $day), 15000, static fn (): array => self::computeSummary($conferenceId, $zone, $day));
    }

    public static function forgetSummary(string $conferenceId): void
    {
        $zone = (string) (Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [$conferenceId])['timezone'] ?? 'UTC');
        LiveCache::forget(LiveCache::attendanceKey($conferenceId, Timezone::localDateKey($zone)));
    }

    private static function computeSummary(string $conferenceId, string $zone, string $day): array
    {
        $pool = Db::pool();
        $eligible = (int) ($pool->first("SELECT COUNT(*) n FROM registrations WHERE conference_id = ? AND status = 'confirmed'", [$conferenceId])['n'] ?? 0);
        $checked = (int) ($pool->first(
            "SELECT COUNT(DISTINCT ca.registration_id) n FROM conference_attendance ca JOIN registrations r ON r.id = ca.registration_id
             WHERE ca.conference_id = ? AND ca.voided_at IS NULL AND r.status = 'confirmed'",
            [$conferenceId],
        )['n'] ?? 0);
        $onDay = (int) ($pool->first('SELECT COUNT(*) n FROM conference_attendance WHERE conference_id = ? AND attendance_date = ? AND voided_at IS NULL', [$conferenceId, $day])['n'] ?? 0);
        $categories = $pool->query(
            "SELECT rc.id, rc.name, COUNT(r.id) AS eligible,
                    SUM(EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL)) AS checked_in
             FROM registrations r JOIN registration_categories rc ON rc.id = r.category_id
             WHERE r.conference_id = ? AND r.status = 'confirmed' GROUP BY rc.id, rc.name ORDER BY rc.name",
            [$conferenceId],
        );
        $days = $pool->query(
            'SELECT attendance_date AS date, COUNT(*) AS checked_in FROM conference_attendance
             WHERE conference_id = ? AND voided_at IS NULL GROUP BY attendance_date ORDER BY attendance_date',
            [$conferenceId],
        );
        $corrections = (int) ($pool->first('SELECT COUNT(*) n FROM attendance_corrections WHERE conference_id = ?', [$conferenceId])['n'] ?? 0);
        $revoked = (int) ($pool->first("SELECT COUNT(*) n FROM registrations WHERE conference_id = ? AND status = 'confirmed' AND ticket_revoked_at IS NOT NULL", [$conferenceId])['n'] ?? 0);
        return [
            'date' => $day,
            'timezone' => $zone,
            'eligible' => $eligible,
            'checked_in' => $checked,
            'not_checked_in' => max(0, $eligible - $checked),
            'percentage' => $eligible === 0 ? 0 : round($checked * 100 / $eligible, 1),
            'checked_in_on_date' => $onDay,
            'by_category' => array_map(static fn (array $r): array => [
                'category_id' => $r['id'], 'name' => $r['name'], 'eligible' => (int) $r['eligible'], 'checked_in' => (int) $r['checked_in'],
            ], $categories),
            'by_day' => array_map(static fn (array $r): array => ['date' => self::dateKey($r['date']), 'checked_in' => (int) $r['checked_in']], $days),
            'sessions' => self::sessions($conferenceId),
            'corrections' => $corrections,
            'revoked_tickets' => $revoked,
        ];
    }

    /** Sessions with their effective attendance settings and live counts (scanner picker and dashboard). */
    public static function sessions(string $conferenceId): array
    {
        $conferenceEnabled = !empty(Db::pool()->first('SELECT session_attendance_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId])['session_attendance_enabled']);
        $rows = Db::query(
            "SELECT s.id, s.title, s.starts_at, s.ends_at, s.status, l.attendance_enabled, l.checkin_window_enforced,
                    l.checkin_opens_minutes_before, l.checkin_closes_minutes_after, l.required_for_certificate, l.qa_state,
                    l.qa_premoderation, l.session_id IS NOT NULL AS has_row,
                    (SELECT COUNT(*) FROM session_attendance sa WHERE sa.session_id = s.id AND sa.voided_at IS NULL) AS attended
             FROM conference_sessions s LEFT JOIN session_live_settings l ON l.session_id = s.id
             WHERE s.conference_id = ? AND s.status <> 'draft' ORDER BY s.starts_at",
            [$conferenceId],
        );
        return array_map(static function (array $r) use ($conferenceEnabled): array {
            $settings = SessionLiveSettings::shape($r);
            return [
                'id' => $r['id'], 'title' => $r['title'], 'starts_at' => $r['starts_at'], 'ends_at' => $r['ends_at'], 'status' => $r['status'],
                'attendance_active' => $settings['attendance_enabled'] ?? $conferenceEnabled,
                'settings' => $settings, 'attended' => (int) $r['attended'],
            ];
        }, $rows);
    }

    /** @return array{sql:string, params:list<mixed>} WHERE clause shared by the list and the export. */
    private static function filters(string $conferenceId, array $q): array
    {
        $where = ["r.conference_id = ?", "r.status = 'confirmed'"];
        $params = [$conferenceId];
        $search = trim((string) ($q['q'] ?? ''));
        if ($search !== '') {
            $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR r.registration_number LIKE ?)';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            array_push($params, $like, $like, $like);
        }
        if (is_string($q['category_id'] ?? null) && $q['category_id'] !== '') {
            $where[] = 'r.category_id = ?';
            $params[] = $q['category_id'];
        }
        $dateSql = '';
        $dateParams = [];
        if (is_string($q['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $q['date'])) {
            $dateSql = ' AND ca.attendance_date = ?';
            $dateParams = [$q['date']];
        }
        $attended = "EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL{$dateSql})";
        if (($q['status'] ?? '') === 'checked_in') {
            $where[] = $attended;
            array_push($params, ...$dateParams);
        } elseif (($q['status'] ?? '') === 'not_checked_in') {
            $where[] = "NOT {$attended}";
            array_push($params, ...$dateParams);
        }
        if (is_string($q['session_id'] ?? null) && $q['session_id'] !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM session_attendance sa WHERE sa.registration_id = r.id AND sa.session_id = ? AND sa.voided_at IS NULL)';
            $params[] = $q['session_id'];
        }
        return ['sql' => implode(' AND ', $where), 'params' => $params];
    }

    private const LIST_COLUMNS = "r.id, r.user_id, r.registration_number, u.full_name, u.email, rc.name AS category_name,
        r.ticket_revoked_at IS NOT NULL AS ticket_revoked,
        (SELECT MIN(ca.checked_in_at) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS first_checked_in_at,
        (SELECT COUNT(*) FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS days_attended,
        (SELECT COUNT(*) FROM session_attendance sa WHERE sa.registration_id = r.id AND sa.voided_at IS NULL) AS sessions_attended";

    public static function attendees(string $conferenceId, array $q): array
    {
        self::timezone($conferenceId);
        $f = self::filters($conferenceId, $q);
        $pageSize = max(1, min(self::PAGE_MAX, (int) ($q['page_size'] ?? 25)));
        $page = self::page($q);
        $from = 'FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id';
        $total = (int) (Db::pool()->first("SELECT COUNT(*) n {$from} WHERE {$f['sql']}", $f['params'])['n'] ?? 0);
        // Deferred join: sort and page over ids only, then compute the per-person figures for this page alone
        // (measured at 10,000 participants: 252 ms -> 36 ms).
        $rows = Db::query(
            'SELECT ' . self::LIST_COLUMNS . " FROM (SELECT r.id FROM registrations r JOIN users u ON u.id = r.user_id
                 WHERE {$f['sql']} ORDER BY u.full_name, r.registration_number LIMIT {$pageSize} OFFSET " . (($page - 1) * $pageSize) . ") page
             JOIN registrations r ON r.id = page.id JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id
             ORDER BY u.full_name, r.registration_number",
            $f['params'],
        );
        return [
            'total' => $total, 'page' => $page, 'page_size' => $pageSize,
            'attendees' => array_map(static fn (array $r): array => [
                'registration_id' => $r['id'], 'user_id' => $r['user_id'], 'registration_number' => $r['registration_number'], 'full_name' => $r['full_name'],
                'email' => $r['email'], 'category_name' => $r['category_name'], 'ticket_revoked' => (bool) $r['ticket_revoked'],
                'first_checked_in_at' => $r['first_checked_in_at'], 'days_attended' => (int) $r['days_attended'],
                'sessions_attended' => (int) $r['sessions_attended'],
            ], $rows),
        ];
    }

    /** CSV or XLSX of the filtered list. Text is written as text: no cell can become a formula. */
    public static function export(string $conferenceId, array $q, string $format): array
    {
        $zone = new \DateTimeZone(self::timezone($conferenceId));
        $f = self::filters($conferenceId, $q);
        $rows = Db::query(
            'SELECT ' . self::LIST_COLUMNS . ' FROM registrations r JOIN users u ON u.id = r.user_id JOIN registration_categories rc ON rc.id = r.category_id
             WHERE ' . $f['sql'] . ' ORDER BY u.full_name, r.registration_number LIMIT ' . self::EXPORT_MAX,
            $f['params'],
        );
        $header = ['Ticket code', 'Name', 'Email', 'Category', 'Checked in', 'First check-in (' . $zone->getName() . ')', 'Days attended', 'Sessions attended', 'Ticket'];
        $data = array_map(static function (array $r) use ($zone): array {
            $first = $r['first_checked_in_at'] === null ? '' : self::utc($r['first_checked_in_at'])->setTimezone($zone)->format('Y-m-d H:i');
            return [
                (string) $r['registration_number'], (string) $r['full_name'], (string) $r['email'], (string) $r['category_name'],
                $r['first_checked_in_at'] === null ? 'No' : 'Yes', $first, (int) $r['days_attended'], (int) $r['sessions_attended'],
                $r['ticket_revoked'] ? 'Revoked' : 'Active',
            ];
        }, $rows);
        if ($format === 'csv') {
            $out = "\xEF\xBB\xBF" . Csv::row($header) . "\r\n";
            foreach ($data as $row) {
                $out .= Csv::row($row) . "\r\n";
            }
            return ['bytes' => $out, 'type' => 'text/csv; charset=utf-8', 'filename' => 'attendance.csv'];
        }
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Attendance');
        foreach ([$header, ...$data] as $ri => $row) {
            foreach ($row as $ci => $value) {
                $cell = Coordinate::stringFromColumnIndex($ci + 1) . ($ri + 1);
                is_int($value) ? $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC) : $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        foreach (range(1, count($header)) as $i) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }
        $path = tempnam(sys_get_temp_dir(), 'cms-attendance-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary workbook.');
        }
        try {
            (new Xlsx($book))->save($path);
            $bytes = (string) file_get_contents($path);
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
        return ['bytes' => $bytes, 'type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'filename' => 'attendance.xlsx'];
    }

    /** Attendance of one session (newest first). */
    public static function sessionAttendance(string $conferenceId, string $sessionId, array $q): array
    {
        if (Db::pool()->first('SELECT id FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1', [$sessionId, $conferenceId]) === null) {
            throw new NotFoundError('This session does not exist.');
        }
        $pageSize = max(1, min(self::PAGE_MAX, (int) ($q['page_size'] ?? 50)));
        $page = self::page($q);
        $total = (int) (Db::pool()->first('SELECT COUNT(*) n FROM session_attendance WHERE session_id = ? AND voided_at IS NULL', [$sessionId])['n'] ?? 0);
        $rows = Db::query(
            "SELECT sa.registration_id, r.registration_number, u.full_name, sa.method, sa.checked_in_at, staff.full_name AS recorded_by
             FROM session_attendance sa JOIN registrations r ON r.id = sa.registration_id JOIN users u ON u.id = sa.user_id
             LEFT JOIN users staff ON staff.id = sa.recorded_by
             WHERE sa.session_id = ? AND sa.conference_id = ? AND sa.voided_at IS NULL
             ORDER BY sa.checked_in_at DESC LIMIT {$pageSize} OFFSET " . (($page - 1) * $pageSize),
            [$sessionId, $conferenceId],
        );
        return ['total' => $total, 'page' => $page, 'page_size' => $pageSize, 'attendance' => $rows];
    }

    /**
     * Adds missed attendance or voids a wrong check-in, with a mandatory reason. Nothing is deleted; the correction
     * record and the audit entry keep who did what and why.
     */
    public static function correct(string $actor, string $conferenceId, array $in, array $ctx): array
    {
        $result = Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $in, $ctx): array {
            $registration = $conn->first(
                'SELECT id, user_id, status FROM registrations WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE',
                [$in['registration_id'], $conferenceId],
            );
            if ($registration === null) {
                throw new NotFoundError('This registration does not exist.');
            }
            if ($in['action'] === 'add' && $registration['status'] !== 'confirmed') {
                throw new BadRequestError('Only a confirmed registration can be marked as attending.');
            }
            $date = null;
            $session = null;
            if ($in['scope'] === 'conference') {
                $zone = (string) ($conn->first('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [$conferenceId])['timezone'] ?? 'UTC');
                $date = $in['date'] ?? Timezone::localDateKey($zone);
                $row = $conn->first('SELECT id, voided_at FROM conference_attendance WHERE registration_id = ? AND attendance_date = ? LIMIT 1 FOR UPDATE', [$registration['id'], $date]);
                if ($in['action'] === 'add') {
                    if ($row !== null && $row['voided_at'] === null) {
                        throw new ConflictError('This person is already checked in on that day.');
                    }
                    $row === null
                        ? $conn->run("INSERT INTO conference_attendance (conference_id, registration_id, user_id, attendance_date, method, checked_in_by) VALUES (?, ?, ?, ?, 'manual', ?)", [$conferenceId, $registration['id'], $registration['user_id'], $date, $actor])
                        : $conn->run("UPDATE conference_attendance SET voided_at = NULL, checked_in_at = NOW(3), checked_out_at = NULL, method = 'manual', checked_in_by = ? WHERE id = ?", [$actor, $row['id']]);
                } else {
                    if ($row === null || $row['voided_at'] !== null) {
                        throw new NotFoundError('There is no check-in to remove on that day.');
                    }
                    $conn->run('UPDATE conference_attendance SET voided_at = NOW(3) WHERE id = ?', [$row['id']]);
                }
            } else {
                $session = (string) $in['session_id'];
                if ($conn->first('SELECT id FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1', [$session, $conferenceId]) === null) {
                    throw new NotFoundError('This session does not exist.');
                }
                $row = $conn->first('SELECT id, voided_at FROM session_attendance WHERE session_id = ? AND user_id = ? LIMIT 1 FOR UPDATE', [$session, $registration['user_id']]);
                if ($in['action'] === 'add') {
                    if ($row !== null && $row['voided_at'] === null) {
                        throw new ConflictError('This person is already recorded in this session.');
                    }
                    try {
                        $row === null
                            ? $conn->run("INSERT INTO session_attendance (conference_id, session_id, user_id, registration_id, method, recorded_by) VALUES (?, ?, ?, ?, 'manual', ?)", [$conferenceId, $session, $registration['user_id'], $registration['id'], $actor])
                            : $conn->run("UPDATE session_attendance SET voided_at = NULL, checked_in_at = NOW(3), method = 'manual', recorded_by = ? WHERE id = ?", [$actor, $row['id']]);
                    } catch (DbError $e) {
                        if ($e->errno === 1062) {
                            throw new ConflictError('This person is already recorded in this session.');
                        }
                        throw $e;
                    }
                } else {
                    if ($row === null || $row['voided_at'] !== null) {
                        throw new NotFoundError('There is no session attendance to remove.');
                    }
                    $conn->run('UPDATE session_attendance SET voided_at = NOW(3) WHERE id = ?', [$row['id']]);
                }
            }
            $conn->run(
                'INSERT INTO attendance_corrections (conference_id, registration_id, scope, session_id, attendance_date, action, reason, corrected_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$conferenceId, $registration['id'], $in['scope'], $session, $date, $in['action'], $in['reason'], $actor],
            );
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'attendance.correction',
                'entityType' => 'registrations', 'entityId' => $registration['id'],
                'newValues' => array_filter(['scope' => $in['scope'], 'action' => $in['action'], 'date' => $date, 'session_id' => $session, 'reason' => $in['reason']]),
            ] + $ctx);
            return ['message' => $in['action'] === 'add' ? 'Attendance added.' : 'Attendance removed.'];
        });
        self::forgetSummary($conferenceId);
        return $result;
    }

    public static function corrections(string $conferenceId, array $q): array
    {
        $pageSize = max(1, min(self::PAGE_MAX, (int) ($q['page_size'] ?? 25)));
        $page = self::page($q);
        $total = (int) (Db::pool()->first('SELECT COUNT(*) n FROM attendance_corrections WHERE conference_id = ?', [$conferenceId])['n'] ?? 0);
        $rows = Db::query(
            "SELECT c.id, c.scope, c.action, c.attendance_date, c.reason, c.created_at, s.title AS session_title,
                    r.registration_number, u.full_name, staff.full_name AS corrected_by
             FROM attendance_corrections c JOIN registrations r ON r.id = c.registration_id JOIN users u ON u.id = r.user_id
             LEFT JOIN conference_sessions s ON s.id = c.session_id LEFT JOIN users staff ON staff.id = c.corrected_by
             WHERE c.conference_id = ? ORDER BY c.created_at DESC LIMIT {$pageSize} OFFSET " . (($page - 1) * $pageSize),
            [$conferenceId],
        );
        foreach ($rows as &$row) {
            $row['attendance_date'] = $row['attendance_date'] === null ? null : self::dateKey($row['attendance_date']);
        }
        return ['total' => $total, 'page' => $page, 'page_size' => $pageSize, 'corrections' => $rows];
    }

    private static function utc(mixed $value): \DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    private static function dateKey(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
