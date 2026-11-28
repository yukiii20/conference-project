<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = $argv[1] ?? '';
if (preg_match('/^z[np][a-z0-9]{4,15}$/D', $run) !== 1) throw new InvalidArgumentException('Expected a fresh contract run marker.');
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true) || $env['EMAIL_MODE'] !== 'console') {
    throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database and console email mode.');
}
$db = Db::pool();
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test') throw new RuntimeException('Database identity mismatch.');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) throw new RuntimeException('Restricted grant check failed.');
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['notif-' . $run . '-open']);
$actor = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($conference === null || $actor === null) throw new RuntimeException('The source-defined synthetic conference and convenor fixtures are required.');
$title = 'Scheduled announcement job ' . $run;
if ($db->first('SELECT id FROM announcements WHERE conference_id = ? AND title = ?', [$conference['id'], $title])) {
    throw new RuntimeException('Fixture already exists; use a fresh marker.');
}
$due = $db->first("SELECT COUNT(*) AS n FROM announcements WHERE status='scheduled' AND publish_at<=NOW(3)");
if ((int) $due['n'] !== 0) throw new RuntimeException('Refusing to run a publisher fixture while other due announcements exist.');
Db::tx(null, static function (App\Db\Connection $conn) use ($conference, $actor, $title): void {
    $conn->run("INSERT INTO announcements (conference_id,title,body,audience,status,publish_at,send_email,created_by)
        VALUES (?,?,?,JSON_ARRAY('authors'),'scheduled','2000-01-01 00:00:00.000',TRUE,?)",
        [$conference['id'], $title, 'Synthetic scheduled publisher verification.', $actor['id']]);
});
echo "Inserted isolated due announcement fixture.\n";
