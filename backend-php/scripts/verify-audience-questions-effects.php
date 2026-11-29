<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$marker = $argv[1] ?? '';
if (preg_match('/^[a-z0-9]{3,9}$/i', $marker) !== 1) throw new InvalidArgumentException('Provide the exact synthetic fixture marker.');
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test' || !in_array($env['DB_HOST'] ?? null, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Refusing verification outside the restricted loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('The connected database is not the approved isolated test database.');
}
$convenor = $db->first("SELECT id FROM users WHERE email = 'e2e-convenor@example.com' LIMIT 1");
if ($convenor === null) throw new RuntimeException('Synthetic convenor identity is absent.');

foreach (['zn', 'zp'] as $backend) {
    $run = $backend . $marker . '0';
    $conference = $db->first('SELECT id FROM conferences WHERE slug = ? LIMIT 1', ['qa-' . $run]);
    if ($conference === null) throw new RuntimeException("Synthetic conference qa-{$run} is absent.");
    $conferenceId = (string) $conference['id'];
    $attendee = $db->first('SELECT id FROM users WHERE email = ? LIMIT 1', ['qa-a-' . $run . '@example.test']);
    $session = $db->first('SELECT id FROM conference_sessions WHERE conference_id = ? AND title = ? LIMIT 1', [$conferenceId, 'Synthetic Q&A Live ' . $run]);
    if ($attendee === null || $session === null) throw new RuntimeException("Synthetic Q&A identities for {$run} are incomplete.");
    $questions = $db->query(
        'SELECT id, body, user_id, is_anonymous, status, vote_count, moderated_by FROM session_questions WHERE conference_id = ? AND session_id = ? ORDER BY body',
        [$conferenceId, $session['id']],
    );
    if (count($questions) !== 3) throw new RuntimeException("Expected exactly three uniquely attributable questions for {$run}.");
    $byBody = [];
    foreach ($questions as $question) $byBody[(string) $question['body']] = $question;
    $asked = $byBody['Main finding?'] ?? null;
    $target = $byBody['Synthetic vote target'] ?? null;
    $hidden = $byBody['Synthetic hidden target'] ?? null;
    if ($asked === null || (string) $asked['user_id'] !== (string) $attendee['id'] || !(bool) $asked['is_anonymous'] || $asked['status'] !== 'visible') {
        throw new RuntimeException("Sanitized anonymous attendee question state differs for {$run}.");
    }
    if ($target === null || $target['status'] !== 'deleted' || (int) $target['vote_count'] !== 0 || (string) $target['moderated_by'] !== (string) $convenor['id']) {
        throw new RuntimeException("Vote removal or moderated deletion state differs for {$run}.");
    }
    if ($hidden === null || $hidden['status'] !== 'hidden') throw new RuntimeException("Hidden question visibility state changed for {$run}.");
    $vote = $db->first('SELECT 1 AS present FROM session_question_votes WHERE question_id = ? AND user_id = ? LIMIT 1', [$target['id'], $attendee['id']]);
    if ($vote !== null) throw new RuntimeException("Vote removal left a vote row for {$run}.");
    $audit = $db->query(
        "SELECT action, actor_user_id, old_values, new_values FROM audit_logs WHERE conference_id = ? AND entity_type = 'session_questions' AND entity_id = ? ORDER BY id",
        [$conferenceId, $target['id']],
    );
    if (count($audit) !== 2 || array_column($audit, 'action') !== ['qa.question_moderated', 'qa.question_deleted']) {
        throw new RuntimeException("Expected exactly one moderation and one deletion audit for {$run}.");
    }
    foreach ($audit as $row) if ((string) $row['actor_user_id'] !== (string) $convenor['id']) throw new RuntimeException("Audit actor differs for {$run}.");
}

Db::closeAll();
echo "Q&A mutation database effects match both synthetic Node and PHP fixtures; moderation audit is actor-attributed and vote removal is idempotent.\n";
