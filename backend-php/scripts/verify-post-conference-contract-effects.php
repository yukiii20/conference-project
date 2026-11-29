<?php

declare(strict_types=1);

use App\Core\Env;
use App\Db\Db;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$markers = array_slice($argv, 1);
if (count($markers) !== 2 || array_filter($markers, static fn ($m) => preg_match('/^z[np][a-z0-9]{4,15}$/D', $m) !== 1)) {
    throw new InvalidArgumentException('Provide the two synthetic contract markers (Node and PHP).');
}
$env = Env::all();
if (($env['DB_NAME'] ?? null) !== 'conference_cms_php_test' || ($env['DB_USER'] ?? null) !== 'cms_php_test'
    || !in_array($env['DB_HOST'] ?? null, ['localhost', '127.0.0.1'], true)) {
    throw new RuntimeException('Refusing verification outside the isolated loopback PHP test database.');
}
$db = Db::pool();
$identity = $db->first('SELECT DATABASE() AS db, CURRENT_USER() AS principal');
if (($identity['db'] ?? null) !== 'conference_cms_php_test' || !str_starts_with((string) ($identity['principal'] ?? ''), 'cms_php_test@')) {
    throw new RuntimeException('Connected database identity is not the approved restricted test principal.');
}
foreach ($markers as $marker) {
    $slug = 'notif-' . $marker . '-open';
    $conf = $db->first('SELECT id FROM conferences WHERE slug = ? AND deleted_at IS NULL', [$slug]);
    if ($conf === null) throw new RuntimeException("Synthetic conference {$slug} is absent.");
    $conference = (string) $conf['id'];
    $emails = $db->query("SELECT id,created_by,recipient_count FROM bulk_emails WHERE conference_id=? AND kind='post_conference' AND status='sent' ORDER BY created_at,id", [$conference]);
    if (count($emails) !== 2) throw new RuntimeException("Expected two successful repeatable post-conference sends for {$marker}.");
    foreach ($emails as $email) {
        if ((int) $email['recipient_count'] !== 2) throw new RuntimeException("A send did not retain its two-recipient count for {$marker}.");
        $recipients = $db->query('SELECT ber.email_log_id,el.status FROM bulk_email_recipients ber LEFT JOIN email_logs el ON el.id=ber.email_log_id WHERE ber.bulk_email_id=? ORDER BY ber.recipient_email', [$email['id']]);
        if (count($recipients) !== 2 || array_filter($recipients, static fn ($r) => $r['email_log_id'] === null || !in_array($r['status'], ['queued', 'sending', 'sent'], true))) {
            throw new RuntimeException("Recipient and locally queued email effects differ for {$marker}.");
        }
        $audit = $db->query("SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='bulk_emails' AND entity_id=? ORDER BY id", [$conference, $email['id']]);
        if (array_column($audit, 'action') !== ['bulk_email.draft_save', 'post_conference_email.send', 'bulk_email.send']) {
            throw new RuntimeException("Draft, post-conference and send audit sequence differs for {$marker}.");
        }
        foreach ($audit as $row) if ((string) $row['actor_user_id'] !== (string) $email['created_by']) throw new RuntimeException("Audit actor does not own the synthetic send for {$marker}.");
    }
    $failed = $db->first("SELECT entity_id FROM audit_logs WHERE conference_id=? AND action='post_conference_email.send' ORDER BY id DESC LIMIT 1", [$conference]);
    if ($failed === null || $db->first('SELECT id FROM bulk_emails WHERE id=?', [$failed['entity_id']]) !== null) throw new RuntimeException("Failed empty-recipient send left a draft for {$marker}.");
    $failureAudit = $db->query("SELECT action,actor_user_id FROM audit_logs WHERE conference_id=? AND entity_type='bulk_emails' AND entity_id=? ORDER BY id", [$conference, $failed['entity_id']]);
    if (array_column($failureAudit, 'action') !== ['bulk_email.draft_save', 'post_conference_email.send', 'bulk_email.draft_delete']) throw new RuntimeException("Failed send cleanup/audit sequence differs for {$marker}.");
}
Db::closeAll();
echo "Both fixture sends have repeat-send history, recipient records, local queue rows, matching actor audits and no surviving draft after empty-recipient failure.\n";
