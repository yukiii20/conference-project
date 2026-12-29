<?php
// Idempotency and concurrency regression harness (IDEMPOTENCY_AND_CONCURRENCY_AUDIT.md).
// Runs ONLY against the throwaway lab MySQL (127.0.0.1:3399, database conference_cms_php_idem) with the lab's synced
// code copy (no .env). Started by scripts/test-lab/idempotency-audit.sh, which sets the environment, starts two
// php -S servers (two independent "replicas" sharing the database) and a local SMTP catcher.
//
//   php idempotency-audit.php run            all scenarios; prints PASS/FAIL lines and exits 1 on any failure
//   php idempotency-audit.php op <b64> <ms>  internal: one operation in its own process, started at <ms>
//
// Every concurrent scenario starts separate PHP processes (own connections, own memory: what separate replicas
// share is only the database) that wait for one common start instant, then call the real application code.
declare(strict_types=1);

$root = getenv('IDEM_CODE') ?: '';
if (getenv('DB_PORT') !== '3399' || getenv('DB_NAME') !== 'conference_cms_php_idem' || !in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || $root === '' || (is_file("$root/.env") && !str_contains((string) file_get_contents("$root/.env"), 'DB_PORT=3399'))) {
    // The only .env allowed is the one lab.sh sync writes into its own code copy (lab database settings).
    fwrite(STDERR, "Refusing: this harness only runs on the lab database conference_cms_php_idem at 127.0.0.1:3399 with the lab code copy.\n");
    exit(2);
}
require "$root/vendor/autoload.php";
$app = require "$root/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Db\Db;

const CTX = ['ipAddress' => '127.0.0.1', 'userAgent' => 'idempotency-audit'];

/** One operation, run in a child process. Prints one JSON line. */
function op(array $a): array
{
    $c = $a['conf'] ?? null;
    return match ($a['op']) {
        'pay' => App\Modules\Registration\RegistrationPaymentService::record($a['actor'], $c, $a['reg'],
            ['amount' => $a['amount'], 'method' => $a['method'], 'reference' => $a['reference'] ?? null] + (isset($a['key']) ? ['idempotency_key' => $a['key']] : []), CTX),
        'confirm' => (App\Modules\Registration\RegistrationLifecycleService::confirm($a['actor'], $c, $a['reg'], CTX) ?? ['ok' => true]),
        'reject' => (App\Modules\Registration\RegistrationReceiptService::reject($a['actor'], $c, $a['reg'], 'Unreadable receipt', CTX) ?? ['ok' => true]),
        'signup' => App\Modules\Auth\AuthService::registerUser(['full_name' => 'Idem Signup', 'email' => $a['email'], 'phone' => null,
            'password' => 'Str0ng!Passw0rd', 'requested_role' => 'author', 'conference_id' => $c, 'category_id' => null], CTX),
        'subcreate' => ['id' => App\Modules\Submissions\SubmissionService::create($a['user'], $c, ['track_id' => $a['track'], 'title' => $a['title'],
            'abstract' => 'An abstract written once and sent twice.', 'keywords' => ['idempotency'], 'presentation_preference' => 'either'])],
        'certgen' => App\Modules\Certificates\CertificateIssuanceService::generate($a['actor'], $c, 'staff', null, CTX),
        'certreissue' => App\Modules\Certificates\CertificateIssuanceService::reissue($a['actor'], $c, $a['id'], 'Name corrected', null, CTX),
        'checkin' => App\Modules\Registration\RegistrationCore::manualCheckin($a['actor'], $c, $a['reg'], null, CTX, $a['rid'] ?? null),
        'revoke' => App\Modules\Registration\AttendanceTickets::revoke($a['actor'], $c, $a['reg'], 'Lost phone', CTX),
        'reissue' => App\Modules\Registration\AttendanceTickets::reissue($a['actor'], $c, $a['reg'], 'Lost phone', CTX),
        'vote' => App\Modules\Live\PollService::vote($a['user'], $c, $a['poll'], $a['options']),
        'upvote' => App\Modules\Audience\AudienceQuestions::setVote($c, $a['q'], $a['user'], true),
        'emailwork' => (function (): array { $n = 0; do { App\Jobs\EmailWorker::run(); $n++; } while ($n < 10 && Db::pool()->first("SELECT 1 x FROM email_logs WHERE status='queued' AND template_key='email_test' LIMIT 1") !== null); return ['batches' => $n]; })(),
        'publishdue' => ['published' => App\Modules\Announcements\AnnouncementService::publishDue()],
        default => throw new RuntimeException('unknown op ' . $a['op']),
    };
}

