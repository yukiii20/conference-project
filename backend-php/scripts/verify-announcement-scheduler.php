<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;
use Illuminate\Support\Facades\Artisan;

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
$title = 'Scheduled announcement job ' . $run;
$row = $db->first('SELECT id,status FROM announcements WHERE title=?', [$title]);
$due = (int) ($db->first("SELECT COUNT(*) AS n FROM announcements WHERE status='scheduled' AND publish_at<=NOW(3)")['n'] ?? 0);
if ($row === null || $row['status'] !== 'scheduled' || $due !== 1) throw new RuntimeException('Expected one isolated due announcement and no unrelated due work.');
Artisan::call('schedule:run');
$after = $db->first('SELECT status FROM announcements WHERE id=?', [$row['id']]);
$readEffects = static fn (): array => [
    'audit' => (int) Db::pool()->first("SELECT COUNT(*) AS n FROM audit_logs WHERE entity_id=? AND action='announcement.publish_scheduled'", [$row['id']])['n'],
    'notifications' => (int) Db::pool()->first("SELECT COUNT(*) AS n FROM notifications WHERE entity_id=? AND type='announcement'", [$row['id']])['n'],
    'emails' => (int) Db::pool()->first("SELECT COUNT(*) AS n FROM email_logs WHERE entity_id=? AND template_key='announcement'", [$row['id']])['n'],
];
$effects = $readEffects();
if ($after['status'] !== 'published' || $effects !== ['audit' => 1, 'notifications' => 1, 'emails' => 1]) {
    throw new RuntimeException('Laravel scheduler did not publish the fixture exactly once with expected effects.');
}
Artisan::call('schedule:run');
if ($readEffects() !== $effects) throw new RuntimeException('Repeated scheduler run duplicated publication effects.');
echo "Laravel scheduler passed: scheduled publisher discovered, executed once and remained idempotent.\n";
