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
if($env['DB_NAME']!=='conference_cms_php_test'||$env['DB_USER']!=='cms_php_test'||!in_array($env['DB_HOST'],['127.0.0.1','localhost'],true))throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database.');
$db=Db::pool();$grants=$db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if($db->first('SELECT DATABASE() db')['db']!=='conference_cms_php_test'||count($grants)!==2||!str_contains(implode("\n",$grants),'`conference_cms_php_test`.*'))throw new RuntimeException('Isolated test database identity or restricted grant check failed.');
$hash=password_hash('Str0ng!Pass1',PASSWORD_BCRYPT,['cost'=>12]);if($hash===false)throw new RuntimeException('Could not prepare synthetic account credentials.');
Db::tx(null,static function(Connection $c)use($marker,$hash):void{
    foreach(['zn','zp'] as $backend){$slug="badge-$backend$marker";$email="badge-$backend$marker@example.test";$staffEmail="badge-staff-$backend$marker@example.test";$code=strtoupper("B$backend$marker");
        if($c->first('SELECT id FROM conferences WHERE slug=? OR code=? LIMIT 1',[$slug,$code])||$c->first('SELECT id FROM users WHERE email IN (?,?) LIMIT 1',[$email,$staffEmail]))throw new RuntimeException('Fixture marker already exists; choose a fresh marker.');
        $c->run('INSERT INTO users (email,password_hash,full_name) VALUES (?,?,?)',[$email,$hash,'Synthetic Badge Author']);$user=$c->first('SELECT id FROM users WHERE email=?',[$email])['id'];
        $c->run('INSERT INTO users (email,password_hash,full_name) VALUES (?,?,?)',[$staffEmail,$hash,'Synthetic Badge Staff']);$staff=$c->first('SELECT id FROM users WHERE email=?',[$staffEmail])['id'];
        $c->run("INSERT INTO conferences (slug,code,name,start_date,end_date,status,country,timezone,social_links,created_by) VALUES (?,?,?,CURDATE(),DATE_ADD(CURDATE(),INTERVAL 3 DAY),'published','NP','Asia/Kathmandu',JSON_OBJECT(),?)",[$slug,$code,'Synthetic Badge Conference',$user]);$conference=$c->first('SELECT id FROM conferences WHERE slug=?',[$slug])['id'];
        $c->run('INSERT INTO conference_settings (conference_id,registration_requires_payment) VALUES (?,FALSE)',[$conference]);
        $c->run("INSERT INTO conference_deadlines (conference_id,deadline_type,opens_at,closes_at) VALUES (?,'registration',DATE_SUB(NOW(3),INTERVAL 1 HOUR),DATE_ADD(NOW(3),INTERVAL 1 DAY))",[$conference]);
        $c->run("INSERT INTO conference_members (conference_id,user_id,role_code,status,added_by) VALUES (?,?,'author','active',?)",[$conference,$user,$user]);
        $c->run("INSERT INTO conference_members (conference_id,user_id,role_code,status,added_by) VALUES (?,?,'staff','active',?)",[$conference,$staff,$staff]);
    }
});
echo "Seeded isolated synthetic registration and badge fixture pair in conference_cms_php_test.\n";
