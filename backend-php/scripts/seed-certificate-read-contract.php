<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,24}$/D', $m) !== 1)) {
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
$staff = $db->first("SELECT id,full_name FROM users WHERE email='e2e-staff@example.com' AND status='active' LIMIT 1");
$actor = $db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' AND status='active' LIMIT 1");
if ($staff === null || $actor === null) throw new RuntimeException('Required synthetic test users are unavailable.');
Db::tx(null, static function (Connection $conn) use ($markers, $staff, $actor): void {
    foreach ($markers as $marker) {
        $slug = 'notif-' . $marker . '-open';
        $conference = $conn->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL', [$slug]);
        if ($conference === null) throw new RuntimeException("Synthetic conference {$slug} is missing.");
        $cid = (string) $conference['id'];
        $number = 'SYNTHETIC-READ-' . strtoupper($marker);
        $existing = $conn->first('SELECT id,recipient_user_id,status FROM certificates WHERE conference_id=? AND certificate_number=? LIMIT 1', [$cid, $number]);
        if ($existing !== null && ((string) $existing['recipient_user_id'] !== (string) $staff['id'] || $existing['status'] !== 'issued')) {
            throw new RuntimeException("Existing certificate for {$marker} is not the expected marker-owned synthetic record.");
        }
        $member = $conn->first('SELECT user_id FROM conference_members WHERE conference_id=? AND user_id=? LIMIT 1', [$cid, $staff['id']]);
        if ($member === null) $conn->run("INSERT INTO conference_members (conference_id,user_id,role_code,status,added_by) VALUES (?,?,'staff','active',?)", [$cid,$staff['id'],$actor['id']]);
        if ($existing !== null) continue;
        $token = $marker . str_repeat('x', 32 - strlen($marker));
        $conn->run("INSERT INTO certificates(conference_id,recipient_user_id,recipient_name,certificate_type,certificate_number,verification_token,issued_by,status) VALUES(?,?,?,'staff',?,?,?,'issued')", [
            $cid, $staff['id'], $staff['full_name'], $number, $token, $actor['id'],
        ]);
    }
});
Db::closeAll();
echo "Seeded marker-owned synthetic issued certificate rows in the paired PHP test conferences.\n";
