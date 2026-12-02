<?php

declare(strict_types=1);

/**
 * DB-backed integration checks for the hardening stages, run ONLY against the isolated database
 * provisioned by provision.ps1 (conference_cms_php_verify / cms_php_verify).
 *
 *   php scripts/verify-db/run-integration.php
 *
 * Guards: credentials come from backend-php/.env.verify; the script refuses to continue unless
 * DATABASE() is conference_cms_php_verify, CURRENT_USER() is cms_php_verify@localhost and the
 * grants cover only that database. Fixtures are insert-only and carry a unique marker. No email
 * leaves the machine: outbound mail goes to the loopback SMTP sink with a recipient allow-list.
 */

const VERIFY_DB = 'conference_cms_php_verify';
const VERIFY_USER = 'cms_php_verify';
const PASSWORD = 'Verify!Pass1x';

$backend = dirname(__DIR__, 2);
$envFile = $backend . '/.env.verify';

// ---- child modes (used for real concurrency) -----------------------------------------------
$childReset = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--child-reset=')) {
        $childReset = substr($arg, 14);
    }
}

// ---- load the isolated credentials before Laravel reads .env (process env wins) -------------
if (!is_file($envFile)) {
    fwrite(STDERR, "backend-php/.env.verify not found: run scripts/verify-db/provision.ps1 first.\n");
    exit(2);
}
$verifyEnv = [];
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if ($line[0] !== '#' && preg_match('/^([A-Z_]+)=(.*)$/', $line, $m)) {
        $verifyEnv[$m[1]] = $m[2];
    }
}
$baseEnv = $verifyEnv + [
    'NODE_ENV' => 'development', 'APP_ENV' => 'local', 'EMAIL_MODE' => 'console',
    'EMAIL_WORKER_ENABLED' => 'false', 'RATE_LIMIT_STORE' => 'file',
    'CLIENT_ORIGIN' => 'http://cms.localhost', 'CLIENT_ORIGINS' => 'http://cms.localhost,http://127.0.0.1:5276',
    'APP_URL' => 'http://cms.localhost', 'STORAGE_DIR' => sys_get_temp_dir() . '/cms-verify-storage',
];
foreach ($baseEnv as $k => $v) {
    $_SERVER[$k] = $_ENV[$k] = $v;
    putenv("$k=$v");
}

require $backend . '/vendor/autoload.php';
$app = require $backend . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Auth\SessionScope;
use App\Core\AppError;
use App\Core\Env;
use App\Db\Db;
use App\Email\EmailSafety;
use App\Jobs\EmailWorker;
use App\Modules\Admin\SuperAdminProvisioner;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\EmailVerification;
use App\Modules\Submissions\SubmissionService;
use App\Support\Crypto;

// ---- identity guards -------------------------------------------------------------------------
$who = Db::pool()->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
$grants = Db::pool()->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($who['db'] !== VERIFY_DB || $who['principal'] !== VERIFY_USER . '@localhost'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`' . VERIFY_DB . '`.*')) {
    fwrite(STDERR, "Refusing: not connected to the isolated verification database with its restricted principal.\n");
    exit(2);
}

if ($childReset !== null) {
    try {
        AuthService::resetPassword($childReset, 'Child!Pass1' . getmypid());
        echo "OK\n";
    } catch (Throwable $e) {
        echo 'REFUSED ' . $e->getMessage() . "\n";
    }
    exit(0);
}

// ---- tiny harness ---------------------------------------------------------------------------
$passed = 0;
$failed = [];
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok    $name\n";
    } else {
        $failed[] = $name;
        echo "  FAIL  $name" . ($detail !== '' ? " ($detail)" : '') . "\n";
    }
}
/** @return array{0: ?Throwable, 1: mixed} */
function attempt(callable $fn): array
{
    try {
        return [null, $fn()];
    } catch (Throwable $e) {
        return [$e, null];
    }
}