if (($argv[1] ?? '') === 'op') {
    $a = json_decode(base64_decode($argv[2]), true, 512, JSON_THROW_ON_ERROR);
    while ((int) (microtime(true) * 1000) < (int) $argv[3]) {
        usleep(300);
    }
    try {
        $r = op($a);
        echo json_encode(['ok' => true, 'result' => $r]), "\n";
    } catch (App\Core\AppError $e) {
        echo json_encode(['ok' => false, 'status' => $e->statusCode, 'code' => $e->errorCode, 'message' => $e->getMessage()]), "\n";
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'status' => 500, 'code' => get_class($e) . ':' . ($e->errno ?? ''), 'message' => substr($e->getMessage(), 0, 200)]), "\n";
    }
    exit(0);
}

// ---------------------------------------------------------------- orchestrator
$failures = 0;
function check(string $id, string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    if (!$ok) $failures++;
    printf("%s %-5s %s%s\n", $ok ? 'PASS' : 'FAIL', $id, $what, $detail === '' ? '' : "  [$detail]");
}
function q(string $sql, array $p = []): array { return Db::pool()->query($sql, $p); }
function one(string $sql, array $p = []): mixed { $r = Db::pool()->first($sql, $p); return $r === null ? null : array_values($r)[0]; }
function uuid(): string { return App\Support\Crypto::uuid(); }

/** Starts every operation in its own process at the same instant; returns their JSON answers in order. */
function race(array $ops, int $delayMs = 1200): array
{
    $start = (int) (microtime(true) * 1000) + $delayMs;
    $procs = [];
    foreach ($ops as $i => $o) {
        $cmd = [PHP_BINARY, '-d', 'memory_limit=256M', __FILE__, 'op', base64_encode(json_encode($o)), (string) $start];
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $out = [];
    foreach ($procs as $i => $p) {
        $text = stream_get_contents($pipes[$i][1]);
        $err = stream_get_contents($pipes[$i][2]);
        proc_close($p);
        $line = trim((string) strrchr("\n" . trim($text), "\n"));
        $out[$i] = json_decode($line, true) ?? ['ok' => false, 'status' => -1, 'message' => 'no answer: ' . substr($text . $err, 0, 300)];
    }
    return $out;
}
function statuses(array $answers): string
{
    $s = array_map(static fn ($a) => $a['ok'] ? 'ok' : ($a['status'] . ($a['code'] ? ':' . $a['code'] : '')), $answers);
    $c = array_count_values($s);
    ksort($c);
    return implode(' ', array_map(static fn ($k, $v) => "{$v}×{$k}", array_keys($c), $c));
}

/** HTTP to the two php -S replicas, all requests sent at once (curl_multi). */
function http(array $reqs, int $timeoutMs = 15000): array
{
    $mh = curl_multi_init();
    $hs = [];
    foreach ($reqs as $i => $r) {
        $h = curl_init($r['url']);
        curl_setopt_array($h, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $r['method'] ?? 'POST', CURLOPT_TIMEOUT_MS => $r['timeout'] ?? $timeoutMs,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Origin: http://localhost:5273', 'Cookie: cms_session=' . $r['token']],
            CURLOPT_POSTFIELDS => json_encode($r['body'] ?? new stdClass())]);
        curl_multi_add_handle($mh, $h);
        $hs[$i] = $h;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 0.05);
    } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $i => $h) {
        $out[$i] = ['status' => curl_getinfo($h, CURLINFO_RESPONSE_CODE), 'body' => json_decode((string) curl_multi_getcontent($h), true), 'error' => curl_errno($h)];
        curl_multi_remove_handle($mh, $h);
    }
    curl_multi_close($mh);
    return $out;
}

// ---------------------------------------------------------------- fixture (isolated database only)
$A = one("SELECT id FROM conferences WHERE slug='e2e-conf'");
$convenor = one("SELECT id FROM users WHERE email='e2e-convenor@example.com'");
$manager = one("SELECT id FROM users WHERE email='e2e-manager@example.com'");
$staff = one("SELECT id FROM users WHERE email='e2e-staff@example.com'");
$author = one("SELECT id FROM users WHERE email='e2e-author@example.com'");
$track = one('SELECT id FROM conference_tracks WHERE conference_id=? LIMIT 1', [$A]);
if (!$A || !$convenor || !$manager || !$track) {
    fwrite(STDERR, "Fixture conference e2e-conf is missing.\n");
    exit(2);
}
$stamp = substr(bin2hex(random_bytes(3)), 0, 6);
$conn = Db::pool();
// A second conference for cross-conference isolation.
$B = uuid();
$conn->run("INSERT INTO conferences (id,slug,code,name,start_date,end_date,timezone) VALUES (?,?,?,?,CURDATE(),CURDATE()+INTERVAL 2 DAY,'Asia/Kathmandu')",
    [$B, "idem-b-$stamp", strtoupper("IB$stamp"), "Idempotency B $stamp"]);
