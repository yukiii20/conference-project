<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;
use App\Db\Connection;
use App\Modules\Auth\AuthService;

require dirname(__DIR__).'/vendor/autoload.php';
$app=require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(Env::get('DB_NAME')!=='conference_cms_php_test'||Env::get('DB_USER')!=='cms_php_test')throw new RuntimeException('Refusing fixture setup outside the restricted PHP test database.');
if(Env::get('EMAIL_MODE')!=='console')throw new RuntimeException('Browser fixture requires console email mode.');
$identity=Db::query('SELECT DATABASE() AS db,CURRENT_USER() AS principal')[0]??[];
if(($identity['db']??null)!=='conference_cms_php_test'||!str_starts_with((string)($identity['principal']??''),'cms_php_test@'))throw new RuntimeException('Connected database identity did not match the restricted PHP test principal.');
$password='Str0ng!Pass1';$hash=AuthService::hashPassword($password);
Db::tx(null,static function(Connection $conn)use($hash):void{
    $conference=$conn->first('SELECT id FROM conferences WHERE slug=? AND deleted_at IS NULL LIMIT 1',['e2e-conf']);
    $convenor=$conn->first('SELECT id FROM users WHERE email=? LIMIT 1',['e2e-convenor@example.com']);
    if(!$conference||!$convenor)throw new RuntimeException('Existing synthetic E2E conference and convenor are required.');
    $author=$conn->first('SELECT id FROM users WHERE email=? LIMIT 1',['e2e-author@example.com']);
    if(!$author){$conn->run('INSERT INTO users (email,password_hash,full_name,phone) VALUES (?,?,?,?)',['e2e-author@example.com',$hash,'E2E Author','+9779833333333']);$author=$conn->first('SELECT id FROM users WHERE email=? LIMIT 1',['e2e-author@example.com']);}
    else $conn->run("UPDATE users SET password_hash=?,full_name='E2E Author',status='active',failed_login_count=0,locked_until=NULL WHERE id=?",[$hash,$author['id']]);
    $member=$conn->first('SELECT id,status FROM conference_members WHERE conference_id=? AND user_id=? AND role_code=\'author\' LIMIT 1',[$conference['id'],$author['id']]);
    if(!$member)$conn->run("INSERT INTO conference_members (conference_id,user_id,role_code) VALUES (?,?,'author')",[$conference['id'],$author['id']]);
    elseif($member['status']!=='active')$conn->run("UPDATE conference_members SET status='active' WHERE id=?",[$member['id']]);
    $request=$conn->first("SELECT id,status FROM role_requests WHERE conference_id=? AND user_id=? AND role_code='author' ORDER BY created_at DESC LIMIT 1",[$conference['id'],$author['id']]);
    if(!$request)$conn->run("INSERT INTO role_requests (user_id,conference_id,role_code,status,reviewed_by,reviewed_at) VALUES (?,?,'author','approved',?,NOW(3))",[$author['id'],$conference['id'],$convenor['id']]);
    elseif($request['status']!=='approved')$conn->run("UPDATE role_requests SET status='approved',reviewed_by=?,reviewed_at=NOW(3) WHERE id=?",[$convenor['id'],$request['id']]);

    $chair=$conn->first('SELECT id FROM users WHERE email=? LIMIT 1',['e2e-chair@example.com']);
    if(!$chair){$conn->run('INSERT INTO users (email,password_hash,full_name,phone) VALUES (?,?,?,?)',['e2e-chair@example.com',$hash,'E2E Chair','+9779844444444']);$chair=$conn->first('SELECT id FROM users WHERE email=? LIMIT 1',['e2e-chair@example.com']);}
    else $conn->run("UPDATE users SET password_hash=?,full_name='E2E Chair',status='active',failed_login_count=0,locked_until=NULL WHERE id=?",[$hash,$chair['id']]);
    $chairMember=$conn->first("SELECT id,status FROM conference_members WHERE conference_id=? AND user_id=? AND role_code='session_chair' LIMIT 1",[$conference['id'],$chair['id']]);
    if(!$chairMember)$conn->run("INSERT INTO conference_members (conference_id,user_id,role_code) VALUES (?,?,'session_chair')",[$conference['id'],$chair['id']]);
    elseif($chairMember['status']!=='active')$conn->run("UPDATE conference_members SET status='active' WHERE id=?",[$chairMember['id']]);
    $chairRequest=$conn->first("SELECT id,status FROM role_requests WHERE conference_id=? AND user_id=? AND role_code='session_chair' ORDER BY created_at DESC LIMIT 1",[$conference['id'],$chair['id']]);
    if(!$chairRequest)$conn->run("INSERT INTO role_requests (user_id,conference_id,role_code,status,reviewed_by,reviewed_at) VALUES (?,?,'session_chair','approved',?,NOW(3))",[$chair['id'],$conference['id'],$convenor['id']]);
    elseif($chairRequest['status']!=='approved')$conn->run("UPDATE role_requests SET status='approved',reviewed_by=?,reviewed_at=NOW(3) WHERE id=?",[$convenor['id'],$chairRequest['id']]);

    $track=$conn->first('SELECT id FROM conference_tracks WHERE conference_id=? AND name=? LIMIT 1',[$conference['id'],'E2E Track']);
    if(!$track){$conn->run("INSERT INTO conference_tracks (conference_id,name,is_active) VALUES (?,'E2E Track',TRUE)",[$conference['id']]);$track=$conn->first('SELECT id FROM conference_tracks WHERE conference_id=? AND name=? LIMIT 1',[$conference['id'],'E2E Track']);}
    $submission=$conn->first('SELECT id FROM submissions WHERE conference_id=? AND title=? AND deleted_at IS NULL ORDER BY created_at DESC LIMIT 1',[$conference['id'],'E2E Accepted Paper']);
    if(!$submission){$conn->run("INSERT INTO submissions (conference_id,track_id,title,abstract,status,created_by) VALUES (?,?,?,'An abstract for the programme E2E fixture.','accepted',?)",[$conference['id'],$track['id'],'E2E Accepted Paper',$author['id']]);$submission=$conn->first('SELECT id FROM submissions WHERE conference_id=? AND title=? ORDER BY created_at DESC LIMIT 1',[$conference['id'],'E2E Accepted Paper']);}
    if(!$conn->first('SELECT id FROM submission_authors WHERE submission_id=? AND user_id=? LIMIT 1',[$submission['id'],$author['id']]))$conn->run("INSERT INTO submission_authors (submission_id,user_id,author_order,full_name,email,is_corresponding) VALUES (?,?,1,'E2E Author','e2e-author@example.com',TRUE)",[$submission['id'],$author['id']]);
});
Db::closeAll();
echo "PHP test database synthetic E2E author fixture is ready.\n";
