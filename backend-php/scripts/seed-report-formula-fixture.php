<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost','127.0.0.1'], true)) {
    throw new RuntimeException('Refusing report fixture outside the isolated PHP test database.');
}
$db = Db::pool();
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test') {
    throw new RuntimeException('Connected database identity mismatch.');
}
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if (count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Restricted test database grants do not match.');
}
$conference = $db->first("SELECT id FROM conferences WHERE slug='e2e-conf' LIMIT 1");
if ($conference === null) throw new RuntimeException('The synthetic e2e-conf fixture is required.');
$email = 'reports-formula-fixture@example.invalid';
$name = '=HYPERLINK("https://example.invalid","Formula safety report fixture")';
$existing = $db->first('SELECT id,full_name FROM users WHERE email=? LIMIT 1', [$email]);
if ($existing !== null && $existing['full_name'] !== $name) throw new RuntimeException('Existing synthetic report fixture differs.');

Db::tx(null, static function (Connection $conn) use ($conference, $email, $name, $existing): void {
    if ($existing === null) $conn->run('INSERT INTO users (email,full_name) VALUES (?,?)', [$email,$name]);
    $user = $conn->first('SELECT id FROM users WHERE email=? LIMIT 1', [$email]);
    $member = $conn->first('SELECT id FROM conference_members WHERE conference_id=? AND user_id=? AND role_code=? LIMIT 1', [$conference['id'],$user['id'],'reviewer']);
    if ($member === null) $conn->run("INSERT INTO conference_members (conference_id,user_id,role_code,status) VALUES (?,?,?,'active')", [$conference['id'],$user['id'],'reviewer']);
});

echo "Prepared the idempotent synthetic report formula-safety member in conference_cms_php_test.\n";
