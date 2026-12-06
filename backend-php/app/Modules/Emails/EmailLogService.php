<?php

declare(strict_types=1);

namespace App\Modules\Emails;

use App\Core\ConflictError;
use App\Core\Json;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQuota;
use App\Email\EmailRenderer;
use App\Email\EmailSafety;
use App\Email\InlineEmail;
use App\Jobs\EmailWorker;
use App\Modules\Admin\AdminConvenors;
use App\Support\Audit;

final class EmailLogService
{
    private const PAGE_SIZE = 50;
    /** A heartbeat older than this means the worker is not running (it writes one every 30 seconds). */
    private const WORKER_STALE_SECONDS = 120;

    public static function list(array $filters, ?string $conferenceId = null): array
    {
        $conditions = [];
        $params = [];
        if ($conferenceId !== null) {
            $conditions[] = 'conference_id = ?';
            $params[] = $conferenceId;
        }
        if (isset($filters['status'])) {
            [$condition, $statusParams] = match ($filters['status']) {
                'retrying' => ["status = 'failed' AND attempts < ?", [InlineEmail::MAX_ATTEMPTS]],
                'failed_final' => ["status = 'failed' AND attempts >= ?", [InlineEmail::MAX_ATTEMPTS]],
                'waiting' => ["status = 'queued' AND error_message LIKE ?", [InlineEmail::WAITING_PREFIX . '%']],
                default => ['status = ?', [$filters['status']]],
            };
            $conditions[] = $condition;
            array_push($params, ...$statusParams);
        }
        if (isset($filters['template']) && $filters['template'] !== '') {
            $conditions[] = 'template_key = ?';
            $params[] = $filters['template'];
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $conditions[] = '(recipient_email LIKE ? OR subject LIKE ?)';
            array_push($params, $like, $like);
        }
        $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $page = $filters['page'];
        $entries = Db::query(
            "SELECT id, conference_id, recipient_email, template_key, subject, status, attempts, error_message, queued_at, sent_at,
                updated_at,
                CASE WHEN status = 'failed' AND attempts < ? THEN DATE_ADD(updated_at, INTERVAL POW(2, attempts) MINUTE) END AS next_attempt_at
            FROM email_logs $where ORDER BY queued_at DESC, id DESC LIMIT ? OFFSET ?",
            [InlineEmail::MAX_ATTEMPTS, ...$params, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE],
        );
        $total = (int) (Db::pool()->first("SELECT COUNT(*) AS n FROM email_logs $where", $params)['n'] ?? 0);
        $cutoff = EmailSafety::workerNotBefore();
        foreach ($entries as &$entry) {
            // Held: queued before the worker's start time (EMAIL_WORKER_NOT_BEFORE), so never sent automatically.
            $entry['held'] = $cutoff !== null && in_array($entry['status'], ['queued', 'failed'], true)
                && self::sqlTime($entry['queued_at']) < $cutoff;
        }
        unset($entry);
        return ['entries' => $entries, 'page' => $page, 'page_size' => self::PAGE_SIZE, 'total' => $total];
    }

