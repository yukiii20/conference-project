<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers)!==2||array_filter($markers,static fn($marker)=>preg_match('/^z[np][a-z0-9]{4,24}$/D',$marker)!==1)) throw new InvalidArgumentException('Provide the paired synthetic contract markers.');
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test' || !in_array($env['DB_HOST'] ?? null,['localhost','127.0.0.1'],true)) throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
$db=Db::pool();
$identity=$db->first('SELECT DATABASE() AS db,CURRENT_USER() AS principal');
if(($identity['db']??null)!=='conference_cms_php_test'||!str_starts_with((string)($identity['principal']??''),'cms_php_test@'))throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
$admin=$db->first("SELECT id FROM users WHERE email='e2e-admin@example.com' AND status='active' LIMIT 1");
if($admin===null)throw new RuntimeException('Synthetic admin fixture is missing.');
foreach($markers as $marker){
    $conference=$db->first('SELECT id,slug FROM conferences WHERE slug=? AND deleted_at IS NULL LIMIT 1',['notif-'.$marker.'-open']);
    if($conference===null)throw new RuntimeException("Synthetic conference missing for {$marker}.");
    $audit=$db->first("SELECT COUNT(*) AS n,MIN(actor_user_id) AS actor,MIN(entity_id) AS entity FROM audit_logs WHERE conference_id=? AND action='conference.view_as_admin' AND entity_type='conferences'",[(string)$conference['id']]);
    if((int)($audit['n']??0)!==1||(string)($audit['actor']??'')!==(string)$admin['id']||(string)($audit['entity']??'')!==(string)$conference['id'])throw new RuntimeException("Expected exactly one admin-attributed view-as audit for {$marker}.");
}
Db::closeAll();
echo "Synthetic view-as audit actor and conference scope verified.\n";
