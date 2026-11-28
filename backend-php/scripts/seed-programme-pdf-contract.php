<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = $argv[1] ?? '';
if (preg_match('/^z[np][a-z0-9]{4,15}$/D', $run) !== 1) {
    throw new InvalidArgumentException('Expected a fresh PDF contract run marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing PDF fixture setup outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}
$actor = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($actor === null) {
    throw new RuntimeException('The existing synthetic convenor fixture is required.');
}

Db::tx(null, static function (Connection $conn) use ($run, $actor): void {
    $slug = 'pdf-' . $run;
    $conn->run(
        "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
         VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 4 DAY), 'published', 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
        [$slug, strtoupper($run), 'Unicode नमस्ते programme fixture', $actor['id']],
    );
    $conference = $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug]);
    $conferenceId = (string) $conference['id'];
    $conn->run('INSERT INTO rooms (conference_id, name, room_number) VALUES (?, ?, ?)', [$conferenceId, 'PDF Hall', 'P1']);
    $room = $conn->first('SELECT id FROM rooms WHERE conference_id = ? AND name = ?', [$conferenceId, 'PDF Hall']);
    $start = new DateTimeImmutable('2030-01-01 08:00:00', new DateTimeZone('UTC'));
    for ($i = 0; $i < 120; $i++) {
        $starts = $start->modify('+' . ($i * 15) . ' minutes');
        $ends = $starts->modify('+10 minutes');
        $title = $i === 0
            ? 'Unicode नमस्ते schedule item with an intentionally long title for line wrapping parity checks'
            : 'Synthetic programme session ' . $i;
        $conn->run(
            "INSERT INTO conference_sessions (conference_id, room_id, track_id, slot_id, title, session_type, description,
             starts_at, ends_at, status, delivery_mode, online_url, online_instructions)
             VALUES (?, ?, NULL, NULL, ?, 'paper', NULL, ?, ?, 'published', 'in_person', NULL, NULL)",
            [$conferenceId, $room['id'], $title, $starts, $ends],
        );
    }
});

echo "Inserted 120 isolated synthetic programme sessions for PDF pagination verification.\n";
