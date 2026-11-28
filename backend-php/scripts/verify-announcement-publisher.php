<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;
use App\Modules\Announcements\AnnouncementService;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = $argv[1] ?? '';
if (preg_match('/^zp[a-z0-9]{4,15}$/D', $run) !== 1) throw new InvalidArgumentException('Expected the PHP side of a fresh contract marker.');
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true) || $env['EMAIL_MODE'] !== 'console') {
    throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database and console email mode.');
}
$db = Db::pool();
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test') throw new RuntimeException('Database identity mismatch.');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) throw new RuntimeException('Restricted grant check failed.');
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['notif-' . $run . '-open']);
$title = 'Scheduled announcement job ' . $run;
$row = $conference ? $db->first('SELECT id,status FROM announcements WHERE conference_id=? AND title=?', [$conference['id'], $title]) : null;
if ($row === null || $row['status'] !== 'scheduled') throw new RuntimeException('Expected the synthetic due announcement.');
$due = (int) ($db->first("SELECT COUNT(*) AS n FROM announcements WHERE status='scheduled' AND publish_at<=NOW(3)")['n'] ?? 0);
if ($due !== 1) throw new RuntimeException('Refusing to run while any unrelated due announcement exists.');
$count = AnnouncementService::publishDue();
if ($count !== 1) throw new RuntimeException('Publisher did not claim exactly one due row.');
$after = $db->first('SELECT status FROM announcements WHERE id=?', [$row['id']]);
$effects = [
    'audit' => (int) $db->first("SELECT COUNT(*) AS n FROM audit_logs WHERE entity_id=? AND action='announcement.publish_scheduled'", [$row['id']])['n'],
    'notifications' => (int) $db->first("SELECT COUNT(*) AS n FROM notifications WHERE entity_id=? AND type='announcement'", [$row['id']])['n'],
    'emails' => (int) $db->first("SELECT COUNT(*) AS n FROM email_logs WHERE entity_id=? AND template_key='announcement'", [$row['id']])['n'],
];
if ($after['status'] !== 'published' || $effects !== ['audit' => 1, 'notifications' => 1, 'emails' => 1]) {
    throw new RuntimeException('Scheduled publication state, audit, notification or queued email effects did not match.');
}
if (AnnouncementService::publishDue() !== 0) throw new RuntimeException('Repeated publisher invocation found a duplicate due row.');
echo "PHP scheduled publisher passed: one due row, publication/audit/notification/email effects and idempotent repeat.\n";
