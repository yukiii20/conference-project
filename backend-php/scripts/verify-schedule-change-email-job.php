<?php

declare(strict_types=1);

use App\Core\Env;
use App\Core\Json;
use App\Db\Db;
use App\Jobs\ScheduleChangeEmails;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$run = $argv[1] ?? '';
if (preg_match('/^zp[a-z0-9]{4,15}$/D', $run) !== 1) {
    throw new InvalidArgumentException('Expected the PHP run marker from a fresh schedule contract.');
}
$env = Env::all();
if ($env['DB_NAME'] !== 'conference_cms_php_test' || $env['DB_USER'] !== 'cms_php_test'
    || !in_array($env['DB_HOST'], ['localhost', '127.0.0.1'], true) || $env['EMAIL_MODE'] !== 'console') {
    throw new RuntimeException('Refusing schedule-job verification outside the isolated PHP test database and console email mode.');
}
$db = Db::pool();
$grants = $db->pdo()->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN);
if ($db->first('SELECT DATABASE() AS db')['db'] !== 'conference_cms_php_test'
    || count($grants) !== 2 || !str_contains(implode("\n", $grants), '`conference_cms_php_test`.*')) {
    throw new RuntimeException('Isolated test database identity or grants do not match.');
}
$conference = $db->first('SELECT id FROM conferences WHERE slug = ?', ['notif-' . $run . '-open']);
if ($conference === null) {
    throw new RuntimeException('The fresh PHP schedule contract conference is required.');
}
$conferenceId = (string) $conference['id'];
$change = $db->first(
    "SELECT sc.id, sc.session_id FROM schedule_changes sc
     JOIN conference_sessions s ON s.id = sc.session_id
     WHERE sc.conference_id = ? AND sc.emailed_at IS NULL AND s.title = 'Synthetic schedule session updated'
     ORDER BY sc.id DESC LIMIT 1",
    [$conferenceId],
);
if ($change === null) {
    throw new RuntimeException('Expected one fresh, pending synthetic schedule change.');
}
$queuedBefore = (int) ($db->first(
    "SELECT COUNT(*) AS n FROM email_logs WHERE conference_id = ? AND template_key = 'audience_schedule_changed'",
    [$conferenceId],
)['n'] ?? 0);
if ($queuedBefore !== 0) {
    throw new RuntimeException('Fresh fixture already contains schedule-change email rows.');
}

$notDue = ScheduleChangeEmails::run($conferenceId);
if ($notDue !== ['conferences' => 0, 'emails' => 0]) {
    throw new RuntimeException('The job sent a change before the 15-minute batch window.');
}
$db->run('UPDATE schedule_changes SET created_at = NOW(3) - INTERVAL 16 MINUTE WHERE id = ?', [$change['id']]);
$locker = Db::connection();
try {
    $locker->begin();
    $locked = $locker->first('SELECT id FROM schedule_changes WHERE id = ? FOR UPDATE', [$change['id']]);
    if ($locked === null) {
        throw new RuntimeException('Unable to lock the fresh schedule change for the concurrency check.');
    }
    $overlap = ScheduleChangeEmails::run($conferenceId);
    if ($overlap !== ['conferences' => 1, 'emails' => 0]) {
        throw new RuntimeException('An overlapping worker did not skip the locked row.');
    }
    $locker->commit();
} catch (Throwable $e) {
    $locker->rollback();
    throw $e;
} finally {
    try {
        $locker->run('SET @app_user_id = NULL');
        Db::release($locker);
    } catch (Throwable) {
    }
}
$sent = ScheduleChangeEmails::run($conferenceId);
if ($sent !== ['conferences' => 1, 'emails' => 1]) {
    throw new RuntimeException('The due batch did not queue exactly one confirmed attendee email.');
}
$emails = $db->query(
    "SELECT recipient_email, entity_type, entity_id, template_data, status FROM email_logs
     WHERE conference_id = ? AND template_key = 'audience_schedule_changed' ORDER BY id",
    [$conferenceId],
);
$confirmed = 'contract-attendee-confirmed-' . $run . '@example.com';
if (count($emails) !== 1 || $emails[0]['recipient_email'] !== $confirmed
    || $emails[0]['entity_type'] !== 'schedule_changes' || (string) $emails[0]['entity_id'] !== (string) $change['id']
    || $emails[0]['status'] !== 'queued') {
    throw new RuntimeException('Queued recipient, entity, or queue status differs from Node behavior.');
}
$data = is_string($emails[0]['template_data'])
    ? Json::decode($emails[0]['template_data'])
    : $emails[0]['template_data'];
if (($data->programme_url ?? null) !== (string) Env::get('APP_URL') . '/portal/programme'
    || !str_contains((string) ($data->changes ?? ''), (string) $db->first('SELECT summary FROM schedule_changes WHERE id = ?', [$change['id']])['summary'])) {
    throw new RuntimeException('Queued template data does not match the expected schedule summary/link.');
}
$marked = $db->first('SELECT emailed_at IS NOT NULL AS sent FROM schedule_changes WHERE id = ?', [$change['id']]);
if ((int) $marked['sent'] !== 1) {
    throw new RuntimeException('Delivered batch change was not marked emailed.');
}
$again = ScheduleChangeEmails::run($conferenceId);
if ($again !== ['conferences' => 0, 'emails' => 0]) {
    throw new RuntimeException('A second job run queued a duplicate email.');
}

// A separate pending synthetic change proves the conference opt-out marks the batch without queueing mail.
$settings = $db->first('SELECT schedule_change_emails FROM conference_settings WHERE conference_id = ?', [$conferenceId]);
if ($settings === null) {
    throw new RuntimeException('The synthetic conference settings row is required.');
}
$db->run('UPDATE conference_settings SET schedule_change_emails = FALSE WHERE conference_id = ?', [$conferenceId]);
$db->run(
    'INSERT INTO schedule_changes (conference_id, session_id, change_kinds, summary, changed_by, created_at)
     VALUES (?, ?, JSON_ARRAY(\'room\'), \'Synthetic disabled email\', (SELECT created_by FROM conferences WHERE id = ?), NOW(3) - INTERVAL 16 MINUTE)',
    [$conferenceId, $change['session_id'], $conferenceId],
);
$disabled = ScheduleChangeEmails::run($conferenceId);
$pending = (int) ($db->first(
    'SELECT COUNT(*) AS n FROM schedule_changes WHERE conference_id = ? AND emailed_at IS NULL',
    [$conferenceId],
)['n'] ?? -1);
$queuedAfterDisabled = (int) ($db->first(
    "SELECT COUNT(*) AS n FROM email_logs WHERE conference_id = ? AND template_key = 'audience_schedule_changed'",
    [$conferenceId],
)['n'] ?? -1);
if ($disabled !== ['conferences' => 1, 'emails' => 0] || $pending !== 0 || $queuedAfterDisabled !== 1) {
    throw new RuntimeException('Disabled schedule-change emails must mark due rows without queuing mail.');
}

echo "Schedule-change email job passed: 15-minute delay, confirmed-recipient filtering, template/effect checks, idempotency, and disabled-setting behavior.\n";
