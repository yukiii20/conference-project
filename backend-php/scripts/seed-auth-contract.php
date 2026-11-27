<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Refusing auth fixture setup outside conference_cms_php_test.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db');
if (($identity['db'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Connected database identity is not conference_cms_php_test.');
}
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Database principal does not have the expected test-only grants.');
}
$fixtureEmails = ['e2e-admin@example.com', 'e2e-convenor@example.com', 'e2e-staff@example.com'];
$existingUsers = (int) $db->first('SELECT COUNT(*) AS n FROM users WHERE email IN (?, ?, ?)', $fixtureEmails)['n'];
$existingConference = (int) $db->first('SELECT COUNT(*) AS n FROM conferences WHERE slug = ?', ['e2e-conf'])['n'];
if ($existingUsers !== 0 || $existingConference !== 0) {
    throw new RuntimeException('Auth contract fixture identifiers already exist; refusing to update or delete them.');
}
$roles = array_column($db->query('SELECT code FROM roles WHERE code IN (?, ?)', ['admin', 'convenor']), 'code');
if (count($roles) !== 2) {
    throw new RuntimeException('Authoritative admin and convenor role records are required.');
}

$passwordHash = password_hash('Str0ng!Pass1', PASSWORD_BCRYPT, ['cost' => 12]);
if ($passwordHash === false) {
    throw new RuntimeException('Could not hash the auth fixture password.');
}

Db::tx(null, static function (Connection $tx) use ($fixtureEmails, $passwordHash): void {
    $fixtureUsers = [
        ['e2e-admin@example.com', 'E2E Admin', '+9779811111111'],
        ['e2e-convenor@example.com', 'E2E Convenor', '+9779822222222'],
        ['e2e-staff@example.com', 'E2E Staff', '+9779855555555'],
    ];
    $userIds = [];
    foreach ($fixtureUsers as [$email, $fullName, $phone]) {
        $tx->run('INSERT INTO users (email, password_hash, full_name, phone) VALUES (?, ?, ?, ?)', [$email, $passwordHash, $fullName, $phone]);
        $userIds[$email] = (string) $tx->first('SELECT id FROM users WHERE email = ?', [$email])['id'];
    }
    $adminId = $userIds[$fixtureEmails[0]];
    $tx->run(
        "INSERT INTO platform_user_roles (user_id, role_code) VALUES (?, 'admin')",
        [$adminId],
    );
    $tx->run(
        "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
         VALUES ('e2e-conf', 'E2ECONF', 'E2E Test Conference', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 3 DAY), 'submission_open', 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
        [$adminId],
    );
    $conferenceId = (string) $tx->first('SELECT id FROM conferences WHERE slug = ?', ['e2e-conf'])['id'];
    $tx->run('INSERT INTO conference_settings (conference_id, registration_requires_payment) VALUES (?, FALSE)', [$conferenceId]);
    $tx->run(
        "INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, closes_at)
         VALUES (?, 'registration', DATE_SUB(NOW(3), INTERVAL 1 DAY), DATE_ADD(NOW(3), INTERVAL 30 DAY))",
        [$conferenceId],
    );
    $tx->run(
        "INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'convenor')",
        [$conferenceId, $userIds[$fixtureEmails[1]]],
    );
});

Db::closeAll();
echo json_encode([
    'database' => 'conference_cms_php_test',
    'inserted_users' => 3,
    'inserted_conferences' => 1,
    'mutations' => 'INSERT only; no cleanup or overwrite',
    'email_mode_required' => 'console',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
