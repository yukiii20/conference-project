<?php

declare(strict_types=1);

// Restores missing standard e2e-conf fixture accounts/memberships in conference_cms_php_test that
// the one-time initial copy of this database apparently never included (or that were lost since):
// e2e-staff@example.com existed but had no membership; e2e-manager@example.com and
// e2e-reviewer@example.com did not exist at all. Every value below is copied verbatim from the
// original, unmodified server/tests/e2eSeed.ts (lines ~296-345) -- not invented -- just targeting
// this isolated migration database instead of conference_cms_test, which that script hardcodes and
// which this migration is not permitted to touch.

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test' || !in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing fixture restoration outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}

Db::tx(null, static function (Connection $conn): void {
    $conference = $conn->first("SELECT id FROM conferences WHERE slug = 'e2e-conf'");
    if ($conference === null) {
        throw new RuntimeException('The base e2e-conf fixture conference is missing entirely.');
    }
    $conferenceId = $conference['id'];
    $convenor = $conn->first("SELECT id FROM users WHERE email = 'e2e-convenor@example.com'");
    if ($convenor === null) {
        throw new RuntimeException('The base e2e-convenor fixture user is missing.');
    }
    $passwordHash = $conn->first("SELECT password_hash FROM users WHERE email = 'e2e-convenor@example.com'")['password_hash'];

    $fixtures = [
        ['email' => 'e2e-staff@example.com', 'full_name' => 'E2E Staff', 'phone' => '+9779855555555', 'role' => 'staff'],
        ['email' => 'e2e-reviewer@example.com', 'full_name' => 'E2E Reviewer', 'phone' => '+9779866666666', 'role' => 'reviewer'],
        ['email' => 'e2e-manager@example.com', 'full_name' => 'E2E Manager', 'phone' => '+9779877777777', 'role' => 'manager'],
    ];

    foreach ($fixtures as $f) {
        $user = $conn->first('SELECT id FROM users WHERE email = ?', [$f['email']]);
        if ($user === null) {
            $conn->run('INSERT INTO users (email, password_hash, full_name, phone) VALUES (?, ?, ?, ?)',
                [$f['email'], $passwordHash, $f['full_name'], $f['phone']]);
            $user = $conn->first('SELECT id FROM users WHERE email = ?', [$f['email']]);
            echo "Created user {$f['email']}\n";
        }
        $userId = $user['id'];
        $membership = $conn->first('SELECT role_code FROM conference_members WHERE conference_id = ? AND user_id = ?',
            [$conferenceId, $userId]);
        if ($membership === null) {
            $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, ?)",
                [$conferenceId, $userId, $f['role']]);
            $conn->run(
                "INSERT INTO role_requests (user_id, conference_id, role_code, status, reviewed_by, reviewed_at)
                 VALUES (?, ?, ?, 'approved', ?, NOW(3))",
                [$userId, $conferenceId, $f['role'], $convenor['id']],
            );
            echo "Granted {$f['role']} membership to {$f['email']} at e2e-conf\n";
        } else {
            echo "{$f['email']} already has membership ({$membership['role_code']}); left unchanged\n";
        }
    }
});