    /**
     * Counts for the email page. Platform administrators also get the worker, provider and daily-limit state;
     * conference staff only see counts for their own conference.
     */
    public static function summary(?string $conferenceId = null): array
    {
        $scope = $conferenceId === null ? '' : ' WHERE conference_id = ?';
        $params = $conferenceId === null ? [] : [$conferenceId];
        $cutoff = EmailSafety::workerNotBefore();
        $waiting = InlineEmail::WAITING_PREFIX . '%';
        $max = InlineEmail::MAX_ATTEMPTS;
        $row = Db::pool()->first(
            "SELECT
                COALESCE(SUM(status = 'queued' AND (? IS NULL OR queued_at >= ?) AND (error_message IS NULL OR error_message NOT LIKE ?)), 0) AS queued,
                COALESCE(SUM(status = 'queued' AND error_message LIKE ?), 0) AS waiting,
                COALESCE(SUM(status IN ('queued', 'failed') AND ? IS NOT NULL AND queued_at < ? AND NOT (status = 'failed' AND attempts >= ?)), 0) AS held,
                COALESCE(SUM(status = 'sending'), 0) AS sending,
                COALESCE(SUM(status = 'failed' AND attempts < ?), 0) AS retrying,
                COALESCE(SUM(status = 'failed' AND attempts >= ?), 0) AS failed,
                COALESCE(SUM(status = 'sent'), 0) AS sent,
                COALESCE(SUM(status = 'delivered'), 0) AS delivered,
                COALESCE(SUM(status = 'bounced'), 0) AS bounced,
                COALESCE(SUM(status IN ('sent', 'delivered', 'bounced') AND sent_at >= DATE_SUB(NOW(3), INTERVAL 1 DAY)), 0) AS accepted_24h,
                COALESCE(SUM(status = 'failed' AND updated_at >= DATE_SUB(NOW(3), INTERVAL 1 DAY)), 0) AS failed_24h,
                TIMESTAMPDIFF(MINUTE, MIN(CASE WHEN status = 'queued' THEN queued_at END), NOW(3)) AS oldest_queued_minutes
             FROM email_logs$scope",
            [$cutoff, $cutoff, $waiting, $waiting, $cutoff, $cutoff, $max, $max, $max, ...$params],
        ) ?? [];
        $counts = [];
        foreach ($row as $key => $value) {
            $counts[$key] = $value === null ? null : (int) $value;
        }
        $result = ['counts' => $counts, 'max_attempts' => $max];
        if ($conferenceId !== null) {
            return $result;
        }
        $heartbeat = EmailWorker::lastHeartbeat();
        $workerState = match (true) {
            $heartbeat === null => 'never_seen',
            ($heartbeat['state'] ?? '') === 'stopped' => 'stopped',
            $heartbeat['age_seconds'] > self::WORKER_STALE_SECONDS => 'not_responding',
            ($heartbeat['state'] ?? '') === 'paused' => 'paused',
            default => 'running',
        };
        $waitingReason = Db::pool()->first(
            "SELECT error_message FROM email_logs WHERE status = 'queued' AND error_message LIKE ? ORDER BY updated_at DESC LIMIT 1",
            [$waiting],
        )['error_message'] ?? null;
        $providerError = $workerState === 'paused' ? ($heartbeat['provider_error'] ?? null) : null;
        if ($providerError === null && $waitingReason !== null) {
            $providerError = substr($waitingReason, strlen(InlineEmail::WAITING_PREFIX));
        }
        return $result + [
            'mode' => (string) Env::get('EMAIL_MODE'),
            'worker' => [
                'state' => $workerState,
                'seen_seconds_ago' => $heartbeat['age_seconds'] ?? null,
                'paused_until' => $workerState === 'paused' ? ($heartbeat['paused_until'] ?? null) : null,
                'last_batch_at' => $heartbeat['last_batch_at'] ?? null,
                'mode' => $heartbeat['mode'] ?? null,
                // The worker's own start time for automatic sending; older queued email is held.
                'not_before' => $heartbeat['not_before'] ?? $cutoff,
            ],
            'provider' => [
                'state' => $providerError !== null ? 'refusing' : ($counts['accepted_24h'] > 0 ? 'accepting' : 'unknown'),
                'error' => $providerError,
            ],
            'quota' => ['limit' => EmailQuota::dailyLimit(), 'remaining' => EmailQuota::sendableNow()],
        ];
    }

    /**
     * The message as it is (or was) sent, for checking layout and wording. One-time links and tokens are
     * replaced, so a preview can never be used to take over an account.
     */
    public static function preview(float $id, ?string $conferenceId): array
    {
        $row = self::find($id, $conferenceId, 'id, conference_id, template_key, subject, template_data');
        $data = $row['template_data'];
        $data = is_string($data) ? (json_decode($data, true) ?: []) : (json_decode(json_encode($data), true) ?: []);
        foreach ($data as $key => &$value) {
            if (preg_match('/(_url|_link|token)$/i', (string) $key)) {
                $value = '[link hidden in preview]';
            }
        }
        unset($value);
        $body = InlineEmail::loadBody($row['template_key'], $row['conference_id'], $data);
        if ($body === null) {
            return ['id' => (int) $row['id'], 'subject' => $row['subject'], 'html' => null, 'text' => null,
                'note' => 'The template for this email no longer exists.'];
        }
        $rendered = EmailRenderer::render($body, $data);
        return ['id' => (int) $row['id'], 'subject' => $row['subject'], 'html' => $rendered['html'], 'text' => $rendered['text'], 'note' => null];
    }

