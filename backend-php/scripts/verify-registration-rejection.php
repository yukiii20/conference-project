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
    $conference=$db->first('SELECT id,slug FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $user=$db->first('SELECT id,email FROM users WHERE email=?',['contract-attendee-pending-'.$run.'@example.com']);
    if(!$conference||!$user||!$convenor)throw new RuntimeException("Synthetic fixture missing for {$run}.");
    $reg=$db->first('SELECT id,status,receipt_path,receipt_original_name,receipt_mime_type,receipt_amount,receipt_reference,rejection_reason,rejected_at,rejected_by FROM registrations WHERE conference_id=? AND user_id=?',[$conference['id'],$user['id']]);
    if(!$reg||$reg['status']!=='pending'||!$reg['receipt_path']||$reg['receipt_original_name']!=='receipt.png'||$reg['receipt_mime_type']!=='image/png'||$reg['receipt_amount']!=='12.50'||$reg['receipt_reference']!=='TXN-'.$run||$reg['rejection_reason']!==null||$reg['rejected_at']!==null||$reg['rejected_by']!==null)throw new RuntimeException("Receipt reupload did not clear rejection state for {$run}.");
    if(str_contains($reg['receipt_path'],'..')||str_starts_with($reg['receipt_path'],'/')||str_contains($reg['receipt_path'],'\\'))throw new RuntimeException("Stored receipt path is unsafe for {$run}.");
    $audits=$db->query("SELECT actor_user_id,action,new_values FROM audit_logs WHERE conference_id=? AND entity_type='registrations' AND entity_id=? AND action IN ('registration.receipt_upload','registration.reject','registration.receipt_reupload') ORDER BY occurred_at,id",[$conference['id'],$reg['id']]);
    if(array_column($audits,'action')!==['registration.receipt_upload','registration.reject','registration.receipt_reupload']||(string)$audits[0]['actor_user_id']!==(string)$user['id']||(string)$audits[1]['actor_user_id']!==(string)$convenor['id']||(string)$audits[2]['actor_user_id']!==(string)$user['id'])throw new RuntimeException("Receipt rejection audit sequence/actors differ for {$run}.");
    $reason=$audits[1]['new_values'];if(!is_object($reason)||($reason->reason??null)!=='Please upload a clearer receipt.')throw new RuntimeException("Sanitized rejection reason audit differs for {$run}.");
    $emails=$db->query("SELECT recipient_email,status,template_data FROM email_logs WHERE conference_id=? AND user_id=? AND entity_id=? AND template_key='registration_rejected'",[$conference['id'],$user['id'],$reg['id']]);
    if(count($emails)!==1||$emails[0]['recipient_email']!==$user['email']||$emails[0]['status']!=='queued'||!is_object($emails[0]['template_data'])||($emails[0]['template_data']->reason??null)!=='Please upload a clearer receipt.')throw new RuntimeException("Receipt rejection email queue differs for {$run}.");
    $notice=$db->query("SELECT title,body,link_path FROM notifications WHERE conference_id=? AND user_id=? AND type='payment'",[$conference['id'],$user['id']]);
    if(count($notice)!==1||$notice[0]['title']!=='Your payment receipt needs attention'||$notice[0]['body']!=='The organisers could not confirm your registration: Please upload a clearer receipt.'||$notice[0]['link_path']!=='/c/'.$conference['slug'].'#registration')throw new RuntimeException("Receipt rejection notification differs for {$run}.");
}
Db::closeAll();
echo "Receipt rejection/reupload state, sanitized reason, audits, queued email and notification match on paired synthetic fixtures.\n";
