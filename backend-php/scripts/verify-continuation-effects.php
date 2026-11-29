<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('This verifier requires the isolated loopback test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS name, CURRENT_USER() AS principal');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($identity['name'] !== 'conference_cms_php_test' || !str_starts_with($identity['principal'], 'cms_php_test@')
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Unexpected connection identity or grants.');
}
$mode = $argv[1] ?? '';
$stamp = $argv[2] ?? '';
if (!in_array($mode, ['archive', 'audience', 'book', 'conference', 'attendance', 'accounts', 'materials'], true)
    || preg_match('/^[a-z0-9]{4,15}$/D', $stamp) !== 1) {
    throw new InvalidArgumentException('Pass a verification mode and the exact synthetic stamp.');
}
$check = static function (bool $condition, string $description): void {
    if (!$condition) {
        throw new RuntimeException("Fixture verification failed: $description");
    }
};
$check((int) $db->first("SELECT COUNT(*) n FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")['n'] === 71, '71 base tables');
$check((int) $db->first('SELECT COUNT(*) n FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL')['n'] === 171, '171 foreign-key column references');
$check((int) $db->first('SELECT COUNT(*) n FROM information_schema.triggers WHERE trigger_schema = DATABASE()')['n'] === 14, '14 triggers');

foreach (['zn', 'zp'] as $prefix) {
    $marker = $prefix . $stamp;
    $slug = $mode === 'conference' ? "admin-conf-$marker" : "notif-$marker-open";
    $conference = $db->first('SELECT id, code, status, deleted_at FROM conferences WHERE slug = ? LIMIT 1', [$slug]);
    $check($conference !== null && stripos($conference['code'], $marker) !== false, 'marker-owned conference');
    $id = $conference['id'];
    $audit = static function (string $action, string $actor, int $count = 1) use ($db, $id, $check): void {
        $row = $db->first('SELECT COUNT(*) total, SUM(u.email = ?) matched FROM audit_logs a
            JOIN users u ON u.id = a.actor_user_id WHERE a.conference_id = ? AND a.action = ?', [$actor, $id, $action]);
        $check((int) $row['total'] === $count && (int) $row['matched'] === $count, 'audit and attribution for ' . $action);
    };
    if ($mode === 'archive') {
        $check($conference['deleted_at'] === null, 'restored conference');
        $audit('conference.archive', 'e2e-admin@example.com');
        $audit('conference.restore', 'e2e-admin@example.com');
    } elseif ($mode === 'audience') {
        $settings = $db->first('SELECT qa_minutes_after_end, audience_feedback_closes_at, schedule_change_emails,
            audience_abstracts_enabled, public_abstracts_enabled FROM conference_settings WHERE conference_id = ?', [$id]);
        $check((int) $settings['qa_minutes_after_end'] === 60 && App\Core\Json::isoDate($settings['audience_feedback_closes_at']) === '2030-02-03T10:45:00.000Z'
            && !$settings['schedule_change_emails'] && $settings['audience_abstracts_enabled'] && !$settings['public_abstracts_enabled'], 'saved Audience settings');
        $paper = $db->first('SELECT audience_slides_allowed, audience_paper_allowed FROM submissions WHERE conference_id = ? AND title = ?', [$id, 'Contract Schedule Paper Fixture']);
        $check((bool) $paper['audience_slides_allowed'] && (bool) $paper['audience_paper_allowed'], 'saved and protected consent');
        $audit('settings.audience_update', 'e2e-convenor@example.com');
        $audit('submission.audience_consent', "contract-author-$marker@example.com");
    } elseif ($mode === 'book') {
        $book = $db->first('SELECT file_path, options, abstract_count, page_count, is_published FROM abstract_books WHERE conference_id = ?', [$id]);
        $check($book !== null && $book['options']->order === 'title' && (int) $book['abstract_count'] === 1
            && (int) $book['page_count'] === 4 && !$book['is_published'], 'replacement book and final visibility');
        $key = $book['file_path'];
        $check(str_starts_with($key, "abstract-books/$id/book-v2-") && preg_match('#^abstract-books/[^/]+/book-v2-[0-9a-f]{8}\.pdf$#D', $key) === 1, 'private synthetic file path');
        $audit('abstract_book.generate', 'e2e-convenor@example.com', 2);
        $audit('abstract_book.publish', 'e2e-convenor@example.com');
        $audit('abstract_book.unpublish', 'e2e-convenor@example.com');
    } elseif ($mode === 'attendance') {
        $rows = $db->query(
            "SELECT s.title, sa.method, staff.email AS recorded_by, u.email AS attendee, r.status
             FROM session_attendance sa JOIN conference_sessions s ON s.id = sa.session_id
             JOIN users staff ON staff.id = sa.recorded_by JOIN users u ON u.id = sa.user_id
             JOIN registrations r ON r.id = sa.registration_id
             WHERE sa.conference_id = ?",
            [$id],
        );
        $attendee = "contract-attendee-confirmed-$marker@example.com";
        $records = array_column($rows, null, 'method');
        ksort($records);
        $check(count($rows) === 2 && $records === [
            'manual' => ['title' => "Manual attendance $marker", 'method' => 'manual', 'recorded_by' => 'e2e-convenor@example.com',
                'attendee' => $attendee, 'status' => 'confirmed'],
            'qr' => ['title' => "QR attendance $marker", 'method' => 'qr', 'recorded_by' => "contract-chair-$marker@example.com",
                'attendee' => $attendee, 'status' => 'confirmed'],
        ], 'only one row per session and correct actor for both methods');
        $audits = $db->query(
            "SELECT u.email, a.new_values FROM audit_logs a JOIN users u ON u.id = a.actor_user_id
             WHERE a.conference_id = ? AND a.action = 'session_attendance.check_in'",
            [$id],
        );
        $actors = [];
        foreach ($audits as $row) {
            $actors[$row['new_values']->method] = $row['email'];
        }
        $check(count($audits) === 2 && ($actors['manual'] ?? null) === 'e2e-convenor@example.com'
            && ($actors['qr'] ?? null) === "contract-chair-$marker@example.com", 'attendance audit rows and actors');
    } elseif ($mode === 'accounts') {
        $email = "contract-attendee-confirmed-$marker@example.com";
        $user = $db->first(
            "SELECT u.id, u.status, u.full_name, u.email, u.anonymized_at FROM registrations r
             JOIN users u ON u.id = r.user_id WHERE r.conference_id = ? AND r.registration_number = ?",
            [$id, 'C' . strtoupper(substr($marker, 0, 16)) . 'C'],
        );
        $check($user !== null && $user['status'] === 'deactivated' && $user['full_name'] === 'Anonymised user'
            && $user['anonymized_at'] !== null && preg_match('/^anon\+[a-f0-9]{16}@anonymized\.invalid$/D', $user['email']) === 1,
            'account anonymization and preserved registration linkage');
        $target = $user['id'];
        $check($db->first('SELECT 1 FROM platform_user_roles WHERE user_id = ? LIMIT 1', [$target]) === null, 'role removed');
        $sessionCount = $db->first('SELECT COUNT(*) total, SUM(revoked_at IS NOT NULL) revoked FROM auth_sessions WHERE user_id = ?', [$target]);
        $check((int) $sessionCount['total'] === 1 && (int) $sessionCount['revoked'] === 1, 'synthetic session revoked');
        $resetCount = $db->first("SELECT COUNT(*) total, SUM(used_at IS NOT NULL) used FROM auth_tokens
            WHERE user_id = ? AND purpose = 'password_reset'", [$target]);
        $check((int) $resetCount['total'] === 2 && (int) $resetCount['used'] === 1, 'reset tokens rotate');
        $emailCount = $db->first("SELECT COUNT(*) n FROM email_logs
            WHERE user_id = ? AND recipient_email = ? AND template_key = 'password_reset' AND status = 'queued'", [$target, $email]);
        $check((int) $emailCount['n'] === 2, 'two reset emails queued locally');
        $actions = $db->query(
            "SELECT a.action, COUNT(*) n, SUM(u.email = 'e2e-admin@example.com') matched
             FROM audit_logs a JOIN users u ON u.id = a.actor_user_id WHERE a.entity_id = ? AND
               a.action IN ('user.anonymize', 'admin.grant', 'admin.revoke', 'user.admin_reset_password') GROUP BY a.action",
            [$target],
        );
        $counts = array_map('intval', array_column($actions, 'n', 'action'));
        ksort($counts);
        $check($counts === ['admin.grant'=>1, 'admin.revoke'=>1, 'user.admin_reset_password'=>2, 'user.anonymize'=>1]
            && array_column($actions, 'n') == array_column($actions, 'matched'), 'account audit effects and actors');
    } elseif ($mode === 'materials') {
        $check($db->first('SELECT 1 FROM conference_materials WHERE conference_id = ? LIMIT 1', [$id]) === null, 'marker-owned file removed from the DB');
        $feedback = $db->first(
            "SELECT f.status, f.is_anonymous FROM conference_feedback f JOIN users u ON u.id = f.audience_user_id
             WHERE f.conference_id = ? AND u.email = ?",
            [$id, "contract-attendee-confirmed-$marker@example.com"],
        );
        $check($feedback !== null && $feedback['status'] === 'deleted' && (bool) $feedback['is_anonymous'], 'anonymous feedback soft-deleted');
        foreach (['material.create','material.update','material.delete','feedback.moderated','feedback.deleted'] as $action) {
            $audit($action, 'e2e-convenor@example.com');
        }
    } else {
        $check($conference['status'] === 'draft', 'restored draft status');
        $check((int) $db->first('SELECT COUNT(*) n FROM conference_settings WHERE conference_id = ?', [$id])['n'] === 1, 'conference settings row');
        $deadlines = $db->query('SELECT deadline_type, TIMESTAMPDIFF(DAY, opens_at, closes_at) span FROM conference_deadlines WHERE conference_id = ?', [$id]);
        $actual = array_map('intval', array_column($deadlines, 'span', 'deadline_type'));
        ksort($actual);
        $check($actual === ['abstract_submission'=>30,'final_paper'=>58,'full_paper'=>55,'registration'=>60,'review'=>45], 'five correctly timed deadlines');
        $invitee = "migration-convenor-$marker@example.com";
        $user = $db->first("SELECT u.id, u.password_hash FROM conference_members m JOIN users u ON u.id = m.user_id
            WHERE m.conference_id = ? AND m.role_code = 'convenor' AND m.status = 'active' AND u.email = ?", [$id, $invitee]);
        $check($user !== null && $user['password_hash'] === null, 'appointed synthetic invitee');
        $tokens = $db->first("SELECT COUNT(*) n FROM auth_tokens WHERE user_id = ? AND purpose = 'invitation'", [$user['id']]);
        $email = $db->first("SELECT COUNT(*) n FROM email_logs WHERE conference_id = ? AND user_id = ?
            AND recipient_email = ? AND template_key = 'convenor_invitation' AND status = 'queued'", [$id, $user['id'], $invitee]);
        $check((int) $tokens['n'] === 1 && (int) $email['n'] === 1, 'one local queued email and one invitation token');
        $audit('conference.create', 'e2e-admin@example.com');
        $audit('conference.publish', 'e2e-admin@example.com');
        $audit('conference.unpublish', 'e2e-admin@example.com');
        $audit('conference.appoint_convenor', 'e2e-admin@example.com');
        $audit('conference.invite_convenor', 'e2e-admin@example.com', 2);
    }
}
echo "Paired $mode fixture effects and database structure passed.", PHP_EOL;
