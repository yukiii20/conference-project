<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$stamp = $argv[1] ?? '';
$withReadFixtures = ($argv[2] ?? '') === '--read-fixtures';
if (!preg_match('/^[a-z0-9]{4,20}$/', $stamp)) throw new InvalidArgumentException('Use a fresh lowercase alphanumeric test stamp.');
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test') throw new RuntimeException('Refusing fixture setup outside the isolated PHP test database.');
$db = Db::pool();
if (($db->first('SELECT DATABASE() AS db')['db'] ?? null) !== 'conference_cms_php_test') throw new RuntimeException('Connected database identity mismatch.');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) throw new RuntimeException('Restricted test grants are not present.');
$admin = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-admin@example.com']);
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['e2e-conf']);
$ownerEmail = "notify-owner-{$stamp}@example.test";
if (!$admin || !$conference || $db->first('SELECT id FROM users WHERE email = ?', [$ownerEmail])) throw new RuntimeException('Required fixtures are absent or this owner fixture already exists; use a fresh stamp.');
$role = $db->first("SELECT code FROM roles WHERE code = 'staff'");
if (!$role) throw new RuntimeException('Authoritative staff role is absent.');
$otherSlug = 'e2e-notif-' . $stamp;
$otherCode = 'N' . strtoupper(substr($stamp, 0, 6)) . strtoupper(bin2hex(random_bytes(4)));
if ($db->first('SELECT id FROM conferences WHERE slug = ?', [$otherSlug])) throw new RuntimeException('Refusing to overwrite a fixture conference. Use a fresh stamp.');
$titles = ["contract-{$stamp}-own", "contract-{$stamp}-global", "contract-{$stamp}-other"];
if ((int) $db->first('SELECT COUNT(*) AS n FROM notifications WHERE title IN (?, ?, ?)', $titles)['n'] !== 0) throw new RuntimeException('Refusing to overwrite notification fixtures. Use a fresh stamp.');
Db::tx(null, static function (Connection $tx) use ($admin, $conference, $ownerEmail, $otherSlug, $otherCode, $stamp, $titles, $withReadFixtures): void {
    $tx->run(
        "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
         VALUES (?, ?, 'Notification Scope Fixture', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 3 DAY), 'submission_open', 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
        [$otherSlug, $otherCode, $admin['id']],
    );
    $otherConference = $tx->first('SELECT id FROM conferences WHERE slug = ?', [$otherSlug])['id'];
    $tx->run('INSERT INTO users (email, password_hash, full_name) VALUES (?, ?, ?)', [$ownerEmail, password_hash('Str0ng!Pass1', PASSWORD_BCRYPT, ['cost'=>12]), 'Notification Contract Owner']);
    $owner = $tx->first('SELECT id FROM users WHERE email = ?', [$ownerEmail]);
    $tx->run("INSERT INTO conference_members (conference_id, user_id, role_code, status) VALUES (?, ?, 'staff', 'active')", [$conference['id'], $owner['id']]);
    $tx->run('INSERT INTO notifications (user_id, conference_id, type, title, body, created_at) VALUES (?, NULL, \'system\', ?, ?, NOW(3) - INTERVAL 1 SECOND)', [$owner['id'], $titles[1], 'Synthetic notification contract fixture.']);
    $tx->run('INSERT INTO notifications (user_id, conference_id, type, title, body) VALUES (?, ?, \'system\', ?, ?)', [$owner['id'], $conference['id'], $titles[0], 'Synthetic notification contract fixture.']);
    $tx->run('INSERT INTO notifications (user_id, conference_id, type, title, body) VALUES (?, ?, \'system\', ?, ?)', [$owner['id'], $otherConference, $titles[2], 'Synthetic notification contract fixture.']);
    if (!$withReadFixtures) {
        return;
    }
    foreach ([
        [$conference['id'], 'Visible contract chair session', 'published', 9],
        [$conference['id'], 'Cancelled contract chair session', 'cancelled', 10],
        [$otherConference, 'Other conference chair session', 'published', 11],
    ] as $index => [$conferenceId, $title, $status, $hour]) {
        $roomName = "Contract room $stamp $index";
        $tx->run('INSERT INTO rooms (conference_id, name) VALUES (?, ?)', [$conferenceId, $roomName]);
        $roomId = $tx->first('SELECT id FROM rooms WHERE conference_id = ? AND name = ?', [$conferenceId, $roomName])['id'];
        $tx->run(
            'INSERT INTO conference_sessions (conference_id, room_id, title, status, starts_at, ends_at)
            VALUES (?, ?, ?, ?, TIMESTAMP(CURDATE(), MAKETIME(?, 0, 0)), TIMESTAMP(CURDATE(), MAKETIME(?, 30, 0)))',
            [$conferenceId, $roomId, $title, $status, $hour, $hour],
        );
        $sessionId = $tx->first('SELECT id FROM conference_sessions WHERE room_id = ?', [$roomId])['id'];
        $tx->run('INSERT INTO session_chairs (session_id, user_id) VALUES (?, ?)', [$sessionId, $owner['id']]);
    }
    foreach ([
        [$conference['id'], 'staff', 'revoked'],
        [$conference['id'], 'session_chair', 'issued'],
        [$otherConference, 'staff', 'revoked'],
    ] as $index => [$conferenceId, $type, $status]) {
        $tx->run(
            "INSERT INTO certificates (conference_id, recipient_user_id, recipient_name, certificate_type,
                certificate_number, verification_token, status, revoked_at, revoked_reason)
            VALUES (?, ?, 'Notification Contract Owner', ?, ?, ?, ?,
                IF(? = 'revoked', NOW(3), NULL), IF(? = 'revoked', 'Synthetic revocation', NULL))",
            [$conferenceId, $owner['id'], $type, "CONTRACT-$stamp-$index", bin2hex(random_bytes(16)), $status, $status, $status],
        );
    }
});
echo json_encode(['database'=>'conference_cms_php_test','inserted_notifications'=>3,'conference_scope_fixture'=>'insert-only']), PHP_EOL;
