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
$convenor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
foreach(['zn'.$stamp.'0','zp'.$stamp.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $author=$db->first('SELECT id,email FROM users WHERE email=?',['contract-author-'.$run.'@example.com']);
    $pendingUser=$db->first('SELECT id,email FROM users WHERE email=?',['contract-attendee-pending-'.$run.'@example.com']);
    $confirmedUser=$db->first('SELECT id,email FROM users WHERE email=?',['contract-attendee-confirmed-'.$run.'@example.com']);
    if(!$conference||!$author||!$pendingUser||!$confirmedUser||!$convenor)throw new RuntimeException("Lifecycle fixture {$run} is incomplete.");
    $self=$db->first('SELECT id,status FROM registrations WHERE conference_id=? AND user_id=? ORDER BY registered_at DESC LIMIT 1',[$conference['id'],$author['id']]);
    $pending=$db->first('SELECT id,status,confirmed_at,rejection_reason FROM registrations WHERE conference_id=? AND user_id=? LIMIT 1',[$conference['id'],$pendingUser['id']]);
    $cancelled=$db->first('SELECT id,status FROM registrations WHERE conference_id=? AND user_id=? LIMIT 1',[$conference['id'],$confirmedUser['id']]);
    if(!$self||$self['status']!=='cancelled'||!$pending||$pending['status']!=='confirmed'||$pending['confirmed_at']===null||$pending['rejection_reason']!==null||!$cancelled||$cancelled['status']!=='cancelled')throw new RuntimeException("Registration lifecycle state differs for {$run}.");
    $audits=$db->query('SELECT action,actor_user_id,entity_id FROM audit_logs WHERE conference_id=? AND entity_type=\'registrations\' AND entity_id IN (?,?,?) ORDER BY occurred_at,id',[$conference['id'],$self['id'],$pending['id'],$cancelled['id']]);
    if(array_column($audits,'action')!==['registration.create','registration.cancel','registration.confirm','registration.admin_cancel'])throw new RuntimeException("Registration lifecycle audit order differs for {$run}.");
    if((string)$audits[0]['actor_user_id']!==(string)$author['id']||(string)$audits[1]['actor_user_id']!==(string)$author['id']||(string)$audits[2]['actor_user_id']!==(string)$convenor['id']||(string)$audits[3]['actor_user_id']!==(string)$convenor['id'])throw new RuntimeException("Registration lifecycle audit actors differ for {$run}.");
    $emails=$db->query("SELECT recipient_email,template_key,entity_type,entity_id,template_data,status FROM email_logs WHERE conference_id=? AND user_id=? AND template_key='registration_confirmed'",[$conference['id'],$pendingUser['id']]);
    if(count($emails)!==1||$emails[0]['recipient_email']!==$pendingUser['email']||$emails[0]['entity_type']!=='registrations'||(string)$emails[0]['entity_id']!==(string)$pending['id']||$emails[0]['status']!=='queued')throw new RuntimeException("Registration-confirmation email queue effects differ for {$run}.");
    $data=$emails[0]['template_data'];
    if(!is_object($data)||($data->registration_number??null)===null||!str_contains((string)($data->ticket_url??''),'/c/notif-'.$run.'-open/ticket')||!str_contains((string)($data->qr_image_url??''),'/ticket-qr.png?expires='))throw new RuntimeException("Confirmation email ticket-link data differs for {$run}.");
    $notice=$db->first("SELECT type,title,body FROM notifications WHERE conference_id=? AND user_id=? AND type='payment' ORDER BY id DESC LIMIT 1",[$conference['id'],$pendingUser['id']]);
    if(!$notice||$notice['title']!=='Your registration is confirmed'||$notice['body']!=='Your registration has been confirmed by the organisers.')throw new RuntimeException("Confirmation notification differs for {$run}.");
    $url=(string)$data->qr_image_url;$parts=parse_url($url);
    if(!$parts||!isset($parts['path'],$parts['query']))throw new RuntimeException("Signed ticket QR URL malformed for {$run}.");
    $base=str_starts_with($run,'zn')?'http://localhost:4100':'http://127.0.0.1:4200';
    $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>10,'ignore_errors'=>true,'header'=>"Origin: http://localhost:5273\r\n"]]);
    $bytes=@file_get_contents($base.$parts['path'].'?'.$parts['query'],false,$ctx);
    $status=preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$statusMatch)===1?(int)$statusMatch[1]:0;
    $image=is_string($bytes)?@getimagesizefromstring($bytes):false;
    if($status!==200||!$image||$image[0]!==320||$image[1]!==320||$image['mime']!=='image/png')throw new RuntimeException("Signed QR image was not served as a 320x320 PNG for {$run} (HTTP {$status}, bytes ".(is_string($bytes)?strlen($bytes):0).').');
}
Db::closeAll();
echo "Both paired fixtures match self/admin cancellation and confirmation state, audits, notification/email effects, and valid signed 320x320 ticket QR image delivery.\n";
