<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;
use App\Modules\Schedule\ProgrammePdf;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = $argv[1] ?? '';
if (preg_match('/^zp[a-z0-9]{4,15}$/D', $run) !== 1) {
    throw new InvalidArgumentException('Expected a PHP PDF contract run marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing PDF verification outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['pdf-' . $run]);
if ($conference === null) {
    throw new RuntimeException('The fresh PHP PDF contract fixture is required.');
}
try {
    $pdf = ProgrammePdf::generate((string) $conference['id']);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . ': ' . $error->getMessage() . "\n");
    exit(1);
}
if (!str_starts_with($pdf, '%PDF-')) {
    throw new RuntimeException('Programme exporter did not return a PDF document.');
}
echo 'Programme PDF service returned ' . strlen($pdf) . " bytes.\n";
