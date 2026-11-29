<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,24}$/D', $m) !== 1)) throw new InvalidArgumentException('Provide paired synthetic contract markers.');
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test' || !in_array($env['DB_HOST'] ?? null, ['localhost','127.0.0.1'], true)) throw new RuntimeException('Refusing database verification outside the isolated loopback PHP test database.');
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db,CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) throw new RuntimeException('Database identity is not the approved test principal.');
foreach ($markers as $marker) {
    $conference = $db->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL',['notif-'.$marker.'-open']);
    if ($conference === null) throw new RuntimeException("Synthetic conference missing for {$marker}.");
    $cid=(string)$conference['id'];
    $cert=$db->first('SELECT id,recipient_user_id,status FROM certificates WHERE conference_id=? AND certificate_number=? LIMIT 1',[$cid,'SYNTHETIC-READ-'.strtoupper($marker)]);
    if ($cert===null || $cert['status']!=='issued') throw new RuntimeException("Synthetic issued certificate missing for {$marker}.");
    $deadline=$db->first("SELECT opens_at<=NOW(3) AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' LIMIT 1",[$cid]);
    $email=$db->first("SELECT COUNT(*) AS n,MIN(status) AS status FROM email_logs WHERE conference_id=? AND template_key='certificate_available' AND entity_type='certificates' AND entity_id=?",[$cid,(string)$cert['id']]);
    $notice=$db->first("SELECT COUNT(*) AS n FROM notifications WHERE conference_id=? AND user_id=? AND type='certificate' AND entity_type='certificates' AND entity_id=?",[$cid,(string)$cert['recipient_user_id'],(string)$cert['id']]);
    $audit=$db->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(new_values,'$.count')) AS released FROM audit_logs WHERE conference_id=? AND action='certificates.release_now' AND entity_type='certificates' ORDER BY occurred_at,id",[$cid]);
    $convenor=$db->first("SELECT user_id FROM conference_members WHERE conference_id=? AND role_code='convenor' AND status='active' LIMIT 1",[$cid]);
    if ((int)($deadline['released']??0)!==1 || (int)($email['n']??0)!==1 || ($email['status']??null)!=='queued' || (int)($notice['n']??0)!==1 || count($audit)!==2 || $audit[0]['released']!=='1' || $audit[1]['released']!=='0') throw new RuntimeException("Release notification/deadline effects do not match for {$marker}.");
    $actors=$db->query("SELECT actor_user_id FROM audit_logs WHERE conference_id=? AND action='certificates.release_now' AND entity_type='certificates' ORDER BY occurred_at,id",[$cid]);
    if ((string)($convenor['user_id']??'')!== (string)($actors[0]['actor_user_id']??'') || (string)($actors[0]['actor_user_id']??'')!==(string)($actors[1]['actor_user_id']??'')) throw new RuntimeException("Release audit actor differs for {$marker}.");
}
Db::closeAll();
echo "Paired synthetic certificate release effects and idempotent audit counts match.\n";
