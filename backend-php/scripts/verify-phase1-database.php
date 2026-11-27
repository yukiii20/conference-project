<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

final class RollbackProbe extends RuntimeException {}

$fail = static function (string $message): never {
    throw new RuntimeException($message);
};
$assert = static function (bool $condition, string $message) use ($fail): void {
    if (!$condition) {
        $fail($message);
    }
};
$expectedTriggers = [
    'audit_logs_no_delete', 'audit_logs_no_update',
    'decisions_lock_bu', 'fees_overlap_bi', 'fees_overlap_bu',
    'presentations_rules_bi', 'presentations_rules_bu', 'reviews_lock_bu',
    'session_chairs_overlap_bi', 'sessions_room_overlap_bi', 'sessions_room_overlap_bu',
    'submissions_history_ai', 'submissions_history_au', 'submissions_transition_bu',
];

$env = Env::all();
$assert($env['DB_NAME'] === 'conference_cms_php_test', 'Refusing unexpected database target.');
$conn = Db::pool();
$pdo = $conn->pdo();
$identity = $conn->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal, @@GLOBAL.log_bin_trust_function_creators AS trust_creators');
$assert($identity['db'] === 'conference_cms_php_test', 'Connected database mismatch.');
$assert((int) $identity['trust_creators'] === 0, 'log_bin_trust_function_creators is not OFF.');
$grants = $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
$grantText = implode("\n", $grants);
$assert(count($grants) === 2 && str_contains($grantText, 'GRANT USAGE ON *.*') && str_contains($grantText, '`conference_cms_php_test`.*'), 'Grant set is not limited to global USAGE and the intended test database.');
$assert(!preg_match('/`(?:conference_cms|conference_cms_test)`\s*\.\*/', $grantText), 'Unexpected grant to a protected database.');

$tables = $conn->query(
    "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
);
$assert(count($tables) === 71, 'Expected 71 base tables, found ' . count($tables) . '.');
$triggers = $conn->query(
    'SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME',
);
$triggerNames = array_column($triggers, 'TRIGGER_NAME');
sort($triggerNames, SORT_STRING);
sort($expectedTriggers, SORT_STRING);
$assert($triggerNames === $expectedTriggers, 'Trigger set differs from expected inventory. Found: ' . implode(', ', $triggerNames));

$session = $conn->first(
    'SELECT @@session.time_zone AS tz, @@character_set_client AS client_cs, @@character_set_connection AS connection_cs, @@character_set_results AS results_cs, @@collation_connection AS collation',
);
$assert($session['tz'] === '+00:00', 'Session timezone is not UTC.');
$assert($session['client_cs'] === 'utf8mb4' && $session['connection_cs'] === 'utf8mb4' && $session['results_cs'] === 'utf8mb4', 'Connection character sets are not utf8mb4.');
$assert($session['collation'] === 'utf8mb4_unicode_ci', 'Session collation mismatch.');
$unicode = $conn->first('SELECT ? AS unicode_value', ['नेपाली भाषा — सम्मेलन']);
$assert($unicode['unicode_value'] === 'नेपाली भाषा — सम्मेलन', 'utf8mb4 Unicode round-trip failed.');

$fk = $conn->first(
    'SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL',
);
$danglingFk = $conn->first(
    'SELECT COUNT(*) AS n FROM information_schema.KEY_COLUMN_USAGE k LEFT JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AND t.TABLE_NAME = k.REFERENCED_TABLE_NAME WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL AND t.TABLE_NAME IS NULL',
);
$assert((int) $fk['n'] > 0, 'No foreign key constraints were found.');
$assert((int) $danglingFk['n'] === 0, 'At least one foreign key references a missing table.');
$fkChecks = $conn->first('SELECT @@SESSION.foreign_key_checks AS enabled');
$assert((int) $fkChecks['enabled'] === 1, 'Foreign key checks are disabled.');

$decimal = $conn->query("SELECT CAST('1234.50' AS DECIMAL(12,2)) AS decimal_value");
$assert(is_string($decimal[0]['decimal_value']) && $decimal[0]['decimal_value'] === '1234.50', 'DECIMAL is not preserved as a scale-preserving string.');
$paymentsAmount = $conn->first("SELECT DATA_TYPE, NUMERIC_PRECISION, NUMERIC_SCALE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'amount'");
$assert($paymentsAmount['DATA_TYPE'] === 'decimal' && (int) $paymentsAmount['NUMERIC_PRECISION'] === 12 && (int) $paymentsAmount['NUMERIC_SCALE'] === 2, 'Payments DECIMAL schema differs from expected precision/scale.');

