<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = $argv[1] ?? '';
if (preg_match('/^[a-z0-9]{3,9}$/i', $marker) !== 1) throw new InvalidArgumentException('Provide the exact synthetic fixture marker.');
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test' || !in_array($env['DB_HOST'] ?? null, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing to update fixtures outside the restricted loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('The connected database is not the approved isolated test database.');
}
foreach (['zn', 'zp'] as $backend) {
    $run = $backend . $marker . '0';
    $row = $db->first(
        "SELECT s.id, s.status FROM conference_sessions s JOIN conferences c ON c.id = s.conference_id WHERE c.slug = ? AND s.title = ? LIMIT 1",
        ['qa-' . $run, 'Synthetic Q&A Live ' . $run],
    );
    if ($row === null || $row['status'] !== 'ongoing') throw new RuntimeException('Expected uniquely marked ongoing fixture session was not found; no update performed.');
    $db->run("UPDATE conference_sessions SET status = 'published' WHERE id = ? AND status = 'ongoing'", [$row['id']]);
}
Db::closeAll();
echo "Published only the two uniquely marked synthetic Q&A fixture sessions.\n";
