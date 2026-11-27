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
    throw new InvalidArgumentException('Usage: php scripts/seed-auth-invitation-contract.php <lowercase-alphanumeric-stamp>');
}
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
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['e2e-conf']);
$inviter = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($conference === null || $inviter === null) {
    throw new RuntimeException('The insert-only auth base fixtures are required first.');
}
$conferenceId = (string) $conference['id'];
$fixtureUsers = [];
$tokens = [];
foreach (['zn', 'zp'] as $backend) {
    $run = $backend . $stamp . '3';
    $email = 'invite-' . $run . '@example.com';
    $rawToken = 'invite-token-' . $run;
    $expiredToken = 'expired-invite-' . $run;
    $expiredSession = 'expired-session-' . $run;
    $revokedSession = 'revoked-session-' . $run;
    $fixtureUsers[] = $email;
    $tokens[$run] = compact('email', 'rawToken', 'expiredToken', 'expiredSession', 'revokedSession');
}
$present = (int) $db->first('SELECT COUNT(*) AS n FROM users WHERE email IN (?, ?)', $fixtureUsers)['n'];
if ($present !== 0) {
    throw new RuntimeException('Invitation fixture accounts already exist; choose a new stamp rather than overwriting them.');
}
$hashes = [];
foreach ($tokens as $data) {
    foreach (['rawToken', 'expiredToken', 'expiredSession', 'revokedSession'] as $field) {
        $hashes[] = hash('sha256', $data[$field]);
    }
}
$placeholders = implode(',', array_fill(0, count($hashes), '?'));
if ((int) $db->first("SELECT COUNT(*) AS n FROM auth_tokens WHERE token_hash IN ({$placeholders})", $hashes)['n'] !== 0
    || (int) $db->first("SELECT COUNT(*) AS n FROM auth_sessions WHERE token_hash IN ({$placeholders})", $hashes)['n'] !== 0) {
    throw new RuntimeException('Invitation test token hashes already exist; refusing to overwrite them.');
}

Db::tx(null, static function (Connection $tx) use ($tokens, $conferenceId, $inviter): void {
    foreach ($tokens as $run => $data) {
        $tx->run('INSERT INTO users (email, full_name) VALUES (?, ?)', [$data['email'], 'Contract Invitee']);
        $userId = (string) $tx->first('SELECT id FROM users WHERE email = ?', [$data['email']])['id'];
        $tx->run(
            "INSERT INTO conference_members (conference_id, user_id, role_code, added_by) VALUES (?, ?, 'staff', ?)",
            [$conferenceId, $userId, $inviter['id']],
        );
        $tx->run(
            "INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, created_by)
             VALUES (?, 'invitation', ?, DATE_ADD(NOW(3), INTERVAL 1 DAY), ?),
                    (?, 'invitation', ?, DATE_SUB(NOW(3), INTERVAL 1 DAY), ?)",
            [$userId, hash('sha256', $data['rawToken']), $inviter['id'], $userId, hash('sha256', $data['expiredToken']), $inviter['id']],
        );
        foreach (['expiredSession' => false, 'revokedSession' => true] as $field => $revoked) {
            $tx->run(
                'INSERT INTO auth_sessions (user_id, token_hash, remember_me, is_admin_session, conference_id, expires_at, revoked_at)
                 VALUES (?, ?, 0, 0, ?, DATE_SUB(NOW(3), INTERVAL 1 DAY), ' . ($revoked ? 'NOW(3)' : 'NULL') . ')',
                [$userId, hash('sha256', $data[$field]), $conferenceId],
            );
        }
    }
});

Db::closeAll();
echo json_encode([
    'database' => 'conference_cms_php_test',
    'inserted_invitees' => count($fixtureUsers),
    'inserted_active_expired_invitation_tokens' => count($tokens) * 2,
    'inserted_expired_and_revoked_sessions' => count($tokens) * 2,
    'mutations' => 'INSERT only; no cleanup or overwrite',
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