$marker = 'zv' . strtolower(bin2hex(random_bytes(3)));
$hash = password_hash(PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
function newUser(string $label, string $createdAt, ?string $verifiedAt = null): array
{
    global $marker, $hash;
    $email = "$marker-$label@mail.localhost";
    Db::run('INSERT INTO users (email, password_hash, full_name, email_verified_at, created_at) VALUES (?, ?, ?, ?, ?)',
        [$email, $hash, "Verify $label", $verifiedAt, $createdAt]);
    return Db::pool()->first('SELECT * FROM users WHERE email = ?', [$email]);
}
function newConference(string $label): array
{
    global $marker;
    $code = strtoupper(substr($marker . $label, 0, 20));
    $slug = "$marker-$label";
    Db::run("INSERT INTO conferences (slug, code, name, start_date, end_date, status, timezone) VALUES (?, ?, ?, '2027-03-01', '2027-03-03', 'submission_open', 'Asia/Kathmandu')",
        [$slug, $code, "Verify conference $label"]);
    $c = Db::pool()->first('SELECT * FROM conferences WHERE slug = ?', [$slug]);
    Db::run('INSERT INTO conference_settings (conference_id) VALUES (?)', [$c['id']]);
    return $c;
}
function member(array $conference, array $user, string $role): void
{
    Db::run("INSERT INTO conference_members (conference_id, user_id, role_code, status) VALUES (?, ?, ?, 'active')",
        [$conference['id'], $user['id'], $role]);
}
function codeOf(?Throwable $e): ?string
{
    return $e instanceof AppError ? $e->errorCode : null;
}

$past = '2026-01-15 10:00:00.000';
$now = gmdate('Y-m-d H:i:s.v');
Env::override(['EMAIL_VERIFICATION_ENFORCED_FROM' => '2026-06-01 00:00:00.000']);
$confA = newConference('a');
$confB = newConference('b');
echo "Fixture marker: $marker (database " . VERIFY_DB . ")\n";

// ---- 1. single-use reset tokens under real concurrency ----------------------------------------
echo "\n[1] Password-reset token race\n";
$raceUser = newUser('race', $past);
$raw = Crypto::generateToken();
Db::run("INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at) VALUES (?, 'password_reset', ?, NOW(3) + INTERVAL 1 HOUR)",
    [$raceUser['id'], Crypto::sha256($raw)]);
$procs = [];
$childEnv = array_merge(getenv(), $baseEnv);
for ($i = 0; $i < 2; $i++) {
    $procs[] = proc_open([PHP_BINARY, __FILE__, "--child-reset=$raw"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], $backend, $childEnv);
}
$outcomes = [];
foreach ($procs as $i => $p) {
    $outcomes[] = trim(stream_get_contents($pipes[$i][1]));
    proc_close($p);
}
sort($outcomes);
check('exactly one of two concurrent redemptions succeeds', count(array_filter($outcomes, fn ($o) => $o === 'OK')) === 1, implode(' | ', $outcomes));
check('token is marked used', Db::pool()->first('SELECT used_at FROM auth_tokens WHERE token_hash = ?', [Crypto::sha256($raw)])['used_at'] !== null);
[$e] = attempt(fn () => AuthService::resetPassword($raw, 'Again!Pass1'));
check('a third redemption is refused', $e !== null && str_contains($e->getMessage(), 'invalid or has expired'));
check('reset marked the address verified', Db::pool()->first('SELECT email_verified_at FROM users WHERE id = ?', [$raceUser['id']])['email_verified_at'] !== null);

// ---- 2. email verification ---------------------------------------------------------------------
echo "\n[2] Email verification\n";
$legacy = newUser('legacy', $past);
member($confA, $legacy, 'author');
[$e] = attempt(fn () => AuthService::verifyLogin($legacy['email'], PASSWORD, 'author', $confA['slug']));
check('existing (pre-cutoff) unverified account can still sign in', $e === null, $e?->getMessage() ?? '');

$admin = newUser('admin', $now);
Db::run("INSERT INTO platform_user_roles (user_id, role_code) VALUES (?, 'admin')", [$admin['id']]);
check('new unverified platform admin is exempt', EmailVerification::mustVerify(Db::pool()->first('SELECT * FROM users WHERE id = ?', [$admin['id']])) === false);
[$e] = attempt(fn () => AuthService::verifyAdminLogin($admin['email'], PASSWORD));
check('admin sign-in is not blocked', $e === null, $e?->getMessage() ?? '');

$signup = AuthService::registerUser([
    'email' => "$marker-new@mail.localhost", 'password' => PASSWORD, 'full_name' => 'Verify New', 'phone' => null,
    'conference_id' => $confA['id'], 'requested_role' => 'author',
]);
check('sign-up issues a verification email', $signup['verificationEmailId'] !== null);
$newUser = Db::pool()->first('SELECT * FROM users WHERE email = ?', ["$marker-new@mail.localhost"]);
[$e] = attempt(fn () => AuthService::verifyLogin($newUser['email'], PASSWORD, 'author', $confA['slug']));
check('new unverified account is refused with email_not_verified', codeOf($e) === 'email_not_verified', $e?->getMessage() ?? 'no error');
[$e] = attempt(fn () => AuthService::verifyLogin($newUser['email'], 'Wrong!Pass1', 'author', $confA['slug']));
check('a wrong password still gets the generic error (no verification hint)', $e !== null && codeOf($e) !== 'email_not_verified');

$log = Db::pool()->first('SELECT template_data, status FROM email_logs WHERE id = ?', [$signup['verificationEmailId']]);
$data = is_array($log['template_data']) ? $log['template_data'] : json_decode((string) json_encode($log['template_data']), true);
preg_match('/token=([0-9a-f]{64})/', (string) ($data['verify_url'] ?? ''), $tm);
$token1 = $tm[1] ?? '';
check('verification link carries a 64-hex token', $token1 !== '');
check('only the hash is stored', Db::pool()->first("SELECT COUNT(*) n FROM auth_tokens WHERE token_hash = ? AND purpose = 'email_verification'", [Crypto::sha256($token1)])['n'] == 1
    && Db::pool()->first('SELECT COUNT(*) n FROM auth_tokens WHERE token_hash = ?', [$token1])['n'] == 0);

$tokensBefore = (int) Db::pool()->first("SELECT COUNT(*) n FROM auth_tokens WHERE user_id = ? AND purpose = 'email_verification'", [$newUser['id']])['n'];
EmailVerification::resend($newUser['email']);
$tokensAfter = (int) Db::pool()->first("SELECT COUNT(*) n FROM auth_tokens WHERE user_id = ? AND purpose = 'email_verification'", [$newUser['id']])['n'];
check('resend inside the 60 s cooldown issues nothing', $tokensAfter === $tokensBefore);
Db::run("UPDATE auth_tokens SET created_at = NOW(3) - INTERVAL 2 MINUTE WHERE user_id = ? AND purpose = 'email_verification'", [$newUser['id']]);
EmailVerification::resend($newUser['email']);
check('resend after the cooldown issues a new link', (int) Db::pool()->first("SELECT COUNT(*) n FROM auth_tokens WHERE user_id = ? AND purpose = 'email_verification'", [$newUser['id']])['n'] === $tokensBefore + 1);
[$e] = attempt(fn () => EmailVerification::verify($token1));
check('the superseded link no longer works', $e !== null);
EmailVerification::resend("$marker-nobody@mail.localhost");
check('resend for an unknown address is silent', true);

$token2Row = Db::pool()->first("SELECT template_data FROM email_logs WHERE user_id = ? AND template_key = 'email_verification' ORDER BY id DESC LIMIT 1", [$newUser['id']]);
$d2 = is_array($token2Row['template_data']) ? $token2Row['template_data'] : json_decode((string) json_encode($token2Row['template_data']), true);
preg_match('/token=([0-9a-f]{64})/', (string) ($d2['verify_url'] ?? ''), $tm2);
[$e] = attempt(fn () => EmailVerification::verify($tm2[1] ?? 'x'));
check('the current link verifies the address', $e === null, $e?->getMessage() ?? '');
[$e] = attempt(fn () => EmailVerification::verify($tm2[1] ?? 'x'));
check('a verification link works only once', $e !== null);
[$e] = attempt(fn () => AuthService::verifyLogin($newUser['email'], PASSWORD, 'author', $confA['slug']));
check('after verifying, sign-in passes the verification gate (pending approval next)', codeOf($e) === 'pending_approval', $e?->getMessage() ?? 'signed in');

$expiredUser = newUser('expired', $now);
$expiredRaw = Crypto::generateToken();
Db::run("INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at) VALUES (?, 'email_verification', ?, NOW(3) - INTERVAL 1 MINUTE)",
    [$expiredUser['id'], Crypto::sha256($expiredRaw)]);
[$e] = attempt(fn () => EmailVerification::verify($expiredRaw));
check('an expired link is refused', $e !== null && Db::pool()->first('SELECT email_verified_at FROM users WHERE id = ?', [$expiredUser['id']])['email_verified_at'] === null);

// ---- 3. conference isolation of submissions ----------------------------------------------------
echo "\n[3] Conference isolation\n";
$author = newUser('author', $past);
member($confA, $author, 'author');
member($confB, $author, 'author');
Db::run('INSERT INTO conference_tracks (conference_id, name) VALUES (?, ?)', [$confB['id'], 'Verify track']);
$track = Db::pool()->first('SELECT id FROM conference_tracks WHERE conference_id = ? LIMIT 1', [$confB['id']]);
Db::run("INSERT INTO submissions (conference_id, track_id, title, abstract, created_by, status) VALUES (?, ?, 'Verify paper', 'Abstract', ?, 'draft')",
    [$confB['id'], $track['id'], $author['id']]);
$sub = Db::pool()->first('SELECT id FROM submissions WHERE conference_id = ? AND created_by = ? LIMIT 1', [$confB['id'], $author['id']]);
SessionScope::enter($author['id'], $confA['id']);
[$e] = attempt(fn () => SubmissionService::core($sub['id']));
check("session bound to A cannot load B's submission (download path)", codeOf($e) === 'wrong_conference', $e?->getMessage() ?? 'loaded');
SessionScope::enter($author['id'], $confB['id']);
[$e] = attempt(fn () => SubmissionService::core($sub['id']));
check("session bound to B can load B's submission", $e === null, $e?->getMessage() ?? '');
SessionScope::enter($admin['id'], null);
[$e] = attempt(fn () => SubmissionService::core($sub['id']));
check('an unbound admin session keeps global access', $e === null, $e?->getMessage() ?? '');
SessionScope::clear();

// ---- 4. queue worker against the loopback mail sink -------------------------------------------
echo "\n[4] Email worker, guards and classification\n";
$port = (function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr((string) strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $p; })();
$sinkDir = sys_get_temp_dir() . '/cms-verify-sink-' . $marker;
$sink = proc_open([PHP_BINARY, $backend . '/scripts/dev/smtp-sink.php', "--port=$port", "--dir=$sinkDir"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp);
fgets($sp[1]);
$queue = static function (string $to, string $queuedAt) use ($newUser): int {
    Db::run("INSERT INTO email_logs (user_id, recipient_email, template_key, subject, template_data, status, queued_at) VALUES (?, ?, 'account_created', 'Welcome', ?, 'queued', ?)",
        [$newUser['id'], $to, json_encode(['full_name' => 'Verify', 'platform_name' => 'Conference CMS']), $queuedAt]);
    return (int) Db::pool()->first('SELECT MAX(id) AS id FROM email_logs')['id'];
};
$oldRow = $queue("$marker-old@mail.localhost", '2026-11-01 00:00:00.000');
Env::override(['EMAIL_MODE' => 'smtp', 'SMTP_HOST' => '127.0.0.1', 'SMTP_PORT' => $port, 'SMTP_SECURE' => false, 'SMTP_REQUIRE_TLS' => false,
    'SMTP_USER' => null, 'SMTP_PASS' => null, 'MAIL_FROM' => 'Conference CMS <cms@mail.localhost>',
    'EMAIL_ALLOWED_RECIPIENTS' => ['@mail.localhost'], 'EMAIL_WORKER_ENABLED' => null, 'EMAIL_WORKER_NOT_BEFORE' => null]);
check('worker is disabled by default outside production', EmailWorker::run() === false);
// The cutoff is set more than a second after every row queued by sections 1-3, so those rows (like
// any pre-existing synthetic rows) fall before it and must stay untouched.
usleep(1_100_000);
$cutoff = Db::pool()->first('SELECT DATE_FORMAT(NOW(3), "%Y-%m-%d %H:%i:%s.%f") AS t')['t'];
$cutoff = substr($cutoff, 0, 23);
Env::override(['EMAIL_WORKER_ENABLED' => 'true', 'EMAIL_WORKER_NOT_BEFORE' => $cutoff]);
$earlierQueued = (int) Db::pool()->first("SELECT COUNT(*) n FROM email_logs WHERE status = 'queued' AND queued_at < ?", [$cutoff])['n'];
$allowedRow = $queue("$marker-ok@mail.localhost", $cutoff);
$blockedRow = $queue("$marker@gmail.com", $cutoff);
EmailWorker::run();
check('every row queued before the cutoff is still queued', (int) Db::pool()->first("SELECT COUNT(*) n FROM email_logs WHERE status = 'queued' AND queued_at < ?", [$cutoff])['n'] === $earlierQueued);
$st = static fn (int $id) => Db::pool()->first('SELECT status, attempts, error_message FROM email_logs WHERE id = ?', [$id]);
check('allowed recipient is delivered to the sink', $st($allowedRow)['status'] === 'sent' && count(glob("$sinkDir/*.eml") ?: []) === 1, json_encode($st($allowedRow)));
check('blocked recipient fails permanently (attempts = 5)', $st($blockedRow)['status'] === 'failed' && (int) $st($blockedRow)['attempts'] === 5);
check('rows queued before EMAIL_WORKER_NOT_BEFORE are untouched', $st($oldRow)['status'] === 'queued' && (int) $st($oldRow)['attempts'] === 0);
$eml = (string) @file_get_contents((glob("$sinkDir/*.eml") ?: [''])[0]);
check('delivered message has the stable Message-ID', str_contains($eml, "Message-ID: <cms-email-$allowedRow@mail.localhost>"));
proc_terminate($sink);
proc_close($sink);
$sink = proc_open([PHP_BINARY, $backend . '/scripts/dev/smtp-sink.php', "--port=$port", "--dir=$sinkDir", '--mode=tempfail-rcpt'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $sp);
fgets($sp[1]);
$tempRow = $queue("$marker-temp@mail.localhost", substr(Db::pool()->first("SELECT DATE_FORMAT(NOW(3), '%Y-%m-%d %H:%i:%s.%f') AS t")["t"], 0, 23));
EmailWorker::run();
check('temporary refusal is recorded for retry (failed, attempts = 1)', $st($tempRow)['status'] === 'failed' && (int) $st($tempRow)['attempts'] === 1, json_encode($st($tempRow)));
EmailWorker::run();
check('backoff: an immediate second run does not retry it yet', (int) $st($tempRow)['attempts'] === 1);
proc_terminate($sink);
proc_close($sink);
array_map('unlink', glob("$sinkDir/*") ?: []);
@rmdir($sinkDir);
Env::override(['EMAIL_MODE' => 'console', 'EMAIL_WORKER_ENABLED' => 'false']);

// ---- 5. HTTP: sign-in and writes through both approved origins --------------------------------
echo "\n[5] HTTP through the approved origins\n";
$httpPort = (function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr((string) strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $p; })();
// A private temp dir gives this server its own rate-limit file (limits stay on) so repeated runs
// neither trip each other nor consume the real local app's buckets in the shared temp dir.
$serverTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "cms-verify-$marker";
@mkdir($serverTmp);
$serverEnv = array_merge(getenv(), $baseEnv, ['PORT' => (string) $httpPort, 'EMAIL_VERIFICATION_ENFORCED_FROM' => '2026-06-01T00:00:00Z', 'TMP' => $serverTmp, 'TEMP' => $serverTmp]);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$httpPort", '-t', 'public', 'public/index.php'], [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $hp, $backend, $serverEnv);
// Never leave the test server behind (it would also hold the caller's output pipe open).
register_shutdown_function(static function () use (&$server): void {
    if (is_resource($server)) {
        proc_terminate($server);
    }
    global $serverTmp;
    if (is_string($serverTmp)) {
        usleep(300000);
        array_map('unlink', glob($serverTmp . DIRECTORY_SEPARATOR . '*') ?: []);
        @rmdir($serverTmp);
    }
});
$request = static function (string $method, string $path, ?string $origin, ?array $body = null, ?string $cookie = null) use ($httpPort): array {
    $headers = ['Content-Type: application/json'];
    if ($origin !== null) $headers[] = "Origin: $origin";
    if ($cookie !== null) $headers[] = "Cookie: $cookie";
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true,
        'content' => $body === null ? '' : json_encode($body), 'timeout' => 15]]);
    $out = @file_get_contents("http://127.0.0.1:$httpPort$path", false, $ctx);
    $status = 0; $set = null;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $status = (int) $m[1];
        if (preg_match('/^Set-Cookie: (cms_session=[^;]+)/i', $h, $m)) $set = $m[1];
    }
    return [$status, $out, $set];
};
for ($i = 0; $i < 60 && $request('GET', '/api/health', null)[0] === 0; $i++) usleep(250000);
[$s] = $request('GET', '/api/health', null);
check('API answers on the isolated database', $s === 200, "HTTP $s");
$login = ['email' => $legacy['email'], 'password' => PASSWORD, 'role' => 'author', 'conference' => $confA['slug'], 'remember_me' => false];
[$s, , $cookie] = $request('POST', '/api/auth/login', 'http://cms.localhost', $login);
check('sign-in from http://cms.localhost succeeds', $s === 200 && $cookie !== null, "HTTP $s");
[$s] = $request('PATCH', '/api/auth/profile', 'http://127.0.0.1:5276', ['institution' => 'Verify Institute'], $cookie);
check('authenticated write from http://127.0.0.1:5276 succeeds', $s === 200, "HTTP $s");
[$s] = $request('PATCH', '/api/auth/profile', 'http://cms.localhost', ['institution' => 'Verify Institute 2'], $cookie);
check('authenticated write from http://cms.localhost succeeds', $s === 200, "HTTP $s");
[$s] = $request('PATCH', '/api/auth/profile', 'http://evil.example', ['institution' => 'X'], $cookie);
check('the same write from an unapproved origin is refused', $s === 403, "HTTP $s");
[$s, , $cookie2] = $request('POST', '/api/auth/login', 'http://127.0.0.1:5276', $login);
check('sign-in from http://127.0.0.1:5276 succeeds', $s === 200 && $cookie2 !== null, "HTTP $s");
[$s, $body] = $request('POST', '/api/auth/login', 'http://cms.localhost', ['email' => $newUser['email'], 'password' => PASSWORD, 'role' => 'author', 'conference' => $confA['slug'], 'remember_me' => false]);
check('HTTP sign-in of a verified-but-pending account reports pending approval', $s === 403 && str_contains((string) $body, 'pending_approval'), "HTTP $s");
$unverified = newUser('httpunverified', $now);
member($confA, $unverified, 'author');
[$s, $body] = $request('POST', '/api/auth/login', 'http://cms.localhost', ['email' => $unverified['email'], 'password' => PASSWORD, 'role' => 'author', 'conference' => $confA['slug'], 'remember_me' => false]);
check('HTTP sign-in of an unverified new account returns email_not_verified', $s === 403 && str_contains((string) $body, 'email_not_verified'), "HTTP $s");
[$s, $body] = $request('POST', '/api/auth/resend-verification', 'http://cms.localhost', ['email' => "$marker-nobody@mail.localhost"]);
check('resend endpoint answers generically', $s === 200 && str_contains((string) $body, 'If this account'), "HTTP $s");
[$s] = $request('POST', '/api/auth/verify-email', 'http://cms.localhost', ['token' => str_repeat('0', 64)]);
check('verify endpoint rejects an unknown token', $s === 400, "HTTP $s");

