<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

/** Parse strict UTF-8 RFC 4180 CSV without silently accepting stray quotes. */
function readCsv(string $path): array
{
    $content = file_get_contents($path);
    if ($content === false || !mb_check_encoding($content, 'UTF-8')) {
        throw new RuntimeException('CSV is missing or is not valid UTF-8: ' . basename($path));
    }
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
    $rows = [];
    $row = [];
    $field = '';
    $quoted = false;
    $afterQuote = false;
    $atFieldStart = true;
    $length = strlen($content);

    for ($i = 0; $i < $length; $i++) {
        $char = $content[$i];
        if ($quoted) {
            if ($char === '"') {
                if (($content[$i + 1] ?? '') === '"') {
                    $field .= '"';
                    $i++;
                } else {
                    $quoted = false;
                    $afterQuote = true;
                }
            } else {
                $field .= $char;
            }
            continue;
        }

        if ($afterQuote) {
            if ($char === ',') {
                $row[] = $field;
                $field = '';
                $afterQuote = false;
                $atFieldStart = true;
            } elseif ($char === "\r" || $char === "\n") {
                $row[] = $field;
                if (count($row) !== 1 || $row[0] !== '') {
                    $rows[] = $row;
                }
                $row = [];
                $field = '';
                $afterQuote = false;
                $atFieldStart = true;
                if ($char === "\r" && ($content[$i + 1] ?? '') === "\n") {
                    $i++;
                }
            } else {
                throw new RuntimeException('Malformed CSV quoting in ' . basename($path) . ' near byte ' . $i . '.');
            }
            continue;
        }

        if ($atFieldStart && $char === '"') {
            $quoted = true;
            $atFieldStart = false;
        } elseif ($char === ',') {
            $row[] = $field;
            $field = '';
            $atFieldStart = true;
        } elseif ($char === "\r" || $char === "\n") {
            $row[] = $field;
            if (count($row) !== 1 || $row[0] !== '') {
                $rows[] = $row;
            }
            $row = [];
            $field = '';
            $atFieldStart = true;
            if ($char === "\r" && ($content[$i + 1] ?? '') === "\n") {
                $i++;
            }
        } elseif ($char === '"') {
            throw new RuntimeException('Unescaped quote in ' . basename($path) . ' near byte ' . $i . '.');
        } else {
            $field .= $char;
            $atFieldStart = false;
        }
    }
    if ($quoted) {
        throw new RuntimeException('Unclosed quoted field in ' . basename($path) . '.');
    }
    if ($afterQuote || $field !== '' || $row !== [] || !$atFieldStart) {
        $row[] = $field;
        $rows[] = $row;
    }
    if ($rows === []) {
        throw new RuntimeException('CSV is empty: ' . basename($path));
    }

    $header = array_shift($rows);
    if (count($header) !== count(array_unique($header)) || in_array('', $header, true)) {
        throw new RuntimeException('CSV has duplicate or blank column names: ' . basename($path));
    }
    foreach ($rows as $index => $values) {
        if (count($values) !== count($header)) {
            throw new RuntimeException('CSV row has the wrong number of columns in ' . basename($path) . ' at record ' . ($index + 2) . '.');
        }
    }
    return [$header, array_map(static fn (array $values): array => array_combine($header, $values), $rows)];
}

function loadRecords(string $directory, string $file, array $expectedHeader, array $keyColumns, array $requiredColumns): array
{
    [$header, $records] = readCsv($directory . DIRECTORY_SEPARATOR . $file);
    if ($header !== $expectedHeader) {
        throw new RuntimeException('Unexpected CSV header in ' . $file . '.');
    }
    $seen = [];
    foreach ($records as $index => $record) {
        foreach ($requiredColumns as $column) {
            if (!isset($record[$column]) || trim((string) $record[$column]) === '') {
                throw new RuntimeException('Required value is blank in ' . $file . ' record ' . ($index + 2) . '.');
            }
        }
        $key = implode("\0", array_map(static fn (string $column): string => (string) $record[$column], $keyColumns));
        if (isset($seen[$key])) {
            throw new RuntimeException('Duplicate key in ' . $file . ' record ' . ($index + 2) . '.');
        }
        $seen[$key] = true;
    }
    return $records;
}

