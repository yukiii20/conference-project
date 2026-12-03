<?php

declare(strict_types=1);

/**
 * Read-only verification of the working database conference_cms_local.
 *
 *   php scripts/local-db/verify-local.php [--credentials=.env.local-db] [--fresh]
 *
 * --credentials  file (relative to backend-php/) holding DB_NAME / DB_USER / DB_PASSWORD
 *                (DB_DATABASE / DB_USERNAME also accepted). Default: .env.
 * --fresh        additionally require every non-reference table to be empty (right after
 *                provisioning, before the Super Admin is created).
 *
 * Plain PDO (no Laravel boot), session set READ ONLY: this script cannot write. It never prints
 * credentials. Exit 0 = every check passed, 1 = a check failed, 2 = refused / could not connect.
 */

const WORKING_DB = 'conference_cms_local';
const APP_USER = 'cms_local_app@localhost';
const OWNER = 'cms_local_owner@localhost';

$opts = getopt('', ['credentials::', 'fresh']);
$backend = dirname(__DIR__, 2);
$credFile = $opts['credentials'] ?? '.env';
if (!preg_match('/^\.env(\.[a-z0-9-]+)?$/', $credFile)) {
    fwrite(STDERR, "--credentials must name a .env file inside backend-php/.\n");
    exit(2);
}
$readEnv = static function (string $file) use ($backend): array {
    $vars = [];
    foreach (@file($backend . '/' . $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
            $v = trim($m[2]);
            if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $vars[$m[1]] = $v;
        }
    }
    return $vars;
};
$vars = $readEnv($credFile);
$db = $vars['DB_NAME'] ?? $vars['DB_DATABASE'] ?? '';
$user = $vars['DB_USER'] ?? $vars['DB_USERNAME'] ?? '';
if ($db !== WORKING_DB) {
    fwrite(STDERR, "Refusing: $credFile does not point at " . WORKING_DB . ".\n");
    exit(2);
}
$connect = static function (string $user, string $password) use ($vars, $db): PDO {
    $pdo = new PDO('mysql:host=' . ($vars['DB_HOST'] ?? '127.0.0.1') . ';port=' . ($vars['DB_PORT'] ?? '3306') . ';dbname=' . $db . ';charset=utf8mb4',
        $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    return $pdo;
};
try {
    $pdo = $connect($user, $vars['DB_PASSWORD'] ?? '');
} catch (PDOException $e) {
    fwrite(STDERR, "Could not connect to " . WORKING_DB . " (" . preg_replace('/using password.*/i', '', $e->getMessage()) . ")\n");
    exit(2);
}

$failed = 0;
$check = static function (string $label, bool $ok, string $detail = '') use (&$failed): void {
    printf("  %-5s %s%s\n", $ok ? 'ok' : 'FAIL', $label, $detail !== '' ? "  ($detail)" : '');
    if (!$ok) {
        $failed++;
    }
};
$one = static fn (string $sql, array $p = []) => (function () use ($pdo, $sql, $p) {
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchColumn();
})();
$col = static fn (string $sql, array $p = []) => (function () use ($pdo, $sql, $p) {
    $s = $pdo->prepare($sql);
    $s->execute($p);
    return $s->fetchAll(PDO::FETCH_COLUMN);
})();

echo "Verifying " . WORKING_DB . " (read-only)\n\n[1] Identity and privileges\n";
$who = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS principal')->fetch();
$check('connected to ' . WORKING_DB, $who['db'] === WORKING_DB);
$check('connected as the application principal', $who['principal'] === APP_USER, (string) $who['principal']);
$grants = $col('SHOW GRANTS FOR CURRENT_USER()');
$bad = array_filter($grants, static fn (string $g) => !str_starts_with($g, 'GRANT USAGE ON *.* ')
    && preg_match('/ ON `' . WORKING_DB . '`\.(\*|`[a-z0-9_]+`) TO /', $g) !== 1);
$check('no grant outside ' . WORKING_DB, $bad === []);
$check('no ALL PRIVILEGES / GRANT OPTION / DDL', !preg_match('/ALL PRIVILEGES|GRANT OPTION|\bCREATE\b|\bDROP\b|\bALTER\b|\bTRIGGER\b|\bSUPER\b/', implode("\n", $grants)));
$auditGrant = array_filter($grants, static fn (string $g) => str_contains($g, '`audit_logs`'));
$check('audit_logs is append-only for the app (no UPDATE/DELETE grant)', $auditGrant === []);

echo "\n[2] Schema\n";
$schemaFile = is_file($backend . '/storage/local-schema.sql') ? $backend . '/storage/local-schema.sql' : dirname($backend) . '/current_schema.sql';
$dump = @file_get_contents($schemaFile) ?: '';
$tables = (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
$check('71 tables', $tables === 71, (string) $tables);
// MySQL lists triggers only to accounts with the TRIGGER privilege, which the application must not
// have, so this one query uses the dump account that provision.ps1 stores in .env.local-db.
$dumpAccount = $readEnv('.env.local-db');
$triggerRows = [];
try {
    $triggerRows = $connect($dumpAccount['BACKUP_DB_USER'] ?? '', $dumpAccount['BACKUP_DB_PASSWORD'] ?? '')
        ->query('SELECT trigger_name AS trigger_name, definer AS definer FROM information_schema.triggers WHERE trigger_schema = DATABASE()')->fetchAll();
} catch (PDOException) {
    $check('dump account from .env.local-db can connect (needed to read triggers)', false);
}
$check('14 triggers', count($triggerRows) === 14, (string) count($triggerRows));
$definers = array_unique(array_column($triggerRows, 'definer'));
$check('every trigger runs as the locked owner account', $definers === [OWNER], implode(',', $definers));
if ($dump !== '') {
    preg_match_all('/TRIGGER `(\w+)` (BEFORE|AFTER)/', $dump, $m);
    $expectedTriggers = $m[1];
    sort($expectedTriggers);
    $actualTriggers = array_column($triggerRows, 'trigger_name');
    sort($actualTriggers);
    $check('trigger names match the canonical schema', $actualTriggers === $expectedTriggers);
    $fkExpected = preg_match_all('/\bFOREIGN KEY\b/', $dump);
    $fk = (int) $one("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()");
    $check('foreign keys match the canonical schema', $fk === $fkExpected, "$fk / $fkExpected");
    $uqExpected = preg_match_all('/^\s*UNIQUE KEY /m', $dump);
    $uq = (int) $one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND constraint_type = 'UNIQUE'");
    $check('unique constraints match the canonical schema', $uq === $uqExpected, "$uq / $uqExpected");
    $chkExpected = preg_match_all('/^\s*CONSTRAINT `\w+` CHECK /m', $dump);
    $chk = (int) $one("SELECT COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()");
    $check('check constraints match the canonical schema', $chk === $chkExpected, "$chk / $chkExpected");
    $idxExpected = preg_match_all('/^\s*(PRIMARY KEY|UNIQUE KEY|KEY|FULLTEXT KEY) /m', $dump);
    $idx = (int) $one("SELECT COUNT(DISTINCT table_name, index_name) FROM information_schema.statistics WHERE table_schema = DATABASE()");
    $check('indexes match the canonical schema', $idx === $idxExpected, "$idx / $idxExpected");
} else {
    $check('canonical schema file available for comparison', false, 'storage/local-schema.sql or current_schema.sql');
}
$charset = $pdo->query("SELECT default_character_set_name AS cs, default_collation_name AS co FROM information_schema.schemata WHERE schema_name = DATABASE()")->fetch();
$check('database charset utf8mb4 / utf8mb4_0900_ai_ci', $charset['cs'] === 'utf8mb4' && $charset['co'] === 'utf8mb4_0900_ai_ci', $charset['cs'] . '/' . $charset['co']);
$otherColl = (int) $one("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_collation <> 'utf8mb4_0900_ai_ci'");
$check('every table uses utf8mb4_0900_ai_ci', $otherColl === 0, (string) $otherColl);

echo "\n[3] Reference data\n";
$reference = [
    'roles' => [11, 'SELECT COUNT(*) FROM roles'],
    'permissions' => [28, 'SELECT COUNT(*) FROM permissions'],
    'role_permissions' => [51, 'SELECT COUNT(*) FROM role_permissions'],
    'deadline_types' => [7, 'SELECT COUNT(*) FROM deadline_types'],
    'global email templates' => [30, 'SELECT COUNT(*) FROM email_templates WHERE conference_id IS NULL'],
];
foreach ($reference as $label => [$want, $sql]) {
    $n = (int) $one($sql);
    $check("$label = $want", $n === $want, (string) $n);
}
$check('role super_admin exists', (int) $one("SELECT COUNT(*) FROM roles WHERE code IN ('admin','super_admin')") === 2);
$orphans = (int) $one('SELECT COUNT(*) FROM role_permissions rp LEFT JOIN roles r ON r.code = rp.role_code LEFT JOIN permissions p ON p.code = rp.permission_code WHERE r.code IS NULL OR p.code IS NULL');
$check('no orphan role-permission mappings', $orphans === 0, (string) $orphans);

echo "\n[4] No synthetic or test data\n";
$reserved = "(email LIKE '%@example.com' OR email LIKE '%@example.net' OR email LIKE '%@example.org' OR email LIKE '%.test' OR email LIKE '%.invalid' OR email LIKE '%.example' OR email LIKE '%.localhost' OR email LIKE '%.local')";
$n = (int) $one("SELECT COUNT(*) FROM users WHERE $reserved");
$check('no accounts on reserved test domains', $n === 0, (string) $n);
$n = (int) $one("SELECT COUNT(*) FROM conferences WHERE LOWER(name) LIKE '%e2e%' OR LOWER(slug) LIKE '%e2e%' OR LOWER(slug) LIKE 'contract-%' OR LOWER(name) LIKE '%synthetic%'");
$check('no E2E / contract / synthetic conferences', $n === 0, (string) $n);
$n = (int) $one("SELECT COUNT(*) FROM email_logs WHERE recipient_email LIKE '%@example.%' OR recipient_email LIKE '%.test' OR recipient_email LIKE '%.invalid' OR template_key IN ('retry_contract','synthetic.retry')");
$check('no synthetic queued email', $n === 0, (string) $n);
$n = (int) $one("SELECT COUNT(*) FROM email_templates WHERE conference_id IS NULL AND template_key IN ('migration_fixture_unavailable','retry_contract')");
$check('no fixture email templates', $n === 0, (string) $n);

$referenceTables = ['roles', 'permissions', 'role_permissions', 'deadline_types', 'email_templates'];
$dataTables = array_diff($col("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name"), $referenceTables);
$nonEmpty = [];
foreach ($dataTables as $t) {
    $c = (int) $one('SELECT COUNT(*) FROM `' . str_replace('`', '', $t) . '`');
    if ($c > 0) {
        $nonEmpty[$t] = $c;
    }
}
if (isset($opts['fresh'])) {
    $check('every non-reference table is empty (fresh database)', $nonEmpty === [], json_encode($nonEmpty));
} else {
    echo '  info  rows in operational tables: ' . ($nonEmpty === [] ? 'none' : json_encode($nonEmpty)) . "\n";
    $supers = (int) $one("SELECT COUNT(*) FROM platform_user_roles r JOIN users u ON u.id = r.user_id WHERE r.role_code = 'super_admin' AND u.status = 'active'");
    $check('at least one active Super Admin', $supers > 0, (string) $supers);
}

echo "\n" . ($failed === 0 ? 'All checks passed.' : "$failed check(s) FAILED.") . "\n";
exit($failed === 0 ? 0 : 1);
