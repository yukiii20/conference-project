<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,15}$/D', $m) !== 1)) {
    throw new InvalidArgumentException('Provide the paired synthetic contract markers.');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test'
    || !in_array($env['DB_HOST'] ?? null, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
}
$actor = $db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' AND status='active' LIMIT 1");
$staff = $db->first("SELECT id,full_name FROM users WHERE email='e2e-staff@example.com' AND status='active' LIMIT 1");
$chair = $db->first("SELECT id,full_name FROM users WHERE email='e2e-chair@example.com' AND status='active' LIMIT 1");
if ($actor === null || $staff === null || $chair === null) throw new RuntimeException('Required synthetic convenor, staff and chair accounts are unavailable.');
Db::tx(null, static function (Connection $conn) use ($markers, $actor, $staff, $chair): void {
    foreach ($markers as $marker) {
        $slug = 'notif-' . $marker . '-open';
        $conference = $conn->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL', [$slug]);
        if ($conference === null) throw new RuntimeException("Synthetic conference {$slug} is missing.");
        $conferenceId = (string) $conference['id'];
        if ($conn->first("SELECT id FROM certificate_templates WHERE conference_id=? LIMIT 1", [$conferenceId]) !== null) throw new RuntimeException("Certificate fixtures already exist for {$marker}; choose a fresh marker.");
        foreach ([$staff, $chair] as $person) {
            $conn->run("INSERT INTO conference_members(conference_id,user_id,role_code,status,added_by) VALUES(?,?,'staff','active',?)", [$conferenceId,$person['id'],$actor['id']]);
        }
        $conn->run("INSERT INTO certificates(conference_id,recipient_user_id,recipient_name,certificate_type,certificate_number,verification_token,issued_by,status) VALUES(?,?,?,'staff',?,?,?,'issued')", [
            $conferenceId,$staff['id'],$staff['full_name'],'SYNTHETIC-'.strtoupper($marker),bin2hex(random_bytes(16)),$actor['id'],
        ]);
    }
});
Db::closeAll();
echo "Seeded two marker-owned synthetic staff recipients and one issued certificate in each paired conference.\n";