function loadEmailTemplates(string $directory): array
{
    $hexFile = 'email_templates_hex.csv';
    if (is_file($directory . DIRECTORY_SEPARATOR . $hexFile)) {
        $encoded = loadRecords(
            $directory,
            $hexFile,
            ['template_key', 'subject_hex', 'body_html_hex', 'is_active'],
            ['template_key'],
            ['template_key', 'subject_hex', 'body_html_hex', 'is_active'],
        );
        $decoded = [];
        foreach ($encoded as $index => $row) {
            $template = ['template_key' => $row['template_key'], 'is_active' => $row['is_active']];
            foreach (['subject_hex' => 'subject', 'body_html_hex' => 'body_html'] as $source => $destination) {
                $hex = $row[$source];
                if ($hex === '' || strlen($hex) % 2 !== 0 || !ctype_xdigit($hex)) {
                    throw new RuntimeException('Invalid hexadecimal template field in record ' . ($index + 2) . '.');
                }
                $value = hex2bin($hex);
                if ($value === false || !mb_check_encoding($value, 'UTF-8')) {
                    throw new RuntimeException('Template field is not valid UTF-8 after hexadecimal decoding in record ' . ($index + 2) . '.');
                }
                if (trim($value) === '') {
                    throw new RuntimeException('Decoded email template subject/body is blank in record ' . ($index + 2) . '.');
                }
                if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}|-----BEGIN (RSA |EC )?PRIVATE KEY-----|Bearer\s+[A-Za-z0-9._-]{16,}|(?:password|secret|api[_-]?key)\s*[:=]\s*\S+/i', $value)) {
                    throw new RuntimeException('Sensitive-looking content detected in email_templates_hex.csv.');
                }
                $template[$destination] = $value;
            }
            $decoded[] = $template;
        }
        return [$decoded, $hexFile];
    }

    $file = 'email_templates.csv';
    $rows = loadRecords(
        $directory,
        $file,
        ['template_key', 'subject', 'body_html', 'is_active'],
        ['template_key'],
        ['template_key', 'subject', 'body_html', 'is_active'],
    );
    return [$rows, $file];
}

function insertRows(Connection $connection, string $table, array $columns, array $updates, array $rows): void
{
    $quotedColumns = implode(', ', array_map(static fn (string $column): string => '`' . $column . '`', $columns));
    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
    $upsert = implode(', ', array_map(static fn (string $column): string => '`' . $column . '` = VALUES(`' . $column . '`)', $updates));
    $sql = "INSERT INTO `{$table}` ({$quotedColumns}) VALUES ({$placeholders}) ON DUPLICATE KEY UPDATE {$upsert}";
    foreach ($rows as $row) {
        $connection->run($sql, array_map(static fn (string $column): mixed => $row[$column], $columns));
    }
}

$catalogOnly = in_array('--catalog-only', $argv, true);
$allowedArgs = ['--catalog-only'];
if (array_diff(array_slice($argv, 1), $allowedArgs) !== []) {
    fwrite(STDERR, "Usage: php scripts/import-reference-data.php [--catalog-only]\n");
    exit(2);
}

$directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'reference-export';
if (!is_dir($directory)) {
    // Other computers: the non-sensitive reference rows committed in database-schema/reference.
    $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'database-schema' . DIRECTORY_SEPARATOR . 'reference';
}
$roles = loadRecords($directory, 'roles.csv', ['code', 'name', 'scope', 'description', 'created_at'], ['code'], ['code', 'name', 'scope', 'created_at']);
$permissions = loadRecords($directory, 'permissions.csv', ['code', 'module', 'description', 'created_at'], ['code'], ['code', 'module', 'created_at']);
$rolePermissions = loadRecords($directory, 'role_permissions.csv', ['role_code', 'permission_code', 'created_at'], ['role_code', 'permission_code'], ['role_code', 'permission_code', 'created_at']);
$deadlineTypes = loadRecords($directory, 'deadline_types.csv', ['code', 'name', 'is_window', 'sort_order', 'created_at'], ['code'], ['code', 'name', 'is_window', 'sort_order', 'created_at']);
$emailTemplates = [];
$emailTemplateSource = null;
if (!$catalogOnly) {
    [$emailTemplates, $emailTemplateSource] = loadEmailTemplates($directory);
}

$roleCodes = array_column($roles, 'code');
$permissionCodes = array_column($permissions, 'code');
foreach ($rolePermissions as $index => $grant) {
    if (!in_array($grant['role_code'], $roleCodes, true) || !in_array($grant['permission_code'], $permissionCodes, true)) {
        throw new RuntimeException('Orphan role-permission mapping in record ' . ($index + 2) . '.');
    }
}
foreach (array_merge($roles, $permissions, $rolePermissions, $deadlineTypes) as $record) {
    if (isset($record['created_at']) && !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/', $record['created_at'])) {
        throw new RuntimeException('Invalid created_at timestamp in exported catalog data.');
    }
}
foreach ($roles as $record) {
    if (!in_array($record['scope'], ['platform', 'conference', 'derived'], true)) {
        throw new RuntimeException('Invalid role scope in exported catalog data.');
    }
}
foreach ($deadlineTypes as $record) {
    if (!in_array($record['is_window'], ['0', '1'], true) || !preg_match('/^\d+$/', $record['sort_order'])) {
        throw new RuntimeException('Invalid deadline type value in exported catalog data.');
    }
}
foreach ($emailTemplates as $record) {
    if (!preg_match('/^[a-z0-9_]{2,60}$/', $record['template_key']) || !in_array($record['is_active'], ['0', '1'], true)) {
        throw new RuntimeException('Invalid email template key or is_active value.');
    }
}

