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
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
$db=Db::pool();$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db FROM DUAL')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated database identity or restricted grant check failed.');
$actor=$db->first("SELECT id FROM users WHERE email='e2e-convenor@example.com' LIMIT 1");
if(!$actor)throw new RuntimeException('Expected synthetic convenor fixture is missing.');
foreach(['zn'.$marker.'0','zp'.$marker.'0'] as $run){
    $conference=$db->first('SELECT id FROM conferences WHERE slug=? LIMIT 1',['notif-'.$run.'-open']);
    $author=$db->first('SELECT id FROM users WHERE email=? LIMIT 1',['contract-author-'.$run.'@example.com']);
    if(!$conference||!$author)throw new RuntimeException('The uniquely marked synthetic fixture is incomplete.');
    $category=$db->first('SELECT id,code,name,description,is_active,display_order FROM registration_categories WHERE conference_id=? AND code=? LIMIT 1',[$conference['id'],'ticket_'.$run]);
    if(!$category||$category['name']!=='Updated Ticket Category'||$category['description']!=='Updated description'||!(bool)$category['is_active']||(int)$category['display_order']!==9)throw new RuntimeException("Category state differs for {$run}.");
    $registration=$db->first('SELECT id,status,category_id FROM registrations WHERE conference_id=? AND user_id=? ORDER BY registered_at DESC LIMIT 1',[$conference['id'],$author['id']]);
    if(!$registration||$registration['status']!=='confirmed'||(string)$registration['category_id']!==(string)$category['id'])throw new RuntimeException("Synthetic registration state differs for {$run}.");
    $attendance=$db->first('SELECT method,attendance_date,checked_in_by FROM conference_attendance WHERE conference_id=? AND registration_id=?',[$conference['id'],$registration['id']]);
    if(!$attendance||$attendance['method']!=='manual'||(string)$attendance['attendance_date']!=='2030-02-03'||(string)$attendance['checked_in_by']!==(string)$actor['id'])throw new RuntimeException("Manual check-in effects differ for {$run}.");
    $categoryAudit=$db->query("SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='registration_categories' AND entity_id=? ORDER BY occurred_at,id",[$conference['id'],$category['id']]);
    $checkinAudit=$db->query("SELECT action,actor_user_id,new_values FROM audit_logs WHERE conference_id=? AND entity_type='conference_attendance' AND entity_id=? ORDER BY occurred_at,id",[$conference['id'],$registration['id']]);
    if(array_column($categoryAudit,'action')!==['registration_category.create','registration_category.update']||count($checkinAudit)!==1||$checkinAudit[0]['action']!=='attendance.check_in')throw new RuntimeException("Synthetic category/check-in audit history differs for {$run}.");
    foreach([...$categoryAudit,...$checkinAudit] as $row)if((string)$row['actor_user_id']!==(string)$actor['id'])throw new RuntimeException("Category/check-in audit actor differs for {$run}.");
}
Db::closeAll();
echo "Category updates, confirmed registration, one manual check-in and actor-attributed audit effects match both isolated synthetic fixtures.\n";
