<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = $argv[1] ?? '';
$withManager = ($argv[2] ?? '') === '--manager';
if (preg_match('/^z[np][a-z0-9]{4,15}$/D', $run) !== 1) {
    throw new InvalidArgumentException('Expected a fresh contract run marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}
$convenor = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($convenor === null) {
    throw new RuntimeException('The existing synthetic convenor fixture is required.');
}

Db::tx(null, static function (Connection $conn) use ($convenor, $run, $withManager): void {
    foreach (['open' => 'submission_open', 'draft' => 'draft'] as $suffix => $status) {
        $slug = "notif-$run-$suffix";
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
            VALUES (?, ?, 'Notification Dependency Contract', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 3 DAY),
                ?, 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
            [$slug, strtoupper($run . $suffix[0]), $status, $convenor['id']],
        );
        if ($suffix === 'open') {
            $id = $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug])['id'];
            $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'convenor')",
                [$id, $convenor['id']]);
            $conn->run('INSERT INTO conference_settings (conference_id, public_abstracts_enabled) VALUES (?, TRUE)', [$id]);
            if ($withManager) {
                $manager = $conn->first('SELECT id FROM users WHERE email = ?', ['e2e-staff@example.com']);
                if ($manager === null) {
                    throw new RuntimeException('The existing synthetic staff fixture is required.');
                }
                $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'manager')",
                    [$id, $manager['id']]);
            }
        }
    }
});
echo "Inserted isolated conference dependency fixtures.\n";