$env = Env::all();
// The dedicated PHP databases: the shared migration test DB, the isolated verification DB
// (scripts/verify-db/provision.ps1) and the working DB. Never the Node reference databases.
// conference_cms_local is the clean working database (scripts/local-db/provision.ps1); it is only
// ever seeded once, while empty (see the pre-count checks below).
$allowedTargets = ['conference_cms_php_test', 'conference_cms_php_verify', 'conference_cms_local'];
$target = (string) $env['DB_NAME'];
if (!in_array($target, $allowedTargets, true)) {
    throw new RuntimeException('Refusing to import outside ' . implode(' / ', $allowedTargets) . '.');
}
$connection = Db::pool();
$identity = $connection->first('SELECT DATABASE() AS db, @@GLOBAL.log_bin_trust_function_creators AS trust_creators');
if ($identity['db'] !== $target || (int) $identity['trust_creators'] !== 0) {
    throw new RuntimeException('Database identity mismatch or log_bin_trust_function_creators is not OFF.');
}
$grants = $connection->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
// Exactly one global USAGE line; every other grant must be on the target database (whole-database
// or per-table least-privilege grants), never on another schema or globally.
$usage = array_values(array_filter($grants, static fn (string $g): bool => str_starts_with($g, 'GRANT USAGE ON *.* TO ')));
$scoped = array_filter($grants, static fn (string $g): bool => preg_match('/ ON `' . preg_quote($target, '/') . '`\.(\*|`[a-z0-9_]+`) TO /', $g) === 1);
if (count($usage) !== 1 || count($usage) + count($scoped) !== count($grants) || $scoped === []) {
    throw new RuntimeException('Restricted database grant set did not match the expected database-only grant.');
}
$preCounts = [
    'roles' => (int) $connection->first('SELECT COUNT(*) AS n FROM roles')['n'],
    'permissions' => (int) $connection->first('SELECT COUNT(*) AS n FROM permissions')['n'],
    'role_permissions' => (int) $connection->first('SELECT COUNT(*) AS n FROM role_permissions')['n'],
    'deadline_types' => (int) $connection->first('SELECT COUNT(*) AS n FROM deadline_types')['n'],
];
$expected = [
    'roles' => count($roles),
    'permissions' => count($permissions),
    'role_permissions' => count($rolePermissions),
    'deadline_types' => count($deadlineTypes),
];
foreach ($preCounts as $table => $count) {
    if ($count !== 0 && $count !== $expected[$table]) {
        throw new RuntimeException('Existing row count for ' . $table . ' is neither empty nor equal to the validated export; refusing import.');
    }
}
if ($emailTemplates !== []) {
    $existingGlobalTemplates = (int) $connection->first('SELECT COUNT(*) AS n FROM email_templates WHERE conference_id IS NULL')['n'];
    if ($existingGlobalTemplates !== 0 && $existingGlobalTemplates !== count($emailTemplates)) {
        throw new RuntimeException('Existing global template count is neither empty nor equal to the validated export; refusing import.');
    }
}

Db::tx(null, static function (Connection $tx) use ($roles, $permissions, $rolePermissions, $deadlineTypes, $emailTemplates): void {
    insertRows($tx, 'roles', ['code', 'name', 'scope', 'description', 'created_at'], ['name', 'scope', 'description', 'created_at'], $roles);
    insertRows($tx, 'permissions', ['code', 'module', 'description', 'created_at'], ['module', 'description', 'created_at'], $permissions);
    insertRows($tx, 'role_permissions', ['role_code', 'permission_code', 'created_at'], ['created_at'], $rolePermissions);
    insertRows($tx, 'deadline_types', ['code', 'name', 'is_window', 'sort_order', 'created_at'], ['name', 'is_window', 'sort_order', 'created_at'], $deadlineTypes);
    if ($emailTemplates !== []) {
        $templateRows = array_map(static fn (array $row): array => $row + ['conference_id' => null], $emailTemplates);
        insertRows($tx, 'email_templates', ['conference_id', 'template_key', 'subject', 'body_html', 'is_active'], ['subject', 'body_html', 'is_active'], $templateRows);
    }
});