$actorId = $pdo->query('SELECT UUID()')->fetchColumn();
$conferenceId = $pdo->query('SELECT UUID()')->fetchColumn();
$trackId = $pdo->query('SELECT UUID()')->fetchColumn();
$submissionId = $pdo->query('SELECT UUID()')->fetchColumn();
$probeTag = bin2hex(random_bytes(12));
$email = "phase1-{$probeTag}@example.invalid";
$actorSeen = null;
$auditUpdateBlocked = false;
$auditDeleteBlocked = false;
$fkRejected = false;
try {
    Db::tx($actorId, static function (Connection $tx) use ($actorId, $conferenceId, $trackId, $submissionId, $probeTag, $email, &$actorSeen, &$auditUpdateBlocked, &$auditDeleteBlocked, &$fkRejected): void {
        $tx->run('INSERT INTO users (id, email, full_name) VALUES (?, ?, ?)', [$actorId, $email, 'Phase 1 rollback probe']);
        $tx->run('INSERT INTO conferences (id, slug, code, name, start_date, end_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [
            $conferenceId, 'phase1-' . $probeTag, 'T' . strtoupper(substr($probeTag, 0, 8)), 'Phase 1 rollback probe', '2026-01-01', '2026-01-02', $actorId,
        ]);
        $tx->run('INSERT INTO conference_tracks (id, conference_id, name) VALUES (?, ?, ?)', [$trackId, $conferenceId, 'Probe track']);
        $tx->run('INSERT INTO submissions (id, conference_id, track_id, title, abstract, created_by) VALUES (?, ?, ?, ?, ?, ?)', [
            $submissionId, $conferenceId, $trackId, 'Phase 1 trigger probe', 'Temporary test row rolled back in this transaction.', $actorId,
        ]);
        $history = $tx->first('SELECT to_status, changed_by FROM submission_status_history WHERE submission_id = ? ORDER BY id DESC LIMIT 1', [$submissionId]);
        if ($history === null || $history['to_status'] !== 'draft' || $history['changed_by'] !== $actorId) {
            throw new RuntimeException('Submission history trigger did not record draft status and @app_user_id.');
        }
        $actorSeen = $history['changed_by'];

        $audit = $tx->run("INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, new_values) VALUES (?, 'phase1.rollback_probe', 'migration_probe', ?, JSON_OBJECT('probe', TRUE))", [$actorId, $submissionId]);
        try {
            $tx->pdo()->prepare('UPDATE audit_logs SET action = ? WHERE id = ?')->execute(['phase1.should_be_blocked', $audit->insertId]);
        } catch (PDOException $e) {
            $auditUpdateBlocked = (string) ($e->errorInfo[0] ?? '') === '45000';
        }
        if (!$auditUpdateBlocked) {
            throw new RuntimeException('Audit-log immutability trigger did not reject UPDATE.');
        }
        try {
            $tx->pdo()->prepare('DELETE FROM audit_logs WHERE id = ?')->execute([$audit->insertId]);
        } catch (PDOException $e) {
            $auditDeleteBlocked = (string) ($e->errorInfo[0] ?? '') === '45000';
        }
        if (!$auditDeleteBlocked) {
            throw new RuntimeException('Audit-log immutability trigger did not reject DELETE.');
        }

        try {
            $tx->pdo()->prepare('INSERT INTO platform_settings (setting_key, setting_value, updated_by) VALUES (?, JSON_OBJECT(), ?)')->execute(['phase1-fk-' . $probeTag, 'ffffffff-ffff-4fff-8fff-ffffffffffff']);
        } catch (PDOException $e) {
            $fkRejected = (string) ($e->errorInfo[0] ?? '') === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1452;
        }
        if (!$fkRejected) {
            throw new RuntimeException('Foreign key enforcement probe was not rejected with MySQL 1452.');
        }
        throw new RollbackProbe('Intentional rollback verification.');
    });
    $fail('Transaction callback unexpectedly committed.');
} catch (RollbackProbe) {
    // Expected: all temporary rows are rolled back by Db::tx().
}

$remaining = $conn->first(
    'SELECT (SELECT COUNT(*) FROM users WHERE id = ?) AS users, (SELECT COUNT(*) FROM conferences WHERE id = ?) AS conferences, (SELECT COUNT(*) FROM conference_tracks WHERE id = ?) AS tracks, (SELECT COUNT(*) FROM submissions WHERE id = ?) AS submissions, (SELECT COUNT(*) FROM submission_status_history WHERE submission_id = ?) AS history, (SELECT COUNT(*) FROM audit_logs WHERE entity_id = ? AND action = ?) AS audits',
    [$actorId, $conferenceId, $trackId, $submissionId, $submissionId, $submissionId, 'phase1.rollback_probe'],
);
$assert(array_sum(array_map('intval', $remaining)) === 0, 'Rollback left temporary probe rows behind.');
$assert($actorSeen === $actorId, '@app_user_id was not propagated to the status-history trigger.');
$assert($auditUpdateBlocked, 'Audit immutability was not verified.');
$assert($auditDeleteBlocked, 'Audit deletion protection was not verified.');
$assert($fkRejected, 'Foreign key rejection was not verified.');

$idle = Db::connection();
$actorClear = $idle->first('SELECT @app_user_id AS actor');
$assert($actorClear['actor'] === null, '@app_user_id was not cleared before connection reuse.');
Db::release($idle);

echo json_encode([
    'database' => $identity['db'],
    'principal' => $identity['principal'],
    'trust_creators_off' => true,
    'tables' => count($tables),
    'triggers' => count($triggerNames),
    'foreign_keys' => (int) $fk['n'],
    'utc_and_utf8mb4' => true,
    'unicode_round_trip' => true,
    'decimal_value' => $decimal[0]['decimal_value'],
    'payments_amount' => 'DECIMAL(12,2)',
    'rollback_clean' => true,
    'submission_history_trigger_actor' => $actorSeen,
    'audit_update_blocked' => true,
    'audit_delete_blocked' => true,
    'foreign_key_rejected' => true,
    'app_user_id_cleared' => true,
    'grants' => $grants,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
Db::closeAll();
