<?php

declare(strict_types=1);

use App\Core\Env;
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
    throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
}
foreach ($markers as $marker) {
    $conference = $db->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL', ['notif-' . $marker . '-open']);
    if ($conference === null) throw new RuntimeException("Synthetic conference for {$marker} is missing.");
    $certificate = $db->first('SELECT id,status,revoked_reason FROM certificates WHERE conference_id=? AND certificate_number=? LIMIT 1', [(string) $conference['id'], 'SYNTHETIC-READ-' . strtoupper($marker)]);
    if ($certificate === null || $certificate['status'] !== 'revoked' || $certificate['revoked_reason'] !== 'Synthetic revoke check') {
        throw new RuntimeException("The marker-owned certificate state differs for {$marker}.");
    }
    $audit = $db->first("SELECT COUNT(*) AS n,MIN(actor_user_id) AS actor,MIN(JSON_UNQUOTE(JSON_EXTRACT(new_values,'$.reason'))) AS reason FROM audit_logs WHERE conference_id=? AND action='certificate.revoke' AND entity_type='certificates' AND entity_id=?", [(string) $conference['id'],(string) $certificate['id']]);
    $convenor = $db->first("SELECT user_id FROM conference_members WHERE conference_id=? AND role_code='convenor' AND status='active' LIMIT 1", [(string) $conference['id']]);
    if ((int) ($audit['n'] ?? 0) !== 1 || (string) ($audit['actor'] ?? '') !== (string) ($convenor['user_id'] ?? '') || ($audit['reason'] ?? null) !== 'Synthetic revoke check') {
        throw new RuntimeException("Expected exactly one convenor-attributed reason audit for {$marker}.");
    }
}
Db::closeAll();
echo "Paired synthetic certificate states and revoke audits match.\n";