// ---- 6. CLI Super Admin provisioning and recovery (SuperAdminProvisioner) --------------------
echo "\n[6] Super Admin provisioning and recovery\n";
$adminEmail = "$marker-superadmin@mail.localhost";
$adminPass = 'Strong!Admin' . $marker . 'Pw1';
[$e] = attempt(fn () => SuperAdminProvisioner::create($adminEmail, 'Verify Super Admin', 'short1!A', false, true));
check('a weak password is refused', $e instanceof AppError && $e->statusCode === 400);
[$e] = attempt(fn () => SuperAdminProvisioner::create($adminEmail, 'Verify Super Admin', str_repeat('Aa1!', 19), false, true));
check('a password over 72 bytes is refused (bcrypt truncation)', $e instanceof AppError && $e->statusCode === 400);
check('nothing was written for refused attempts', Db::pool()->first('SELECT id FROM users WHERE email = ?', [$adminEmail]) === null);
[$e, $created] = attempt(fn () => SuperAdminProvisioner::create(strtoupper($adminEmail), 'Verify Super Admin', $adminPass, false, true));
check('a new Super Admin is created', $e === null && ($created['created'] ?? false) === true, $e?->getMessage() ?? '');
$adminRow = Db::pool()->first('SELECT * FROM users WHERE email = ?', [$adminEmail]);
check('email is stored normalised, verified, bcrypt-hashed', $adminRow !== null && $adminRow['email_verified_at'] !== null
    && str_starts_with((string) $adminRow['password_hash'], '$2y$12$') && !str_contains((string) $adminRow['password_hash'], $adminPass));
