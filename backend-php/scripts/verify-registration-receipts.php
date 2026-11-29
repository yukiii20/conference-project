<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$stamp=$argv[1]??'';
if(preg_match('/^[a-z0-9]{4,12}$/i',$stamp)!==1)throw new InvalidArgumentException('Provide the exact fresh contract stamp.');
$env=Env::all();
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
$db=Db::pool();$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated database target/grant check failed.');
foreach(['zn'.$stamp.'0','zp'.$stamp.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $user=$db->first('SELECT id FROM users WHERE email=?',['contract-attendee-pending-'.$run.'@example.com']);
    if(!$conference||!$user)throw new RuntimeException("Synthetic fixture missing for {$run}.");
    $registration=$db->first('SELECT id,status,receipt_path,receipt_original_name,receipt_mime_type,receipt_amount,receipt_paid_on,receipt_reference,rejected_at FROM registrations WHERE conference_id=? AND user_id=? LIMIT 1',[$conference['id'],$user['id']]);
    if(!$registration||$registration['status']!=='pending'||!$registration['receipt_path']||$registration['receipt_original_name']!=='receipt.png'||$registration['receipt_mime_type']!=='image/png'||$registration['receipt_amount']!=='12.50'||$registration['receipt_paid_on']!=='2026-11-10'||$registration['receipt_reference']!=='TXN-'.$run||$registration['rejected_at']!==null)throw new RuntimeException("Receipt metadata differs for {$run}.");
    if(str_contains($registration['receipt_path'],'..')||str_starts_with($registration['receipt_path'],'/')||str_contains($registration['receipt_path'],'\\'))throw new RuntimeException("Stored receipt key is unsafe for {$run}.");
    $audits=$db->query("SELECT actor_user_id,action,new_values FROM audit_logs WHERE conference_id=? AND entity_type='registrations' AND entity_id=? AND action='registration.receipt_upload'",[$conference['id'],$registration['id']]);
    if(count($audits)!==1||(string)$audits[0]['actor_user_id']!==(string)$user['id'])throw new RuntimeException("Receipt audit attribution differs for {$run}.");
    $values=$audits[0]['new_values'];
    if(!is_object($values)||($values->paid_on??null)!=='2026-11-10'||($values->reference??null)!=='TXN-'.$run||($values->mime_type??null)!=='image/png')throw new RuntimeException("Receipt audit values differ for {$run}.");
}
Db::closeAll();
echo "Paired synthetic receipt metadata, safe private storage keys, actor audits and pending state match in conference_cms_php_test; private retrieval bytes are compared by the contract scenario.\n";
