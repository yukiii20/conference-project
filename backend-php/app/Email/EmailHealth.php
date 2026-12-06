<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;
use App\Db\Db;
use GuzzleHttp\Exception\TransferException;

/** Read-only checks behind `artisan emails:check`, and the single message behind `artisan emails:test`. */
final class EmailHealth
{
    public const TEST_TEMPLATE_KEY = 'email_test';
    public const TEST_BODY = '<p>This is a test message from Conference CMS.</p><p>If you can read it, email delivery works. Requested at {{requested_at}}.</p>';
    private const FREE_MAIL = ['gmail.com', 'googlemail.com', 'yahoo.com', 'outlook.com', 'hotmail.com', 'live.com', 'icloud.com'];

    /** @return list<array{0: string, 1: string, 2: string}> [ok|info|WARN|FAIL, label, detail] */
    public static function report(bool $askProvider, bool $requireTest): array
    {
        $mode = (string) Env::get('EMAIL_MODE');
        $out = [];
        $db = (string) (Db::pool()->first('SELECT DATABASE() AS db')['db'] ?? '');
        $out[] = [EmailSafety::databaseMayDeliver() ? 'ok' : 'WARN', 'database',
            $db . (EmailSafety::databaseMayDeliver() ? ' may send real email' : ' can never send real email')];
        $out[] = [$mode === 'console' ? 'WARN' : 'ok', 'mode', $mode === 'console' ? 'console: nothing is sent' : $mode];
        $out[] = [Env::get('MAIL_FROM') ? 'ok' : 'WARN', 'sender', (string) (Env::get('MAIL_FROM') ?: 'MAIL_FROM is not set')];
        $allowed = count(Env::get('EMAIL_ALLOWED_RECIPIENTS') ?? []);
        if (EmailSafety::openDelivery()) {
            $out[] = ['ok', 'recipients', 'open: any real address (reserved test domains such as example.com are refused)'
                . ($allowed > 0 ? "; limited to $allowed EMAIL_ALLOWED_RECIPIENTS entr" . ($allowed === 1 ? 'y' : 'ies') : '')];
        } elseif (!Env::isProduction()) {
            $out[] = [$allowed > 0 ? 'ok' : 'WARN', 'approved', $allowed > 0 ? "$allowed recipient entr" . ($allowed === 1 ? 'y' : 'ies') . ' (allow-list; everyone else is blocked)' : 'EMAIL_ALLOWED_RECIPIENTS is empty: nobody can receive email'];
        }
        $host = (string) parse_url((string) Env::get('APP_URL'), PHP_URL_HOST);
        $local = $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1';
        $out[] = [$local ? 'info' : 'ok', 'links', $local ? "point to $host: they open only on this computer" : "point to $host"];
        // The worker's own heartbeat (Docker and XAMPP alike); without one, fall back to the XAMPP start setting.
        $beat = \App\Jobs\EmailWorker::lastHeartbeat();
        if ($beat !== null && ($beat['state'] ?? '') !== 'stopped' && $beat['age_seconds'] <= 120) {
            $paused = ($beat['state'] ?? '') === 'paused';
            $out[] = [$paused ? 'WARN' : 'ok', 'worker', ($paused ? 'paused, provider refused: ' . ($beat['provider_error'] ?? '') : 'running')
                . " (heartbeat {$beat['age_seconds']} s ago, sends email queued from " . ($beat['not_before'] ?? 'any time') . ')'];
        } elseif (Env::raw('CMS_EMAIL_WORKER') === 'on') {
            $out[] = ['info', 'worker', 'XAMPP setting on (status-cms.bat shows whether it is running)'];
        } else {
            $out[] = [EmailSafety::workerEnabled() ? 'WARN' : 'info', 'worker', ($beat === null ? 'no heartbeat yet' : "last seen {$beat['age_seconds']} s ago ({$beat['state']})") . ': queued email waits'];
        }

        $q = Db::pool()->first(
            "SELECT COALESCE(SUM(status = 'queued'), 0) AS queued,
                    COALESCE(SUM(status = 'sending' AND updated_at < DATE_SUB(NOW(3), INTERVAL 10 MINUTE)), 0) AS stuck,
                    COALESCE(SUM(status = 'failed' AND updated_at >= DATE_SUB(NOW(3), INTERVAL 1 DAY)), 0) AS failed
             FROM email_logs WHERE status IN ('queued','sending','failed')",
        );
        $bad = (int) $q['stuck'] + (int) $q['failed'] > 0;
        $out[] = [$bad ? 'WARN' : 'ok', 'queue', "{$q['queued']} queued, {$q['stuck']} stuck, {$q['failed']} failed in 24 h"];
        $out[] = ['info', 'daily limit', EmailQuota::sendableNow() . ' of ' . EmailQuota::dailyLimit() . ' still available today (UTC)'];
        foreach (Db::query("SELECT error_message, COUNT(*) AS n FROM email_logs WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(3), INTERVAL 1 DAY)
            GROUP BY error_message ORDER BY n DESC LIMIT 3") as $row) {
            $out[] = ['info', 'recent failure', "{$row['n']} x " . mb_substr((string) $row['error_message'], 0, 160)];
        }
        if ($requireTest) {
            $sent = Db::pool()->first("SELECT COUNT(*) AS n FROM email_logs WHERE template_key = ? AND status IN ('sent','delivered') AND provider_message_id IS NOT NULL", [self::TEST_TEMPLATE_KEY]);
            $out[] = (int) $sent['n'] > 0 ? ['ok', 'test email', 'accepted by the provider'] : ['FAIL', 'test email', 'none sent yet: run artisan emails:test first'];
        }
        return $askProvider ? [...$out, ...self::provider($mode)] : $out;
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private static function provider(string $mode): array
    {
        if ($mode !== 'brevo') {
            return [['info', 'provider', 'only Brevo (EMAIL_MODE=brevo) can be checked without sending']];
        }
        try {
            $client = EmailDelivery::brevoClient();
            $account = $client->get('account');
            if ($account->getStatusCode() !== 200) {
                return [['FAIL', 'Brevo key', EmailDelivery::brevoError($account->getStatusCode(), (string) $account->getBody())->getMessage()]];
            }
            $out = [['ok', 'Brevo key', 'accepted']];
            $response = $client->get('senders');
            $senders = json_decode((string) $response->getBody(), true)['senders'] ?? null;
        } catch (TransferException $e) {
            return [['FAIL', 'Brevo', 'could not be reached' . (EmailDelivery::certificateHint($e) ?: '; check the internet connection')]];
        }
        $from = strtolower(\Symfony\Component\Mime\Address::create((string) Env::get('MAIL_FROM'))->getAddress());
        $match = null;
        foreach (is_array($senders) ? $senders : [] as $sender) {
            if (strtolower((string) ($sender['email'] ?? '')) === $from) {
                $match = $sender;
            }
        }
        $out[] = match (true) {
            $match === null => ['FAIL', 'Brevo sender', "$from is not a sender in this Brevo account"],
            ($match['active'] ?? false) !== true => ['FAIL', 'Brevo sender', "$from is not verified in Brevo yet"],
            default => ['ok', 'Brevo sender', "$from is verified"],
        };
        if (in_array(substr($from, (int) strrpos($from, '@') + 1), self::FREE_MAIL, true)) {
            $out[] = ['WARN', 'sender domain', 'free-mail address: Brevo may replace it and messages may land in spam; use your own domain for a real event'];
        }
        return $out;
    }

    /** @return array{status: string, error_message: ?string} */
    public static function sendTest(string $to): array
    {
        $id = EmailQueue::queue(Db::pool(), [
            'userId' => null, 'recipientEmail' => $to, 'templateKey' => self::TEST_TEMPLATE_KEY,
            'subject' => 'Conference CMS test email', 'templateData' => ['requested_at' => gmdate('j F Y, H:i') . ' UTC'],
        ]);
        $result = InlineEmail::sendQueued($id);
        if ($result['status'] === 'queued') {
            // A test message must not wait and go out later by itself (e.g. once the provider accepts again).
            Db::run("UPDATE email_logs SET status = 'failed', attempts = ? WHERE id = ? AND status = 'queued'", [InlineEmail::MAX_ATTEMPTS, $id]);
            return ['status' => 'failed', 'error_message' => $result['error_message'] ?? 'Not sent.'];
        }
        return $result;
    }
}