$adminRoles = array_column(Db::query('SELECT role_code FROM platform_user_roles WHERE user_id = ? ORDER BY role_code', [$adminRow['id'] ?? '']), 'role_code');
check('it holds exactly the admin and super_admin platform roles', $adminRoles === ['admin', 'super_admin'], implode(',', $adminRoles));
$auditRow = Db::pool()->first("SELECT new_values FROM audit_logs WHERE action = 'super_admin.provision' AND entity_id = ? LIMIT 1", [$adminRow['id'] ?? '']);
check('provisioning is audited without the password', $auditRow !== null && !str_contains(json_encode($auditRow['new_values']), $adminPass) && str_contains(json_encode($auditRow['new_values']), 'cli'));
[$e] = attempt(fn () => SuperAdminProvisioner::create("$marker-second@mail.localhost", 'Second', $adminPass . 'x', false, false));
check('a second Super Admin needs --additional', $e instanceof AppError && $e->statusCode === 409);
[$e] = attempt(fn () => SuperAdminProvisioner::create($adminEmail, 'Again', $adminPass, false, true));
check('an existing address is not overwritten', $e instanceof AppError && $e->statusCode === 409);
[$s, , $adminCookie] = $request('POST', '/api/auth/admin-login', 'http://cms.localhost', ['email' => $adminEmail, 'password' => $adminPass]);
check('the new Super Admin can sign in through the admin sign-in', $s === 200 && $adminCookie !== null, "HTTP $s");
[$s, $body] = $request('GET', '/api/auth/session', null, null, $adminCookie);
$sessionBody = json_decode((string) $body, true) ?: [];
check('its session reports isAdmin and isSuperAdmin', $s === 200 && ($sessionBody['isAdmin'] ?? false) === true && ($sessionBody['isSuperAdmin'] ?? false) === true, "HTTP $s");
[$e] = attempt(fn () => SuperAdminProvisioner::resetPassword($legacy['email'], $adminPass . 'R'));
check('recovery refuses a non-administrator account', $e instanceof AppError && $e->statusCode === 400);
Db::run('UPDATE users SET failed_login_count = 9, locked_until = NOW(3) + INTERVAL 1 HOUR WHERE id = ?', [$adminRow['id']]);
[$e] = attempt(fn () => SuperAdminProvisioner::resetPassword($adminEmail, $adminPass . 'R'));
check('recovery sets a new password', $e === null, $e?->getMessage() ?? '');
$after = Db::pool()->first('SELECT failed_login_count, locked_until FROM users WHERE id = ?', [$adminRow['id']]);
check('recovery clears the lockout', (int) $after['failed_login_count'] === 0 && $after['locked_until'] === null);
[$s] = $request('GET', '/api/auth/me', null, null, $adminCookie);
check('recovery signs out the existing session', $s === 401, "HTTP $s");
[$s] = $request('POST', '/api/auth/admin-login', 'http://cms.localhost', ['email' => $adminEmail, 'password' => $adminPass]);
check('the old password no longer works', $s === 401, "HTTP $s");
[$s] = $request('POST', '/api/auth/admin-login', 'http://cms.localhost', ['email' => $adminEmail, 'password' => $adminPass . 'R']);
check('the new password works', $s === 200, "HTTP $s");
$artisan = static function (array $args) use ($backend, $baseEnv): int {
    $p = proc_open(array_merge([PHP_BINARY, 'artisan'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, $backend, array_merge(getenv(), $baseEnv));
    fclose($pp[0]);
    stream_get_contents($pp[1]);
    stream_get_contents($pp[2]);
    return proc_close($p);
};
check('artisan refuses without --database confirmation', $artisan(['cms:create-super-admin', '--no-interaction']) === 2);
check('artisan refuses a mismatched --database', $artisan(['cms:create-super-admin', '--database=conference_cms_local', '--no-interaction']) === 2);

// ---- 7. Email content completeness (certificate_available lacked type and number) ------------
echo "\n[7] Email content completeness\n";
$confC = newConference('cert');
$certUser = newUser('certificate', $now, $now);
$certNumber = strtoupper("C-$marker-1");
Db::run("INSERT INTO certificates (conference_id, recipient_user_id, recipient_name, certificate_type, certificate_number, verification_token) VALUES (?, ?, ?, 'session_chair', ?, ?)",
    [$confC['id'], $certUser['id'], $certUser['full_name'], $certNumber, bin2hex(random_bytes(16))]);
$adminId = (string) $adminRow['id'];
[$e, $released] = attempt(fn () => \App\Modules\Certificates\CertificateService::releaseNow($adminId, $confC['id']));
check('releasing certificates queues the email', $e === null && ($released['released'] ?? 0) === 1, $e?->getMessage() ?? '');
$certMail = Db::pool()->first("SELECT subject, template_data FROM email_logs WHERE template_key = 'certificate_available' AND recipient_email = ? LIMIT 1", [$certUser['email']]);
$certData = is_array($certMail['template_data'] ?? null) ? $certMail['template_data'] : json_decode(json_encode($certMail['template_data'] ?? []), true);
check('it carries the certificate type and number', ($certData['certificate_type'] ?? null) === 'session chair' && ($certData['certificate_number'] ?? null) === $certNumber, json_encode($certData));
$certTemplate = Db::pool()->first("SELECT body_html FROM email_templates WHERE conference_id IS NULL AND template_key = 'certificate_available' LIMIT 1");
$rendered = \App\Email\EmailRenderer::render((string) $certTemplate['body_html'], $certData);
check('the rendered email has no unresolved placeholder', !preg_match('/\{\{\w+\}\}/', $rendered['html'] . $rendered['text'] . $certMail['subject']) && str_contains($rendered['text'], $certNumber));
proc_terminate($server);
proc_close($server);

echo "\n$passed passed, " . count($failed) . " failed\n";
exit($failed === [] ? 0 : 1);
