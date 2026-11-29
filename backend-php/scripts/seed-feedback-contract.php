<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker=$argv[1]??'';
if(preg_match('/^[a-z0-9]{5,12}$/i',$marker)!==1)throw new InvalidArgumentException('Provide a fresh synthetic fixture marker.');
$env=Env::all();
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing feedback fixture setup outside the isolated loopback PHP test database.');
$db=Db::pool();$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated test database identity or restricted grant check failed.');
$users=[];foreach(['convenor'=>'e2e-convenor@example.com','chair'=>'e2e-chair@example.com','invitee'=>'e2e-staff@example.com','author'=>'e2e-author@example.com'] as $role=>$email){$row=$db->first('SELECT id FROM users WHERE email=? AND status=\'active\' LIMIT 1',[$email]);if(!$row)throw new RuntimeException('Required existing synthetic account is unavailable.');$users[$role]=$row['id'];}
Db::tx(null,static function(Connection $c)use($marker,$users):void{
    $firstYear=null;
    for($year=2050;$year<=2090;$year++){
        $free=true;
        foreach(["$year-01-01 10:00:00.000","$year-01-02 10:00:00.000"] as $start){
            $end=(new DateTimeImmutable($start))->modify('+1 hour')->format('Y-m-d H:i:s.v');
            $busy=$c->first("SELECT 1 FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id WHERE sc.user_id IN (?,?) AND s.status<>'cancelled' AND s.starts_at<? AND s.ends_at>? LIMIT 1",[$users['chair'],$users['invitee'],$end,$start]);
            if($busy){$free=false;break;}
        }
        if($free){$firstYear=$year;break;}
    }
    if($firstYear===null)throw new RuntimeException('Could not find a non-overlapping synthetic chair fixture window.');
    foreach(['zn','zp'] as $backend){$slug="feedback-$backend$marker";if($c->first('SELECT id FROM conferences WHERE slug=?',[$slug]))throw new RuntimeException('Fixture marker already exists; choose a fresh marker.');
        $c->run("INSERT INTO conferences (slug,code,name,start_date,end_date,status,country,timezone,social_links,created_by) VALUES (?,?,? ,DATE_SUB(CURDATE(),INTERVAL 2 DAY),DATE_SUB(CURDATE(),INTERVAL 1 DAY),'published','NP','Asia/Kathmandu',JSON_OBJECT(),?)",[$slug,strtoupper('F'.$backend.$marker),'Synthetic Feedback '.$marker,$users['convenor']]);
        $conf=$c->first('SELECT id FROM conferences WHERE slug=?',[$slug]);$cid=$conf['id'];
        foreach([['convenor','convenor'],['chair','session_chair'],['invitee','session_chair'],['author','author']] as [$key,$role])$c->run('INSERT INTO conference_members (conference_id,user_id,role_code,status,added_by) VALUES (?,?,?,\'active\',?)',[$cid,$users[$key],$role,$users['convenor']]);
        $c->run('INSERT INTO rooms (conference_id,name,capacity,equipment,status) VALUES (?, ?, 40, JSON_ARRAY(), \'active\')',[$cid,'Feedback Hall '.$marker]);$room=$c->first('SELECT id FROM rooms WHERE conference_id=? AND name=?',[$cid,'Feedback Hall '.$marker]);
        // The trigger enforces chair overlap across conferences. Use a window
        // checked above against both synthetic session-chair accounts.
        $starts=sprintf('%04d-01-%02d 10:00:00.000',$firstYear,$backend==='zn'?1:2);
        $c->run("INSERT INTO conference_sessions (conference_id,room_id,title,session_type,starts_at,ends_at,status,delivery_mode) VALUES (?,?,?,'paper',?,DATE_ADD(?,INTERVAL 1 HOUR),'published','in_person')",[$cid,$room['id'],'Feedback Session '.$marker,$starts,$starts]);$session=$c->first('SELECT id FROM conference_sessions WHERE conference_id=? AND title=?',[$cid,'Feedback Session '.$marker]);
        foreach(['chair','invitee'] as $key)$c->run("INSERT INTO session_chairs (session_id,user_id,chair_role) VALUES (?,?,'chair')",[$session['id'],$users[$key]]);
    }
});
echo "Seeded isolated synthetic feedback conferences and eligibility fixtures in conference_cms_php_test.\n";