    /** @param array{ipAddress?: ?string, userAgent?: ?string} $context Audit::context() of the request, or [] from the console */
    public static function retry(string $actor, float $id, ?string $conferenceId, array $context = []): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $id, $conferenceId, $context): void {
            $conditions = ['id = ?'];
            $params = [$id];
            if ($conferenceId !== null) {
                $conditions[] = 'conference_id = ?';
                $params[] = $conferenceId;
            }
            $row = $conn->first(
                'SELECT status, recipient_email, template_key, conference_id, user_id, template_data, queued_at FROM email_logs WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1 FOR UPDATE',
                $params,
            );
            if ($row === null) throw new NotFoundError('This email log entry does not exist.');
            if ($row['status'] !== 'failed') throw new ConflictError('Only a failed email can be retried.');

            // After a final failure one-time links are removed from the log ([redacted]); resending as it is would
            // send a dead link. A convenor invitation gets a new link (platform administrators only); other
            // one-time emails must be requested again.
            $data = $row['template_data'];
            $data = is_string($data) ? (json_decode($data, true) ?: []) : (json_decode(json_encode($data), true) ?: []);
            $removed = array_keys(array_filter($data, static fn ($v, $k): bool => $v === '[redacted]'
                && preg_match('/(_url|_link|token)$/i', (string) $k) === 1, ARRAY_FILTER_USE_BOTH));
            $newLink = false;
            if ($removed !== []) {
                if ($row['template_key'] === 'convenor_invitation' && $conferenceId === null && $row['user_id'] && $row['conference_id']) {
                    $data['invite_url'] = AdminConvenors::reissueInvitation($conn, (string) $row['user_id'], (string) $row['conference_id'], $actor);
                    $conn->run('UPDATE email_logs SET template_data = ? WHERE id = ?', [Json::encode((object) $data), $id]);
                    $newLink = true;
                } else {
                    throw new ConflictError(match ($row['template_key']) {
                        'convenor_invitation' => 'Only a platform administrator can send this convenor invitation again (with a new link).',
                        'member_invitation' => 'The link in this invitation was removed after it failed. Use "Resend invitation" on the Members page instead.',
                        'password_reset' => 'The reset link in this email was removed after it failed. Ask the person to use "Forgot password" again.',
                        'email_verification' => 'The confirmation link was removed after it failed. Ask the person to request a new confirmation email.',
                        default => 'This email contained a one-time link that was removed after it failed, so it cannot be sent again as it is.',
                    });
                }
            }

            // Outside production the worker only looks at email queued after its start time. An email queued
            // earlier would wait forever after a retry, so the retry counts as queuing it again; the original
            // time is kept in the audit log.
            $cutoff = EmailSafety::workerNotBefore();
            $requeue = $cutoff !== null && self::sqlTime($row['queued_at']) < $cutoff;
            $conn->run(
                "UPDATE email_logs SET status = 'queued'" . ($requeue ? ', queued_at = NOW(3)' : '') . ' WHERE id = ?',
                [$id],
            );
            $new = ['recipient_email' => $row['recipient_email'], 'template_key' => $row['template_key']];
            if ($requeue) {
                $new['original_queued_at'] = self::sqlTime($row['queued_at']);
            }
            if ($newLink) {
                $new['new_invitation_link'] = true;   // the link itself is never written to the audit log
            }
            Audit::insert($conn, [
                'actorUserId'=>$actor,
                'conferenceId'=>$row['conference_id'],
                'action'=>'email.retry',
                'entityType'=>'email_log',
                'entityId'=>(string)(int)$id,
                'newValues'=>$new,
                ...$context,
            ]);
        });
    }

    private static function find(float $id, ?string $conferenceId, string $columns): array
    {
        $conditions = ['id = ?'];
        $params = [$id];
        if ($conferenceId !== null) {
            $conditions[] = 'conference_id = ?';
            $params[] = $conferenceId;
        }
        return Db::pool()->first("SELECT $columns FROM email_logs WHERE " . implode(' AND ', $conditions) . ' LIMIT 1', $params)
            ?? throw new NotFoundError('This email log entry does not exist.');
    }

    /** A DATETIME value from the database as 'Y-m-d H:i:s.v' in UTC, comparable with EmailSafety::workerNotBefore(). */
    private static function sqlTime(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        }
        try {
            return (new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
        } catch (\Exception) {
            return (string) $value;
        }
    }
}