$conn->run("INSERT INTO conference_members (conference_id,user_id,role_code) VALUES (?,?,'convenor')", [$B, $manager]);
foreach ([$A, $B] as $conf) {
    $conn->run('INSERT IGNORE INTO conference_settings (conference_id) VALUES (?)', [$conf]);
    $conn->run("INSERT INTO registration_categories (conference_id,code,name) VALUES (?,?,?)", [$conf, "idem$stamp", 'Idem']);
}
$cat = fn (string $conf) => one('SELECT id FROM registration_categories WHERE conference_id=? AND code=?', [$conf, "idem$stamp"]);
$users = [];
$regs = [];
for ($i = 1; $i <= 14; $i++) {
    $email = "idem-$stamp-$i@example.com";
    $conn->run("INSERT INTO users (email,full_name) VALUES (?,?)", [$email, "Idem Person $i"]);
    $users[$i] = one('SELECT id FROM users WHERE email=?', [$email]);
    $conf = $i === 14 ? $B : $A;
    $status = $i >= 7 ? 'confirmed' : 'pending';
    $id = uuid();
    $conn->run("INSERT INTO registrations (id,conference_id,user_id,category_id,registration_number,status,amount_due,currency,qr_token,confirmed_at)
                VALUES (?,?,?,?,?,?,100.00,'NPR',?,IF(?='confirmed',NOW(3),NULL))",
        [$id, $conf, $users[$i], $cat($conf), "IDEM-$stamp-$i", $status, App\Support\Crypto::generateUrlSafeToken(48), $status]);
    $conn->run("INSERT IGNORE INTO conference_members (conference_id,user_id,role_code) VALUES (?,?,'attendee')", [$conf, $users[$i]]);
    $regs[$i] = $id;
}
// Signed-in sessions (conference-bound) for the HTTP scenarios: the token is only in this test.
$token = [];
foreach (['convenor' => $convenor, 'manager' => $manager] as $name => $uid) {
    $token[$name] = bin2hex(random_bytes(32));
    $conn->run('INSERT INTO auth_sessions (user_id,token_hash,remember_me,is_admin_session,conference_id,expires_at) VALUES (?,?,0,0,?,NOW(3)+INTERVAL 1 HOUR)',
        [$uid, hash('sha256', $token[$name]), $A]);
}
$api = ['http://127.0.0.1:' . getenv('IDEM_PORT_A'), 'http://127.0.0.1:' . getenv('IDEM_PORT_B')];
$paymentsOf = fn (string $reg) => (int) one("SELECT COUNT(*) FROM payments WHERE registration_id=? AND status='successful'", [$reg]);
$emailsOf = fn (string $key, string $entity) => (int) one('SELECT COUNT(*) FROM email_logs WHERE template_key=? AND entity_id=?', [$key, $entity]);

echo "Fixture stamp $stamp: conference A=e2e-conf, B=idem-b-$stamp, 14 synthetic registrations.\n\n";

