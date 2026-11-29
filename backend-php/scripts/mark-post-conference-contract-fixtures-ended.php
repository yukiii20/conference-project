<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,15}$/D', $m) !== 1)) {
    throw new InvalidArgumentException('Provide the two fresh synthetic contract markers (Node and PHP).');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test'
    || !in_array($env['DB_HOST'] ?? null, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing fixture update outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
}
foreach ($markers as $marker) {
    $slug = 'notif-' . $marker . '-open';
    $row = $db->first('SELECT id, end_date FROM conferences WHERE slug = ? AND deleted_at IS NULL', [$slug]);
    if ($row === null || (string) $row['end_date'] === '') throw new RuntimeException("Fresh synthetic conference {$slug} was not found.");
    $db->run('UPDATE conferences SET start_date = DATE_SUB(CURDATE(), INTERVAL 4 DAY), end_date = DATE_SUB(CURDATE(), INTERVAL 2 DAY) WHERE id = ? AND slug = ?', [$row['id'], $slug]);
    $updated = $db->first('SELECT start_date, end_date FROM conferences WHERE id = ? AND slug = ?', [$row['id'], $slug]);
    if ($updated === null || (string) $updated['start_date'] > (string) $updated['end_date'] || (string) $updated['end_date'] >= gmdate('Y-m-d')) throw new RuntimeException("Synthetic conference {$slug} did not enter the ended state.");
}
Db::closeAll();
echo "Both marker-owned synthetic contract conferences are configured as ended.\n";
