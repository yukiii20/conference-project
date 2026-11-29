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
$db=Db::pool();
if($db->first('SELECT DATABASE() db')['db']!=='conference_cms_php_test')throw new RuntimeException('Wrong selected database.');
$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if(count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Restricted test principal check failed.');
$manager=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
if(!$manager)throw new RuntimeException('Synthetic convenor fixture missing.');
foreach(['zn'.$stamp,'zp'.$stamp] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $author=$db->first('SELECT id,email FROM users WHERE email=?',['contract-author-'.$run.'@example.com']);
    if(!$conference||!$author)throw new RuntimeException("Payment contract fixture {$run} is incomplete.");
    $registration=$db->first('SELECT id,status,amount_due,waiver_reason,waived_by FROM registrations WHERE conference_id=? AND user_id=? ORDER BY registered_at DESC LIMIT 1',[$conference['id'],$author['id']]);
    if(!$registration||$registration['status']!=='confirmed'||(string)$registration['amount_due']!=='0.00'||$registration['waiver_reason']!=='Synthetic sponsored attendance'||(string)$registration['waived_by']!==(string)$manager['id'])throw new RuntimeException("Waived registration state differs for {$run}.");
    $payments=$db->query('SELECT id,amount,currency,method,provider,provider_reference,status,recorded_by FROM payments WHERE conference_id=? AND registration_id=? ORDER BY created_at,id',[$conference['id'],$registration['id']]);
    if(count($payments)!==2||$payments[0]['amount']!=='10.01'||$payments[0]['method']!=='cash'||$payments[0]['provider']!=='manual'||$payments[0]['provider_reference']!=='synthetic receipt'||$payments[0]['status']!=='cancelled'||$payments[1]['amount']!=='14.99'||$payments[1]['method']!=='bank_transfer'||$payments[1]['status']!=='successful')throw new RuntimeException("Payment row state differs for {$run}.");
    foreach($payments as $p)if((string)$p['recorded_by']!==(string)$manager['id']||$p['currency']!=='NPR')throw new RuntimeException("Payment recorder/currency differs for {$run}.");
    $audits=$db->query('SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type IN (\'payments\',\'registrations\') AND ((entity_type=\'payments\' AND entity_id IN (?,?)) OR (entity_type=\'registrations\' AND entity_id=?)) ORDER BY occurred_at,id',[$conference['id'],$payments[0]['id'],$payments[1]['id'],$registration['id']]);
    if(array_column($audits,'action')!==['registration.create','payment.record','payment.record','payment.void','registration.waive'])throw new RuntimeException("Payment/waiver audit sequence differs for {$run}.");
    foreach($audits as $index=>$a){$expectedActor=$index===0?$author['id']:$manager['id'];if((string)$a['actor_user_id']!==(string)$expectedActor)throw new RuntimeException("Payment audit actor differs for {$run}.");}
    $emails=$db->query("SELECT recipient_email,template_key,entity_type,entity_id,status FROM email_logs WHERE conference_id=? AND user_id=? AND template_key='payment_received' ORDER BY id",[$conference['id'],$author['id']]);
    if(count($emails)!==2)throw new RuntimeException("Expected two captured payment emails for {$run}.");
    foreach($emails as $email)if($email['recipient_email']!==$author['email']||$email['entity_type']!=='payments'||$email['status']!=='queued'||!in_array($email['entity_id'],array_column($payments,'id'),true))throw new RuntimeException("Payment email queue effects differ for {$run}.");
    $notices=$db->query("SELECT type,title,body FROM notifications WHERE conference_id=? AND user_id=? AND type='payment' ORDER BY id",[$conference['id'],$author['id']]);
    if(count($notices)!==3||$notices[0]['title']!=='Payment received'||$notices[1]['title']!=='Payment received - your registration is confirmed'||$notices[2]['title']!=='Your registration fee was waived')throw new RuntimeException("Payment notifications differ for {$run}.");
}
Db::closeAll();
echo "Both paired synthetic fixtures match payment amounts/statuses, auto-confirmation, void/waiver state, actor audits, queued console email and notifications.\n";