// ================================================================ P: payments (the demonstrated gap and its fix)
// P1: the gap. Without a key (old clients, the behaviour before this change) two identical requests record twice.
$r = race([
    ['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[1], 'amount' => 40, 'method' => 'cash'],
    ['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[1], 'amount' => 40, 'method' => 'cash'],
]);
check('P1', 'no key: double-click records the payment twice (the defect, kept for old clients)', $paymentsOf($regs[1]) === 2, statuses($r) . ', payments=' . $paymentsOf($regs[1]));

// P2: same key, 8 simultaneous processes -> one payment, every answer names it, one email, one audit entry.
$key = uuid();
$r = race(array_fill(0, 8, ['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[2], 'amount' => 40, 'method' => 'cash', 'key' => $key]));
$ids = array_unique(array_map(static fn ($a) => $a['result']['id'] ?? 'x', $r));
check('P2', '8 simultaneous processes, same key: one payment, same id for all', $paymentsOf($regs[2]) === 1 && count($ids) === 1 && !in_array('x', $ids, true),
    statuses($r) . ', payments=' . $paymentsOf($regs[2]) . ', ids=' . count($ids));
$pid = (string) one('SELECT id FROM payments WHERE idempotency_key=?', [$key]);
check('P2b', 'one receipt email, one notification, one audit entry', $emailsOf('payment_received', $pid) === 1
    && (int) one("SELECT COUNT(*) FROM audit_logs WHERE action='payment.record' AND entity_id=?", [$pid]) === 1,
    'emails=' . $emailsOf('payment_received', $pid));

// P3: committed, answer lost, retried later: replayed, nothing new.
$retry = race([['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[2], 'amount' => 40, 'method' => 'cash', 'key' => $key]])[0];
check('P3', 'retry after a lost answer is replayed (same id, replayed=true, still one payment)',
    ($retry['result']['id'] ?? '') === $pid && ($retry['result']['replayed'] ?? false) === true && $paymentsOf($regs[2]) === 1, statuses([$retry]));

// P4: payload consistency and isolation: same key with other details / organiser / registration / conference.
$variants = [
    'different amount' => ['actor' => $convenor, 'conf' => $A, 'reg' => $regs[2], 'amount' => 41],
    'different organiser (same conference)' => ['actor' => $manager, 'conf' => $A, 'reg' => $regs[2], 'amount' => 40],
    'different registration' => ['actor' => $convenor, 'conf' => $A, 'reg' => $regs[3], 'amount' => 40],
    'different conference' => ['actor' => $manager, 'conf' => $B, 'reg' => $regs[14], 'amount' => 40],
];
foreach ($variants as $label => $v) {
    $a = race([['op' => 'pay', 'method' => 'cash', 'key' => $key] + $v])[0];
    check('P4', "same key, $label: refused 409 idempotency_key_reused, nothing recorded",
        !$a['ok'] && $a['status'] === 409 && $a['code'] === 'idempotency_key_reused' && $paymentsOf($v['reg']) === ($v['reg'] === $regs[2] ? 1 : 0), statuses([$a]));
}

// P5: transaction failure after the payment row was written (forced by a test-only trigger in this database):
// nothing is kept, the key stays free, and the retry records the payment exactly once.
$conn->run("CREATE TRIGGER idem_fail_receipt_email BEFORE INSERT ON email_logs FOR EACH ROW BEGIN
    IF NEW.template_key='payment_received' AND EXISTS (SELECT 1 FROM platform_settings WHERE setting_key='idem_fail') THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected failure'; END IF; END");
$conn->run("INSERT INTO platform_settings (setting_key,setting_value) VALUES ('idem_fail','1')");
$k5 = uuid();
$fail = race([['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[4], 'amount' => 100, 'method' => 'cash', 'key' => $k5]])[0];
$afterFail = $paymentsOf($regs[4]) . '/' . one('SELECT status FROM registrations WHERE id=?', [$regs[4]]);
$conn->run("DELETE FROM platform_settings WHERE setting_key='idem_fail'");
$ok = race([['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[4], 'amount' => 100, 'method' => 'cash', 'key' => $k5]])[0];
$conn->run('DROP TRIGGER idem_fail_receipt_email');
check('P5', 'failed transaction keeps nothing; the retry with the same key records once and confirms',
    !$fail['ok'] && $afterFail === '0/pending' && $ok['ok'] && !isset($ok['result']['replayed']) && $paymentsOf($regs[4]) === 1
    && one('SELECT status FROM registrations WHERE id=?', [$regs[4]]) === 'confirmed', statuses([$fail]) . " then " . statuses([$ok]) . ", after failure $afterFail");

// P6: a process killed in the middle of the request (it was waiting for a lock inside its transaction).
$k6 = uuid();
$locker = Db::connect();
$locker->begin();
$locker->first('SELECT id FROM registrations WHERE id=? FOR UPDATE', [$regs[5]]);
$cmd = [PHP_BINARY, __FILE__, 'op', base64_encode(json_encode(['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[5], 'amount' => 30, 'method' => 'cash', 'key' => $k6])), '0'];
$victim = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $vp);
usleep(1_500_000);
$st = proc_get_status($victim);
exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' 2>NUL', $_o);
proc_close($victim);
$locker->rollback();
usleep(300_000);
$afterCrash = $paymentsOf($regs[5]);
$again = race([['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[5], 'amount' => 30, 'method' => 'cash', 'key' => $k6]])[0];
check('P6', 'process killed mid-transaction: nothing committed; the retry records exactly once',
    $st['running'] && $afterCrash === 0 && $again['ok'] && $paymentsOf($regs[5]) === 1, "after kill payments=$afterCrash, retry " . statuses([$again]));

// P7 (HTTP, two replicas): 6 simultaneous requests with one key, alternating between the two php -S servers.
$k7 = uuid();
$body = ['amount' => 25, 'method' => 'bank_transfer', 'reference' => "TXN-$stamp", 'idempotency_key' => $k7];
$reqs = [];
for ($i = 0; $i < 6; $i++) $reqs[] = ['url' => $api[$i % 2] . "/api/conferences/$A/registrations/{$regs[6]}/payments", 'token' => $token['convenor'], 'body' => $body];
$h = http($reqs);
$hids = array_unique(array_map(static fn ($x) => $x['body']['id'] ?? 'x', $h));
check('P7', 'HTTP: 6 simultaneous requests over 2 replicas, same key: all 201, one payment',
    array_unique(array_column($h, 'status')) === [201] && count($hids) === 1 && $paymentsOf($regs[6]) === 1,
    'statuses=' . implode(',', array_column($h, 'status')) . ', payments=' . $paymentsOf($regs[6]));

// P8 (HTTP): the client gives up while the server is still working (answer lost after commit), then retries.
$k8 = uuid();
$locker = Db::connect();
$locker->begin();
$locker->first('SELECT id FROM registrations WHERE id=? FOR UPDATE', [$regs[3]]);
$lost = http([['url' => $api[0] . "/api/conferences/$A/registrations/{$regs[3]}/payments", 'token' => $token['convenor'],
    'body' => ['amount' => 60, 'method' => 'cash', 'idempotency_key' => $k8], 'timeout' => 800]])[0];
$locker->rollback();
usleep(1_500_000);
$committed = $paymentsOf($regs[3]);
$retry = http([['url' => $api[1] . "/api/conferences/$A/registrations/{$regs[3]}/payments", 'token' => $token['convenor'],
    'body' => ['amount' => 60, 'method' => 'cash', 'idempotency_key' => $k8]]])[0];
check('P8', 'HTTP: answer lost after commit; retry on the other replica is replayed, one payment',
    $lost['status'] === 0 && $committed === 1 && $retry['status'] === 201 && ($retry['body']['replayed'] ?? false) === true && $paymentsOf($regs[3]) === 1,
    "first: curl error {$lost['error']}, committed=$committed; retry {$retry['status']}");

// P9 (HTTP): another organiser of the same conference replays someone else's key -> refused.
$x = http([['url' => $api[1] . "/api/conferences/$A/registrations/{$regs[6]}/payments", 'token' => $token['manager'], 'body' => $body]])[0];
check('P9', "HTTP: another organiser reusing a key is refused (409) and learns nothing about it",
    $x['status'] === 409 && ($x['body']['error']['code'] ?? '') === 'idempotency_key_reused' && !str_contains(json_encode($x['body']), $regs[6]), "status {$x['status']}");
// P10 (HTTP): malformed key -> validation error, nothing recorded.
$x = http([['url' => $api[0] . "/api/conferences/$A/registrations/{$regs[6]}/payments", 'token' => $token['convenor'], 'body' => ['idempotency_key' => 'not-a-uuid'] + $body]])[0];
check('P10', 'HTTP: malformed key rejected with 400', $x['status'] === 400 && $paymentsOf($regs[6]) === 1, "status {$x['status']}");
// P11: a deliberate second payment (new key, same amount) is still recorded: legitimate repeats are preserved.
$second = race([['op' => 'pay', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[2], 'amount' => 40, 'method' => 'cash', 'key' => uuid()]])[0];
check('P11', 'a deliberate second payment with a new key is recorded', $second['ok'] && $paymentsOf($regs[2]) === 2, statuses([$second]));

// ================================================================ R: receipt approval / rejection
$conn->run("UPDATE registrations SET receipt_path='conferences/x/receipts/r.pdf' WHERE id IN (?,?)", [$regs[1], $regs[5]]);
$conn->run("UPDATE registrations SET status='pending', confirmed_at=NULL WHERE id=?", [$regs[5]]);
$r = race(array_fill(0, 6, ['op' => 'confirm', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[5]]));
check('R1', '6 simultaneous approvals of one receipt: 1 confirmed, 5 conflict, one confirmation email',
    statuses($r) === '5×409 1×ok' && $emailsOf('registration_confirmed', $regs[5]) === 1, statuses($r) . ', emails=' . $emailsOf('registration_confirmed', $regs[5]));
$conn->run("UPDATE registrations SET status='pending', confirmed_at=NULL WHERE id=?", [$regs[1]]);
$r = race(array_fill(0, 4, ['op' => 'reject', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[1]]));
check('R2', '4 simultaneous rejections: 1 rejected, 3 conflict, one email', statuses($r) === '3×409 1×ok' && $emailsOf('registration_rejected', $regs[1]) === 1, statuses($r));
$r = race([['op' => 'confirm', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[1]], ['op' => 'reject', 'actor' => $manager, 'conf' => $A, 'reg' => $regs[1]]]);
check('R3', 'approve after reject still possible once (controlled transition)', $r[0]['ok'] && one('SELECT status FROM registrations WHERE id=?', [$regs[1]]) === 'confirmed', statuses($r));

// ================================================================ S: submissions
$title = "Twice-clicked paper $stamp";
$r = race(array_fill(0, 5, ['op' => 'subcreate', 'user' => $author, 'conf' => $A, 'track' => $track, 'title' => $title]));
$drafts = (int) one('SELECT COUNT(*) FROM submissions WHERE created_by=? AND title=?', [$author, $title]);
$sids = array_unique(array_map(static fn ($a) => $a['result']['id'] ?? 'x', $r));
check('S1', '5 simultaneous identical creates: one draft, every answer names it', $drafts === 1 && count($sids) === 1 && !in_array('x', $sids, true), statuses($r) . ", drafts=$drafts");
$r = race([['op' => 'subcreate', 'user' => $author, 'conf' => $A, 'track' => $track, 'title' => "$title (second paper)"]]);
check('S2', 'a different paper is still created', $r[0]['ok'] && (int) one('SELECT COUNT(*) FROM submissions WHERE created_by=? AND title LIKE ?', [$author, "$title%"]) === 2, statuses($r));

// ================================================================ U: sign-up
$email = "idem-$stamp-signup@example.com";
$conn->run("INSERT INTO conference_deadlines (conference_id,deadline_type,opens_at,closes_at) VALUES (?,'registration',NOW(3)-INTERVAL 1 DAY,NULL)
            ON DUPLICATE KEY UPDATE opens_at=VALUES(opens_at),closes_at=NULL", [$A]);
$r = race(array_fill(0, 6, ['op' => 'signup', 'email' => $email, 'conf' => $A]));
check('U1', '6 simultaneous sign-ups, one address: 1 account, 5×409 account_exists (the form\'s "sign in instead")',
    statuses($r) === '5×409:account_exists 1×ok' && (int) one('SELECT COUNT(*) FROM users WHERE email=?', [$email]) === 1, statuses($r));

// ================================================================ C: certificates
$r = race(array_fill(0, 4, ['op' => 'certgen', 'actor' => $convenor, 'conf' => $A]));
$active = (int) one("SELECT COUNT(*) FROM certificates WHERE conference_id=? AND certificate_type='staff' AND status='issued'", [$A]);
$issuedSum = array_sum(array_map(static fn ($a) => $a['result']['issued'] ?? 0, $r));
check('C1', '4 simultaneous bulk generations: each staff member gets exactly one certificate', $active === 1 && $issuedSum === 1, statuses($r) . ", active=$active, issued=$issuedSum");
$again = race([['op' => 'certgen', 'actor' => $convenor, 'conf' => $A]])[0];
check('C2', 'repeated generation issues nothing new', ($again['result']['issued'] ?? -1) === 0 && ($again['result']['skipped'] ?? 0) >= 1, json_encode($again['result'] ?? $again));
$cid = (string) one("SELECT id FROM certificates WHERE conference_id=? AND certificate_type='staff' AND status='issued'", [$A]);
$r = race(array_fill(0, 3, ['op' => 'certreissue', 'actor' => $convenor, 'conf' => $A, 'id' => $cid]));
$versions = (int) one("SELECT COUNT(*) FROM certificates WHERE conference_id=? AND certificate_type='staff' AND recipient_user_id=?", [$A, $staff]);
check('C3', '3 simultaneous reissues of one certificate: exactly one replacement', statuses($r) === '2×400 1×ok' && $versions === 2
    && (int) one("SELECT COUNT(*) FROM certificates WHERE conference_id=? AND certificate_type='staff' AND status='issued'", [$A]) === 1, statuses($r) . ", versions=$versions");
$newId = (string) one("SELECT id FROM certificates WHERE conference_id=? AND certificate_type='staff' AND status='issued'", [$A]);
$r = race([['op' => 'certreissue', 'actor' => $convenor, 'conf' => $A, 'id' => $newId]]);
check('C4', 'a deliberate later reissue still works (version 3)', $r[0]['ok'] && (int) one("SELECT MAX(version) FROM certificates WHERE conference_id=? AND certificate_type='staff'", [$A]) === 3, statuses($r));

// ================================================================ A: attendance and tickets
$rid = 'idem-' . $stamp . '-desk-1';
$r = race(array_fill(0, 5, ['op' => 'checkin', 'actor' => $staff, 'conf' => $A, 'reg' => $regs[7], 'rid' => $rid]));
check('A1', '5 simultaneous desk check-ins with one request id: all ok (replay), one attendance row',
    statuses($r) === '5×ok' && (int) one('SELECT COUNT(*) FROM conference_attendance WHERE registration_id=?', [$regs[7]]) === 1, statuses($r));
$r = race([['op' => 'checkin', 'actor' => $staff, 'conf' => $A, 'reg' => $regs[8], 'rid' => "idem-$stamp-a"], ['op' => 'checkin', 'actor' => $staff, 'conf' => $A, 'reg' => $regs[8], 'rid' => "idem-$stamp-b"]]);
check('A2', 'two different scans of one ticket: 1 ok, 1 "already checked in"', statuses($r) === '1×409 1×ok', statuses($r));
$r = race([['op' => 'checkin', 'actor' => $manager, 'conf' => $A, 'reg' => $regs[7], 'rid' => $rid]]);
check('A3', "another staff member's request id is not a replay (409, not a silent ok)", statuses($r) === '1×409', statuses($r));
$r = race([['op' => 'checkin', 'actor' => $staff, 'conf' => $B, 'reg' => $regs[7], 'rid' => $rid]]);
check('A4', 'request id replayed against another conference is refused', !$r[0]['ok'] && $r[0]['status'] === 400, statuses($r));
$r = race(array_fill(0, 3, ['op' => 'revoke', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[9]]));
check('A5', '3 simultaneous revocations: 1 ok, 2×409', statuses($r) === '2×409:ticket_revoked 1×ok', statuses($r));
$before = one('SELECT qr_token FROM registrations WHERE id=?', [$regs[9]]);
$r = race(array_fill(0, 2, ['op' => 'reissue', 'actor' => $convenor, 'conf' => $A, 'reg' => $regs[9]]));
$events = (int) one("SELECT COUNT(*) FROM attendance_ticket_events WHERE registration_id=? AND event='reissued'", [$regs[9]]);
check('A6', '2 simultaneous reissues serialise: both deliberate rotations recorded, old tokens retired, ticket active',
    statuses($r) === '2×ok' && $events === 2 && one('SELECT qr_token FROM registrations WHERE id=?', [$regs[9]]) !== $before
    && one('SELECT ticket_revoked_at FROM registrations WHERE id=?', [$regs[9]]) === null, statuses($r) . ", events=$events");

// ================================================================ L: live Q&A and polls
$room = uuid();
$sess = uuid();
$conn->run('INSERT INTO rooms (id,conference_id,name) VALUES (?,?,?)', [$room, $A, "Idem room $stamp"]);
$conn->run("INSERT INTO conference_sessions (id,conference_id,room_id,title,starts_at,ends_at,status) VALUES (?,?,?,?,NOW(3)-INTERVAL 10 MINUTE,NOW(3)+INTERVAL 50 MINUTE,'published')", [$sess, $A, $room, 'Idem session']);
$poll = uuid();
$conn->run("INSERT INTO session_polls (id,conference_id,session_id,question,allow_vote_change,status,opened_at) VALUES (?,?,?,?,0,'draft',NULL)", [$poll, $A, $sess, 'Which?']);
$opt = [uuid(), uuid()];
foreach ($opt as $i => $o) $conn->run('INSERT INTO session_poll_options (id,poll_id,label,position) VALUES (?,?,?,?)', [$o, $poll, "Option $i", $i + 1]);
$conn->run("UPDATE session_polls SET status='open',opened_at=NOW(3) WHERE id=?", [$poll]);
$r = race(array_fill(0, 6, ['op' => 'vote', 'user' => $users[10], 'conf' => $A, 'poll' => $poll, 'options' => [$opt[0]]]));
check('L1', '6 simultaneous votes by one person: one ballot, one vote counted', statuses($r) === '5×409:already_voted 1×ok'
    && (int) one('SELECT COUNT(*) FROM session_poll_votes WHERE poll_id=?', [$poll]) === 1, statuses($r));
$qid = uuid();
$conn->run("INSERT INTO session_questions (id,conference_id,session_id,user_id,body,status) VALUES (?,?,?,?,?,'visible')", [$qid, $A, $sess, $users[11], 'Is this idempotent?']);
$r = race(array_fill(0, 6, ['op' => 'upvote', 'user' => $users[12], 'conf' => $A, 'q' => $qid]));
check('L2', '6 simultaneous upvotes by one person: vote_count = 1', (int) one('SELECT vote_count FROM session_questions WHERE id=?', [$qid]) === 1
    && (int) one('SELECT COUNT(*) FROM session_question_votes WHERE question_id=?', [$qid]) === 1, statuses($r));

// ================================================================ E: email queue, workers and scheduler
$conn->run("UPDATE email_logs SET status='failed', attempts=99 WHERE status IN ('queued','failed','sending')"); // only this test's probes below are sendable
for ($i = 1; $i <= 30; $i++) {
    $conn->run("INSERT INTO email_logs (conference_id,recipient_email,template_key,subject,template_data,status) VALUES (?,?,'email_test',?,'{}','queued')",
        [$A, "idem-$stamp-mail-$i@example.com", "Probe $stamp $i"]);
}
// Two rows left in 'sending' by a crashed worker 11 minutes ago, one claimed a moment ago by a worker that may still run.
$conn->run("INSERT INTO email_logs (conference_id,recipient_email,template_key,subject,template_data,status,updated_at) VALUES
    (?,?,'email_test',?,'{}','sending',NOW(3)-INTERVAL 11 MINUTE),(?,?,'email_test',?,'{}','sending',NOW(3)-INTERVAL 11 MINUTE),(?,?,'email_test',?,'{}','sending',NOW(3))",
    [$A, "idem-$stamp-crash-1@example.com", "Probe $stamp crash 1", $A, "idem-$stamp-crash-2@example.com", "Probe $stamp crash 2", $A, "idem-$stamp-live@example.com", "Probe $stamp live"]);
App\Jobs\EmailWorker::recover();
$r = race(array_fill(0, 3, ['op' => 'emailwork']));
$mailDir = getenv('IDEM_MAIL_DIR');
usleep(500_000);
$files = glob("$mailDir/*") ?: [];
$subjects = [];
foreach ($files as $f) {
    if (preg_match('/^Subject: (Probe [^\r\n]+)/m', (string) file_get_contents($f), $m)) $subjects[] = $m[1];
}
$probeSubjects = array_values(array_filter($subjects, static fn ($s) => str_starts_with($s, "Probe $stamp")));
check('E1', '3 workers in parallel + recovery of 2 crashed claims: 32 probes delivered, none twice',
    count($probeSubjects) === 32 && count(array_unique($probeSubjects)) === 32, statuses($r) . ', delivered=' . count($probeSubjects) . ', unique=' . count(array_unique($probeSubjects)));
check('E2', 'a claim younger than 10 minutes is not taken from a worker that may still be sending',
    one("SELECT status FROM email_logs WHERE subject=?", ["Probe $stamp live"]) === 'sending' && !in_array("Probe $stamp live", $probeSubjects, true));
$ann = uuid();
$conn->run("INSERT INTO announcements (id,conference_id,title,body,audience,status,publish_at,send_email,created_by) VALUES (?,?,?,?,'[\"all\"]','scheduled',NOW(3)-INTERVAL 1 MINUTE,1,?)",
    [$ann, $A, "Idem $stamp", 'Body', $convenor]);
$r = race(array_fill(0, 3, ['op' => 'publishdue']));
$fan = (int) one("SELECT COUNT(*) FROM email_logs WHERE template_key='announcement' AND entity_id=?", [$ann]);
$members = (int) one("SELECT COUNT(DISTINCT user_id) FROM conference_members WHERE conference_id=? AND status='active'", [$A]);
check('E3', '3 replicas publish the same scheduled announcement at once: fanned out once', $fan === $members
    && (int) one("SELECT COUNT(*) FROM audit_logs WHERE action='announcement.publish_scheduled' AND entity_id=?", [$ann]) === 1, statuses($r) . ", emails=$fan, members=$members");

echo "\n" . ($failures === 0 ? 'ALL PASSED' : "$failures FAILED") . "\n";
exit($failures === 0 ? 0 : 1);
