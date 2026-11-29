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
$convenor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
foreach(['zn'.$stamp.'0','zp'.$stamp.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $user=$db->first('SELECT id,email FROM users WHERE email=?',['contract-attendee-pending-'.$run.'@example.com']);
    if(!$conference||!$user||!$convenor)throw new RuntimeException("Synthetic fixture missing for {$run}.");
    $registration=$db->first('SELECT id,status,confirmed_at FROM registrations WHERE conference_id=? AND user_id=?',[$conference['id'],$user['id']]);
    if(!$registration||$registration['status']!=='confirmed'||$registration['confirmed_at']===null)throw new RuntimeException("Bulk-confirm status differs for {$run}.");
    $audit=$db->query("SELECT actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='registrations' AND entity_id=? AND action='registration.confirm'",[$conference['id'],$registration['id']]);
    if(count($audit)!==1||(string)$audit[0]['actor_user_id']!==(string)$convenor['id'])throw new RuntimeException("Bulk-confirm audit differs for {$run}.");
    $email=$db->query("SELECT recipient_email,status FROM email_logs WHERE conference_id=? AND user_id=? AND entity_id=? AND template_key='registration_confirmed'",[$conference['id'],$user['id'],$registration['id']]);
    if(count($email)!==1||$email[0]['recipient_email']!==$user['email']||$email[0]['status']!=='queued')throw new RuntimeException("Bulk-confirm queued email differs for {$run}.");
    $notice=$db->query("SELECT title FROM notifications WHERE conference_id=? AND user_id=? AND type='payment' AND title='Your registration is confirmed'",[$conference['id'],$user['id']]);
    if(count($notice)!==1)throw new RuntimeException("Bulk-confirm notification differs for {$run}.");
}
Db::closeAll();
echo "Bulk-confirm effects, actor audits, notifications and local queued email match on paired synthetic fixtures.\n";
