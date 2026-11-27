<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$stamp = $argv[1] ?? '';
if (!preg_match('/^[a-z0-9]{4,40}$/', $stamp)) {
    throw new InvalidArgumentException('Usage: php scripts/seed-public-invitations-contract.php <lowercase-alphanumeric-stamp>');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Refusing invitation fixture setup outside conference_cms_php_test.');
}
$db = Db::pool();
if (($db->first('SELECT DATABASE() AS db')['db'] ?? null) !== 'conference_cms_php_test') {
    throw new RuntimeException('Connected database identity is not conference_cms_php_test.');
}
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Database principal does not have the expected test-only grants.');
}
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['e2e-conf']);
$inviter = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($conference === null || $inviter === null) {
    throw new RuntimeException('The insert-only auth base fixtures are required first.');
}
$conferenceId = (string) $conference['id'];
$runs = ['zn' . $stamp . '0', 'zp' . $stamp . '0'];
$accounts = [];
foreach ($runs as $run) {
    $accounts[] = ['run' => $run, 'type' => 'new', 'email' => 'public-invite-' . $run . '@example.com'];
    $accounts[] = ['run' => $run, 'type' => 'existing', 'email' => 'public-existing-' . $run . '@example.com'];
    $accounts[] = ['run' => $run, 'type' => 'concurrent', 'email' => 'public-concurrent-' . $run . '@example.com'];
}
$emails = array_column($accounts, 'email');
$marks = implode(',', array_fill(0, count($emails), '?'));
if ((int) $db->first("SELECT COUNT(*) AS n FROM users WHERE email IN ({$marks})", $emails)['n'] !== 0) {
    throw new RuntimeException('Invitation fixture accounts already exist; choose a new stamp rather than overwriting them.');
}
$tokens = [];
foreach ($runs as $run) {
    foreach (['public-invite-', 'expired-public-invite-', 'decline-public-invite-', 'cancelled-public-invite-', 'existing-public-invite-', 'concurrent-invite-'] as $prefix) {
        $tokens[] = hash('sha256', $prefix . $run);
    }
}
$marks = implode(',', array_fill(0, count($tokens), '?'));
if ((int) $db->first("SELECT COUNT(*) AS n FROM conference_invitations WHERE token_hash IN ({$marks})", $tokens)['n'] !== 0) {
    throw new RuntimeException('Invitation token fixture hashes already exist; refusing to overwrite them.');
}
$passwordHash = password_hash('Str0ng!Pass1', PASSWORD_BCRYPT, ['cost' => 12]);
if ($passwordHash === false) {
    throw new RuntimeException('Could not hash the existing-account fixture password.');
}

Db::tx(null, static function (Connection $tx) use ($accounts, $runs, $passwordHash, $conferenceId, $inviter): void {
    $ids = [];
    foreach ($accounts as $account) {
        $hash = $account['type'] === 'existing' ? $passwordHash : null;
        $tx->run('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)', [$account['email'], $hash, 'Contract Invitee']);
        $ids[$account['run'] . ':' . $account['type']] = (string) $tx->first('SELECT id FROM users WHERE email = ?', [$account['email']])['id'];
    }
    foreach ($runs as $run) {
        $newId = $ids[$run . ':new'];
        $existingId = $ids[$run . ':existing'];
        $concurrentId = $ids[$run . ':concurrent'];
        $records = [
            [$newId, 'staff', 'pending', 'public-invite-' . $run, 'DATE_ADD(NOW(3), INTERVAL 1 DAY)'],
            [$newId, 'author', 'pending', 'expired-public-invite-' . $run, 'DATE_SUB(NOW(3), INTERVAL 1 DAY)'],
            [$newId, 'reviewer', 'pending', 'decline-public-invite-' . $run, 'DATE_ADD(NOW(3), INTERVAL 1 DAY)'],
            [$newId, 'manager', 'cancelled', 'cancelled-public-invite-' . $run, 'DATE_ADD(NOW(3), INTERVAL 1 DAY)'],
            [$existingId, 'convenor', 'pending', 'existing-public-invite-' . $run, 'DATE_ADD(NOW(3), INTERVAL 1 DAY)'],
            [$concurrentId, 'staff', 'pending', 'concurrent-invite-' . $run, 'DATE_ADD(NOW(3), INTERVAL 1 DAY)'],
        ];
        foreach ($records as [$userId, $role, $status, $rawToken, $expiryExpression]) {
            $tx->run(
                "INSERT INTO conference_invitations (conference_id, user_id, email, role_code, token_hash, status, expires_at, invited_by)
                 VALUES (?, ?, (SELECT email FROM users WHERE id = ?), ?, ?, ?, {$expiryExpression}, ?)",
                [$conferenceId, $userId, $userId, $role, hash('sha256', $rawToken), $status, $inviter['id']],
            );
        }
    }
});

Db::closeAll();
echo json_encode([
    'database' => 'conference_cms_php_test',
    'inserted_accounts' => count($accounts),
    'inserted_invitation_records' => count($runs) * 6,
    'mutations' => 'INSERT only; no cleanup or overwrite',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
