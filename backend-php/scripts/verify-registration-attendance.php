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
foreach(['zn'.$stamp,'zp'.$stamp] as $run){
    $conference=$db->first('SELECT id,timezone FROM conferences WHERE slug=?',['notif-'.$run.'-open']);
    $author=$db->first('SELECT id FROM users WHERE email=?',['contract-author-'.$run.'@example.com']);
    $qrUser=$db->first('SELECT id FROM users WHERE email=?',['contract-attendee-confirmed-'.$run.'@example.com']);
    if(!$conference||!$author||!$qrUser||!$convenor)throw new RuntimeException("Attendance fixture {$run} is incomplete.");
    $registration=$db->first('SELECT id,status,registration_number FROM registrations WHERE conference_id=? AND user_id=? ORDER BY registered_at DESC LIMIT 1',[$conference['id'],$author['id']]);
    $qrRegistration=$db->first('SELECT id,status,qr_token FROM registrations WHERE conference_id=? AND user_id=? LIMIT 1',[$conference['id'],$qrUser['id']]);
    if(!$registration||$registration['status']!=='confirmed'||!$qrRegistration||$qrRegistration['status']!=='confirmed'||$qrRegistration['qr_token']!=='qr-fixture-'.$run.'-confirmed')throw new RuntimeException("Confirmed synthetic registrations missing for {$run}.");
    $today=\App\Support\Timezone::localDateKey($conference['timezone']);
    $attendance=$db->first('SELECT id,attendance_date,method,checked_in_by,checked_out_at FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=?',[$conference['id'],$registration['id'],$today]);
    $qrAttendance=$db->first('SELECT id,attendance_date,method,checked_in_by,checked_out_at FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=?',[$conference['id'],$qrRegistration['id'],$today]);
    if(!$attendance||$attendance['method']!=='manual'||(string)$attendance['checked_in_by']!==(string)$convenor['id']||$attendance['checked_out_at']===null||!$qrAttendance||$qrAttendance['method']!=='qr'||(string)$qrAttendance['checked_in_by']!==(string)$convenor['id']||$qrAttendance['checked_out_at']!==null)throw new RuntimeException("Daily QR/manual attendance and checkout state differs for {$run}.");
    $audits=$db->query('SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND ((entity_type=\'registrations\' AND entity_id=?) OR (entity_type=\'conference_attendance\' AND entity_id IN (?,?,?,?))) ORDER BY occurred_at,id',[$conference['id'],$registration['id'],$registration['id'],$qrRegistration['id'],$attendance['id'],$qrAttendance['id']]);
    if(array_column($audits,'action')!==['registration.create','attendance.check_in','attendance.check_in','attendance.check_out'])throw new RuntimeException("Check-in/checkout audit sequence differs for {$run}.");
    if((string)$audits[0]['actor_user_id']!==(string)$author['id'])throw new RuntimeException("Registration creation actor differs for {$run}.");
    foreach(array_slice($audits,1) as $audit)if((string)$audit['actor_user_id']!==(string)$convenor['id'])throw new RuntimeException("Attendance audit actor differs for {$run}.");
    $counts=$db->first("SELECT (SELECT COUNT(*) FROM registrations WHERE conference_id=? AND status='confirmed') registered,(SELECT COUNT(*) FROM conference_attendance WHERE conference_id=? AND attendance_date=?) checked_in",[$conference['id'],$conference['id'],$today]);
    if((int)$counts['registered']!==2||(int)$counts['checked_in']!==2)throw new RuntimeException("Dashboard count fixture differs for {$run}.");
}
Db::closeAll();
echo "Both isolated paired fixtures match confirmed registration, local-day attendance, checkout state and actor-attributed audit effects.\n";
