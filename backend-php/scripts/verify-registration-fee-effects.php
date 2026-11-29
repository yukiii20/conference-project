<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker=$argv[1]??'';
if(preg_match('/^[a-z0-9]{4,12}$/i',$marker)!==1)throw new InvalidArgumentException('Provide the exact fresh contract stamp.');
$env=Env::all();
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing fee verification outside the isolated loopback PHP test database.');
$db=Db::pool();$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db, CURRENT_USER() principal')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated database identity or restricted grant check failed.');
$actor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
if(!$actor)throw new RuntimeException('Expected synthetic convenor fixture is missing.');
foreach(['zn'.$marker.'0','zp'.$marker.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=? LIMIT 1',['notif-'.$run.'-open']);
    $author=$db->first('SELECT id FROM users WHERE email=? LIMIT 1',['contract-author-'.$run.'@example.com']);
    if(!$conference||!$author)throw new RuntimeException('The uniquely marked synthetic conference or author is missing.');
    $fees=$db->query('SELECT f.id,f.fee_type,f.amount,f.currency,f.is_active FROM registration_fees f JOIN registration_categories c ON c.id=f.category_id WHERE c.conference_id=? ORDER BY f.fee_type,f.id',[$conference['id']]);
    if(count($fees)!==1||$fees[0]['fee_type']!=='regular'||(string)$fees[0]['amount']!=='101.25'||(bool)$fees[0]['is_active'])throw new RuntimeException("Retained/disabled price state differs for {$run}.");
    $registration=$db->first('SELECT fee_id,status,amount_due,currency FROM registrations WHERE conference_id=? AND user_id=? ORDER BY registered_at DESC LIMIT 1',[$conference['id'],$author['id']]);
    if(!$registration||(string)$registration['fee_id']!==(string)$fees[0]['id']||$registration['status']!=='pending'||(string)$registration['amount_due']!=='101.25'||$registration['currency']!=='NPR')throw new RuntimeException("Registration-to-price effect differs for {$run}.");
    $audit=$db->query("SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='registration_fees' AND action LIKE 'registration_fee.%' ORDER BY occurred_at,id",[$conference['id']]);
    $expected=['registration_fee.create','registration_fee.update','registration_fee.deactivate','registration_fee.deactivate','registration_fee.create','registration_fee.delete'];
    if(array_column($audit,'action')!==$expected)throw new RuntimeException("Fee audit sequence differs for {$run}.");
    foreach($audit as $row)if((string)$row['actor_user_id']!==(string)$actor['id'])throw new RuntimeException("Fee audit actor differs for {$run}.");
}
Db::closeAll();
echo "Registration fee rows, overlap rollback, registration linkage, deletion/deactivation and actor-attributed audits match both synthetic runs.\n";
