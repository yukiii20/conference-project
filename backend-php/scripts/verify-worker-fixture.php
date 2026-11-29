<?php

declare(strict_types=1);

use App\Core\Env;
use App\Core\Json;
use App\Db\Connection;
use App\Db\Db;
use App\Jobs\EmailWorker;
use App\Jobs\SessionCleanup;
use App\Modules\Reviews\ReviewService;
use App\Support\Crypto;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = $argv[1] ?? '';
if (preg_match('/^zp[a-z0-9]{4,15}$/D', $marker) !== 1) {
    throw new InvalidArgumentException('Pass a fresh PHP fixture marker.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true) || $env['EMAIL_MODE'] !== 'console') {
    throw new RuntimeException('Expected isolated loopback database and console delivery mode.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($identity['db'] !== 'conference_cms_php_test' || !str_starts_with($identity['principal'], 'cms_php_test@')
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Unexpected connection identity or grants.');
}
$require = static function (bool $condition, string $case): void {
    if (!$condition) {
        throw new RuntimeException("Worker fixture failed: $case");
    }
};
$email = "contract-attendee-confirmed-$marker@example.com";
$fixture = $db->first(
    "SELECT c.id conference_id, u.id user_id FROM conferences c JOIN conference_members m ON m.conference_id = c.id
     JOIN users u ON u.id = m.user_id WHERE c.slug = ? AND c.code = ? AND u.email = ? AND m.role_code = 'attendee'",
    ["notif-$marker-open", strtoupper($marker . 'o'), $email],
);
$require($fixture !== null, 'marker ownership');
$conference = $fixture['conference_id'];
$user = $fixture['user_id'];
$require($db->first('SELECT 1 FROM email_logs WHERE conference_id = ? LIMIT 1', [$conference]) === null, 'empty fixture queue');
$require($db->first('SELECT 1 FROM auth_sessions WHERE user_id = ? LIMIT 1', [$user]) === null, 'empty fixture sessions');
$require($db->first('SELECT 1 FROM auth_tokens WHERE user_id = ? LIMIT 1', [$user]) === null, 'empty fixture tokens');
$template = $db->first("SELECT template_key FROM email_templates WHERE conference_id IS NULL AND is_active = TRUE AND template_key = 'password_reset'");
$require($template !== null, 'active reference template');

[$messages, $sessions, $tokens] = Db::tx(null, static function (Connection $conn) use ($conference, $user, $email, $template): array {
    $messages = [];
    $data = Json::encode(['full_name' => 'Synthetic fixture', 'reset_url' => 'https://example.invalid/reset-fixture']);
    foreach ([
        'stale' => ['sending', 0, '-11 minutes', $template['template_key']],
        'retry' => ['failed', 2, '-5 minutes', $template['template_key']],
        'deferred' => ['failed', 2, '-1 minute', $template['template_key']],
        'missing' => ['queued', 0, '-1 minute', 'migration_fixture_unavailable'],
    ] as $case => [$status, $attempts, $age, $key]) {
        $messages[$case] = $conn->run(
            'INSERT INTO email_logs (conference_id, user_id, recipient_email, template_key, subject, template_data, status, attempts, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$conference, $user, $email, $key, 'Synthetic worker ' . $case, $data, $status, $attempts, Crypto::now()->modify($age)],
        )->insertId;
    }
    $sessions = [];
    foreach (['expired' => ['-1 hour', null], 'revoked' => ['+1 hour', Crypto::now()], 'active' => ['+1 hour', null]]
        as $case => [$expiry, $revoked]) {
        $hash = Crypto::sha256(Crypto::generateToken());
        $conn->run(
            'INSERT INTO auth_sessions (user_id, token_hash, conference_id, expires_at, revoked_at) VALUES (?, ?, ?, ?, ?)',
            [$user, $hash, $conference, Crypto::now()->modify($expiry), $revoked],
        );
        $sessions[$case] = $hash;
    }
    $tokens = [];
    foreach (['expired' => ['-1 hour', null], 'used' => ['+1 hour', Crypto::now()], 'active' => ['+1 hour', null]]
        as $case => [$expiry, $used]) {
        $hash = Crypto::sha256(Crypto::generateToken());
        $conn->run(
            "INSERT INTO auth_tokens (user_id, token_hash, purpose, expires_at, used_at) VALUES (?, ?, 'password_reset', ?, ?)",
            [$user, $hash, Crypto::now()->modify($expiry), $used],
        );
        $tokens[$case] = $hash;
    }
    return [$messages, $sessions, $tokens];
});
$message = static fn (string $case) => $db->first(
    'SELECT status, attempts, template_data FROM email_logs WHERE conference_id = ? AND user_id = ? AND id = ?',
    [$conference, $user, $messages[$case]],
);
EmailWorker::recover($conference);
$require($message('stale')['status'] === 'queued', 'stale sending row recovered');
$locker = Db::connection();
try {
    $locker->begin();
    $locked = $locker->first('SELECT id FROM email_logs WHERE id = ? AND conference_id = ? AND user_id = ? FOR UPDATE',
        [$messages['stale'], $conference, $user]);
    $require($locked !== null, 'owned queue row locked for overlap');
    EmailWorker::run($conference);
    $require($message('stale')['status'] === 'queued', 'parallel claim skips held row');
} finally {
    $locker->rollback();
    Db::release($locker);
}
EmailWorker::run($conference);
EmailWorker::run($conference);
foreach (['stale', 'retry'] as $case) {
    $row = $message($case);
    $require($row['status'] === 'sent' && $row['template_data']->reset_url === '[redacted]', "$case delivered via console and redacted");
}
$require($message('deferred')['status'] === 'failed' && (int) $message('deferred')['attempts'] === 2, 'backoff respected');
$require($message('missing')['status'] === 'failed' && (int) $message('missing')['attempts'] === 5, 'missing template terminal');

SessionCleanup::run($user);
SessionCleanup::run($user);
$storedSessions = $db->query('SELECT token_hash FROM auth_sessions WHERE user_id = ?', [$user]);
$storedTokens = $db->query('SELECT token_hash FROM auth_tokens WHERE user_id = ?', [$user]);
$require(array_column($storedSessions, 'token_hash') === [$sessions['active']], 'only active synthetic session remains');
$require(array_column($storedTokens, 'token_hash') === [$tokens['active']], 'only active synthetic auth token remains');
echo "Scoped console worker recovery, overlap, retry, redaction, and session/token cleanup passed.", PHP_EOL;

if (in_array('--review-reminders', $argv, true)) {
    $submission = $db->first('SELECT id, created_by, current_round FROM submissions WHERE conference_id = ? AND title = ?',
        [$conference, 'Contract Schedule Paper Fixture']);
    $require($submission !== null, 'fresh marker-owned review submission');
    $require($db->first('SELECT 1 FROM review_assignments WHERE conference_id = ? LIMIT 1', [$conference]) === null,
        'empty fixture assignments');
    $reviewers = Db::tx(null, static function (Connection $conn) use ($conference, $submission, $marker): array {
        $conn->run('UPDATE conference_settings SET review_reminders_enabled = TRUE,
            review_reminder_days_before = JSON_ARRAY(1, 3), review_overdue_reminder_enabled = TRUE WHERE conference_id = ?', [$conference]);
        $fixtureReviewers = [];
        foreach (['before' => '+20 hours', 'overdue' => '-2 hours', 'too-early' => '+4 days'] as $case => $when) {
            $address = "migration-$case-$marker@example.invalid";
            $conn->run('INSERT INTO users (email, full_name) VALUES (?, ?)', [$address, 'Synthetic review recipient']);
            $reviewer = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$address])['id'];
            $conn->run("INSERT INTO conference_members (conference_id, user_id, role_code) VALUES (?, ?, 'reviewer')", [$conference, $reviewer]);
            $conn->run('INSERT INTO review_assignments (conference_id, submission_id, reviewer_id, round, assigned_by, due_at)
                VALUES (?, ?, ?, ?, ?, ?)',
                [$conference, $submission['id'], $reviewer, $submission['current_round'], $submission['created_by'], Crypto::now()->modify($when)]);
            $fixtureReviewers[$case] = $reviewer;
        }
        return $fixtureReviewers;
    });
    ReviewService::sendDueReminders($conference);
    ReviewService::sendDueReminders($conference);
    $reminderRows = $db->query('SELECT r.kind, a.reviewer_id, r.triggered_by FROM review_reminders r
        JOIN review_assignments a ON a.id = r.assignment_id WHERE a.conference_id = ?', [$conference]);
    $byReviewer = [];
    foreach ($reminderRows as $reminder) {
        $require($reminder['triggered_by'] === null, 'automatic reminder has no acting user');
        $byReviewer[$reminder['reviewer_id']][] = $reminder['kind'];
    }
    $before = $byReviewer[$reviewers['before']] ?? [];
    sort($before);
    $require($before === ['before_1','before_3'] && ($byReviewer[$reviewers['overdue']] ?? []) === ['overdue']
        && !isset($byReviewer[$reviewers['too-early']]) && count($reminderRows) === 3, 'due thresholds and repeat deduplication');
    $queued = $db->query("SELECT template_key, COUNT(*) AS count FROM email_logs
        WHERE conference_id = ? AND entity_type = 'review_assignments' AND status = 'queued' GROUP BY template_key", [$conference]);
    $counts = array_map('intval', array_column($queued, 'count', 'template_key'));
    ksort($counts);
    $require($counts === ['review_overdue' => 1, 'review_reminder' => 2], 'one queued email for each deduplicated reminder');
    echo "Scoped automatic review reminder thresholds and queue deduplication passed.", PHP_EOL;
}
