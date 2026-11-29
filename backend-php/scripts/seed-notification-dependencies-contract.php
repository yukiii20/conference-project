<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;
use App\Storage\Storage;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$run = $argv[1] ?? '';
$withManager = in_array('--manager', $argv, true);
$withChair = in_array('--chair', $argv, true);
$withPaper = in_array('--paper', $argv, true);
$withAttendee = in_array('--attendee', $argv, true);
$registrationFree = in_array('--registration-free', $argv, true);
$fixtureQrToken = in_array('--fixture-qr-token', $argv, true);
$attendeeLogin = in_array('--attendee-login', $argv, true);
$sessionAttendance = in_array('--session-attendance', $argv, true);
$consentedFiles = in_array('--consented-files', $argv, true);
if (preg_match('/^z[np][a-z0-9]{4,15}$/D', $run) !== 1) {
    throw new InvalidArgumentException('Expected a fresh contract run marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing fixture setup outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}
if ($consentedFiles && (!$withPaper || $env['STORAGE_DRIVER'] !== 'local'
    || realpath(Storage::root()) !== realpath(dirname(__DIR__) . '/storage-files'))) {
    throw new RuntimeException('Consented files require --paper and isolated PHP contract storage.');
}
$convenor = $db->first('SELECT id FROM users WHERE email = ?', ['e2e-convenor@example.com']);
if ($convenor === null) {
    throw new RuntimeException('The existing synthetic convenor fixture is required.');
}

Db::tx(null, static function (Connection $conn) use ($convenor, $run, $withManager, $withChair, $withPaper, $withAttendee, $registrationFree, $fixtureQrToken, $attendeeLogin, $sessionAttendance, $consentedFiles): void {
    $openSlug = "notif-$run-open";
    $draftSlug = "notif-$run-draft";
    if ($conn->first('SELECT id FROM conferences WHERE slug IN (?,?) LIMIT 1', [$openSlug,$draftSlug]) !== null) {
        throw new RuntimeException('Fixture marker already exists; choose a fresh contract run marker.');
    }
    foreach (['open' => 'submission_open', 'draft' => 'draft'] as $suffix => $status) {
        $slug = "notif-$run-$suffix";
        $conn->run(
            "INSERT INTO conferences (slug, code, name, start_date, end_date, status, country, timezone, social_links, created_by)
            VALUES (?, ?, 'Notification Dependency Contract', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 3 DAY),
                ?, 'NP', 'Asia/Kathmandu', JSON_OBJECT(), ?)",
            [$slug, strtoupper($run . $suffix[0]), $status, $convenor['id']],
        );
        if ($suffix === 'open') {
            $id = $conn->first('SELECT id FROM conferences WHERE slug = ?', [$slug])['id'];
            $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'convenor')",
                [$id, $convenor['id']]);
            $conn->run('INSERT INTO conference_settings (conference_id, public_abstracts_enabled) VALUES (?, TRUE)', [$id]);
            if ($sessionAttendance) {
                $conn->run('UPDATE conference_settings SET session_attendance_enabled = TRUE WHERE conference_id = ?', [$id]);
            }
            if ($registrationFree) {
                $conn->run('UPDATE conference_settings SET registration_requires_payment=FALSE WHERE conference_id=?', [$id]);
            }
            if ($withManager) {
                $manager = $conn->first('SELECT id FROM users WHERE email = ?', ['e2e-staff@example.com']);
                if ($manager === null) {
                    throw new RuntimeException('The existing synthetic staff fixture is required.');
                }
                $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'manager')",
                    [$id, $manager['id']]);
            }
            if ($withChair) {
                $chairEmail = 'contract-chair-' . $run . '@example.com';
                $conn->run('INSERT INTO users (email,password_hash,full_name) VALUES (?,?,?)', [$chairEmail,password_hash('Str0ng!Pass1',PASSWORD_BCRYPT,['cost'=>12]), 'E2E Chair']);
                $chair = $conn->first('SELECT id FROM users WHERE email = ?', [$chairEmail]);
                $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'session_chair')",
                    [$id, $chair['id']]);
            }
            if ($withPaper) {
                $trackName = 'Contract Schedule Track ' . $run;
                $conn->run('INSERT INTO conference_tracks (conference_id,name) VALUES (?,?)', [$id,$trackName]);
                $track = $conn->first('SELECT id FROM conference_tracks WHERE conference_id=? AND name=?',[$id,$trackName]);
                $authorEmail='contract-author-'.$run.'@example.com';
                $conn->run('INSERT INTO users (email,password_hash,full_name) VALUES (?,?,?)',[$authorEmail,password_hash('Str0ng!Pass1',PASSWORD_BCRYPT,['cost'=>12]),'Contract Schedule Author']);
                $author=$conn->first('SELECT id FROM users WHERE email=?',[$authorEmail]);
                $conn->run("INSERT INTO conference_members (conference_id,user_id,role_code,status) VALUES (?,?,'author','active')",[$id,$author['id']]);
                $title='Contract Schedule Paper Fixture';
                $conn->run("INSERT INTO submissions (conference_id,track_id,title,abstract,status,created_by) VALUES (?,?,?,'Synthetic schedule paper fixture.',?,?)",
                    [$id,$track['id'],$title,$consentedFiles ? 'final_approved' : 'accepted',$convenor['id']]);
                $submission=$conn->first('SELECT id FROM submissions WHERE conference_id=? AND title=?',[$id,$title]);
                $conn->run('INSERT INTO submission_authors (submission_id,user_id,author_order,full_name,email,is_corresponding) VALUES (?,?,1,?,?,TRUE)',
                    [$submission['id'],$author['id'],'Contract Schedule Author',$authorEmail]);
                if ($consentedFiles) {
                    $paperId = $submission['id'];
                    $conn->run('UPDATE submissions SET audience_slides_allowed = TRUE, audience_paper_allowed = TRUE WHERE id = ?', [$paperId]);
                    foreach ([
                        ['slides', 1, false, 'earlier-slides.pdf'],
                        ['slides', 2, false, 'latest-slides.pdf'],
                        ['full_paper', 1, true, 'full-paper.pdf'],
                        ['camera_ready', 1, true, 'preferred-paper.pdf'],
                    ] as [$kind, $version, $final, $file]) {
                        $key = "submissions/$paperId/$file";
                        $data = "%PDF-1.4\n% synthetic document $file\n%%EOF\n";
                        $conn->run(
                            "INSERT INTO submission_files
                             (submission_id, file_kind, version, storage_path, original_filename, mime_type, size_bytes, is_final, uploaded_by)
                             VALUES (?, ?, ?, ?, ?, 'application/pdf', ?, ?, ?)",
                            [$paperId, $kind, $version, $key, $file, strlen($data), $final, $convenor['id']],
                        );
                        Storage::driver()->put('private', $key, $data, 'application/pdf');
                        $nodePath = dirname(__DIR__) . '/storage-node-contract/private/' . $key;
                        if (!is_dir(dirname($nodePath))) {
                            mkdir(dirname($nodePath), 0777, true);
                        }
                        file_put_contents($nodePath, $data);
                    }
                }
            }
            if ($withAttendee) {
                $categoryCode='contract_'.$run;
                $conn->run('INSERT INTO registration_categories (conference_id,code,name,is_active,display_order) VALUES (?,?,?,TRUE,0)',
                    [$id,$categoryCode,'Contract Attendee']);
                $category=$conn->first('SELECT id FROM registration_categories WHERE conference_id=? AND code=?',[$id,$categoryCode]);
                foreach(['confirmed'=>'confirmed','pending'=>'pending'] as $suffix=>$registrationStatus){
                    $attendeeEmail='contract-attendee-'.$suffix.'-'.$run.'@example.com';
                    if($attendeeLogin)$conn->run('INSERT INTO users (email,password_hash,full_name) VALUES (?,?,?)',[$attendeeEmail,password_hash('Str0ng!Pass1',PASSWORD_BCRYPT,['cost'=>12]),'Contract '.$suffix.' Attendee']);
                    else $conn->run('INSERT INTO users (email,full_name) VALUES (?,?)',[$attendeeEmail,'Contract '.$suffix.' Attendee']);
                    $attendee=$conn->first('SELECT id FROM users WHERE email=?',[$attendeeEmail]);
                    $conn->run("INSERT INTO conference_members (conference_id,user_id,role_code,status) VALUES (?,?,'attendee','active')",[$id,$attendee['id']]);
                    $number='C'.strtoupper(substr($run,0,16)).($suffix==='confirmed'?'C':'P');
                    $qrToken=$fixtureQrToken&&$suffix==='confirmed'?'qr-fixture-'.$run.'-confirmed':bin2hex(random_bytes(24));
                    $conn->run('INSERT INTO registrations (conference_id,user_id,category_id,registration_number,status,amount_due,currency,qr_token,confirmed_at) VALUES (?,?,?,?,?,0,\'NPR\',?,?)',
                        [$id,$attendee['id'],$category['id'],$number,$registrationStatus,$qrToken,$registrationStatus==='confirmed'?new DateTimeImmutable('now',new DateTimeZone('UTC')):null]);
                }
            }
        }
    }
});
echo "Inserted isolated conference dependency fixtures.\n";