$counts = [
    'roles' => (int) $connection->first('SELECT COUNT(*) AS n FROM roles')['n'],
    'permissions' => (int) $connection->first('SELECT COUNT(*) AS n FROM permissions')['n'],
    'role_permissions' => (int) $connection->first('SELECT COUNT(*) AS n FROM role_permissions')['n'],
    'deadline_types' => (int) $connection->first('SELECT COUNT(*) AS n FROM deadline_types')['n'],
];
if ($counts !== $expected) {
    throw new RuntimeException('Post-import counts differ from the validated CSV record counts.');
}
if ($emailTemplates !== []) {
    $counts['email_templates_global'] = (int) $connection->first('SELECT COUNT(*) AS n FROM email_templates WHERE conference_id IS NULL')['n'];
    if ($counts['email_templates_global'] !== count($emailTemplates)) {
        throw new RuntimeException('Post-import global email-template count differs from the validated CSV record count.');
    }
    $expectedTemplateHashes = [];
    foreach ($emailTemplates as $template) {
        $expectedTemplateHashes[$template['template_key']] = hash('sha256', $template['subject'] . "\0" . $template['body_html'] . "\0" . $template['is_active']);
    }
    $actualTemplateHashes = [];
    foreach ($connection->query('SELECT template_key, subject, body_html, is_active FROM email_templates WHERE conference_id IS NULL') as $template) {
        $actualTemplateHashes[$template['template_key']] = hash('sha256', $template['subject'] . "\0" . $template['body_html'] . "\0" . (string) $template['is_active']);
    }
    ksort($expectedTemplateHashes, SORT_STRING);
    ksort($actualTemplateHashes, SORT_STRING);
    if ($actualTemplateHashes !== $expectedTemplateHashes) {
        throw new RuntimeException('Stored global email templates differ from the validated export.');
    }
}
$orphanMappings = (int) $connection->first(
    'SELECT COUNT(*) AS n FROM role_permissions rp LEFT JOIN roles r ON r.code = rp.role_code LEFT JOIN permissions p ON p.code = rp.permission_code WHERE r.code IS NULL OR p.code IS NULL',
)['n'];
if ($orphanMappings !== 0) {
    throw new RuntimeException('Post-import database contains an orphan role-permission mapping.');
}
$audienceCodes = [
    'audience.ask_question', 'audience.download_materials', 'audience.give_feedback',
    'audience.moderate', 'audience.view_accepted_abstracts', 'audience.view_content',
];
$missingAudienceCodes = array_values(array_diff($audienceCodes, $permissionCodes));
if ($missingAudienceCodes !== []) {
    throw new RuntimeException('The validated export is missing required Node audience permissions.');
}
$requiredAudienceMappings = [
    'attendee:audience.ask_question',
    'attendee:audience.download_materials',
    'attendee:audience.give_feedback',
    'attendee:audience.view_accepted_abstracts',
    'attendee:audience.view_content',
    'convenor:audience.moderate',
    'manager:audience.moderate',
];
$exportAudienceMappings = [];
foreach ($rolePermissions as $mapping) {
    if (in_array($mapping['permission_code'], $audienceCodes, true)) {
        $exportAudienceMappings[] = $mapping['role_code'] . ':' . $mapping['permission_code'];
    }
}
sort($exportAudienceMappings, SORT_STRING);
$expectedAudienceMappings = $requiredAudienceMappings;
sort($expectedAudienceMappings, SORT_STRING);
if ($exportAudienceMappings !== $expectedAudienceMappings) {
    throw new RuntimeException('Audience role-permission mappings differ from the validated Node authorization matrix.');
}
$actualAudienceCodes = array_column($connection->query('SELECT code FROM permissions WHERE code LIKE ?', ['audience.%']), 'code');
sort($actualAudienceCodes, SORT_STRING);
$expectedAudienceCodes = $audienceCodes;
sort($expectedAudienceCodes, SORT_STRING);
if ($actualAudienceCodes !== $expectedAudienceCodes) {
    throw new RuntimeException('Post-import audience permission codes differ from the validated export.');
}
$actualAudienceMappings = array_map(
    static fn (array $mapping): string => $mapping['role_code'] . ':' . $mapping['permission_code'],
    $connection->query('SELECT role_code, permission_code FROM role_permissions WHERE permission_code LIKE ?', ['audience.%']),
);
sort($actualAudienceMappings, SORT_STRING);
if ($actualAudienceMappings !== $expectedAudienceMappings) {
    throw new RuntimeException('Post-import audience role-permission mappings differ from the validated export.');
}
echo json_encode([
    'target' => $identity['db'],
    'mode' => $catalogOnly ? 'catalog_only' : 'all_reference_data',
    'email_template_source' => $emailTemplateSource,
    'inserted_or_updated' => $counts,
    'orphan_mappings' => $orphanMappings,
    'audience_permissions' => $actualAudienceCodes,
    'audience_role_permissions' => $actualAudienceMappings,
    'email_templates_skipped' => $catalogOnly,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
Db::closeAll();
