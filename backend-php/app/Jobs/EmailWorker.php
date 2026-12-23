<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Db\Connection;
use App\Db\Db;
use App\Core\Env;
use App\Email\EmailQuota;
use App\Email\EmailSafety;
use App\Email\InlineEmail;

/**
 * Claims and delivers queued email in batches. Every entry point (artisan emails:work, the
 * internal tick, the scheduler's recovery job) goes through run()/recover(), which refuse to touch
 * the queue unless EmailSafety::workerEnabled(); outside production they only see rows queued at
 * or after EMAIL_WORKER_NOT_BEFORE.
 */
final class EmailWorker
{
    private const BATCH_SIZE = 20;
    private const STUCK_SENDING_MINUTES = 10;

    /** @return bool whether the worker was allowed to run */
    public static function recover(?string $conference = null): bool
    {
        if (!EmailSafety::workerEnabled()) {
            return false;
        }
        [$scope, $scopeParams] = self::scope($conference);
        Db::run(
            "UPDATE email_logs SET status = 'queued'
             WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(3), INTERVAL ? MINUTE)$scope",
            [self::STUCK_SENDING_MINUTES, ...$scopeParams],
        );
        return true;
    }

    /** Created by the stop scripts to ask a running worker to finish its current message and exit. */
    public static function stopFile(): string
    {
        return storage_path('framework/email-worker.stop');
    }

    /**
     * @param (callable(): bool)|null $shouldStop checked between messages; unsent claimed rows go back to the queue
     * @return bool whether the worker was allowed to run
     */
    public static function run(?string $conference = null, ?callable $shouldStop = null): bool
    {
        if (!EmailSafety::workerEnabled()) {
            return false;
        }
        [$scope, $scopeParams] = self::scope($conference);
        // Claimed and loaded in one transaction: if the database connection fails, the rows stay queued
        // instead of waiting for recover() as "sending".
        $rows = Db::tx(null, static function (Connection $conn) use ($scope, $scopeParams): array {
            // Workers claim one after the other, or each would see the same remaining daily allowance.
            $conn->first('SELECT id FROM email_templates ORDER BY id LIMIT 1 FOR UPDATE');
            // FORCE INDEX: without it MySQL may walk email_logs_queued_idx in date order past every sent row (DBE-5,
            // measured 2026-12-23 at 220k rows: 182 ms and 407k row locks per poll, vs 5.7 ms and 4k locks; same rows).
            $ids = array_column($conn->query(
                "SELECT id FROM email_logs FORCE INDEX (email_logs_queue_idx)
                 WHERE (status = 'queued'
                    OR (status = 'failed' AND attempts < ?
                        AND updated_at < DATE_SUB(NOW(3), INTERVAL POW(2, attempts) MINUTE)))$scope
                 ORDER BY queued_at LIMIT ? FOR UPDATE SKIP LOCKED",
                [InlineEmail::MAX_ATTEMPTS, ...$scopeParams, self::BATCH_SIZE],
            ), 'id');
            if ($ids !== [] && Env::get('EMAIL_MODE') !== 'console') {
                // Never send past the provider's daily cap; the rest stays queued for the next UTC day.
                $ids = array_slice($ids, 0, EmailQuota::sendableNow($conn));
            }
            if ($ids === []) {
                return [];
            }
            $conn->run("UPDATE email_logs SET status = 'sending' WHERE id IN (?)", [$ids]);
            return $conn->query(
                'SELECT id, conference_id, recipient_email, template_key, subject, template_data, attempts
                 FROM email_logs WHERE id IN (?)',
                [$ids],
            );
        });
        self::$providerRefusal = null;
        foreach ($rows as $i => $row) {
            if ($shouldStop !== null && $shouldStop()) {
                self::release(array_slice($rows, $i));
                break;
            }
            try {
                $refusal = InlineEmail::processClaimed($row);
            } catch (\Throwable) {
                error_log('Email worker could not update queue row ' . $row['id'] . '.');
                continue;
            }
            if ($refusal !== null) {
                // The provider refuses every message right now (IP, key, credits, outage): asking again for each
                // remaining row would only use up the provider's patience. They go back to the queue untouched.
                self::$providerRefusal = $refusal->getMessage();
                self::release(array_slice($rows, $i + 1));
                break;
            }
        }
        return true;
    }

    /** Set by run() when the provider refused the whole account; the long-running worker then pauses. */
    public static ?string $providerRefusal = null;

    /** @param list<array{id: int|string}> $rows claimed rows that were not attempted */
    private static function release(array $rows): void
    {
        if ($rows !== []) {
            Db::run("UPDATE email_logs SET status = 'queued' WHERE id IN (?) AND status = 'sending'", [array_column($rows, 'id')]);
        }
    }

    public const STATUS_KEY = 'email_worker_status';

    /**
     * Heartbeat of the long-running worker, shared by every copy of the application through the database
     * (platform_settings; no schema change). Read by EmailLogService::summary and the monitoring dashboard.
     * Never contains message contents, addresses or credentials.
     * @param array{state: string, paused_until?: ?string, provider_error?: ?string, last_batch_at?: ?string} $status
     */
    public static function heartbeat(array $status): void
    {
        $status += ['host' => gethostname() ?: 'unknown', 'pid' => getmypid(), 'mode' => (string) Env::get('EMAIL_MODE'),
            'not_before' => EmailSafety::workerNotBefore(), 'at' => gmdate('Y-m-d\TH:i:s\Z')];
        try {
            Db::run(
                'INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW(3)',
                [self::STATUS_KEY, \App\Core\Json::encode((object) $status)],
            );
        } catch (\Throwable) {
            // Monitoring only: never stop sending because the heartbeat could not be written.
        }
    }

    /** @return array<string, mixed>|null the last heartbeat plus its age in seconds */
    public static function lastHeartbeat(): ?array
    {
        $row = Db::pool()->first(
            'SELECT setting_value, TIMESTAMPDIFF(SECOND, updated_at, NOW(3)) AS age FROM platform_settings WHERE setting_key = ? LIMIT 1',
            [self::STATUS_KEY],
        );
        if ($row === null) {
            return null;
        }
        $value = is_string($row['setting_value']) ? json_decode($row['setting_value'], true) : (array) $row['setting_value'];
        return (is_array($value) ? $value : []) + ['age_seconds' => (int) $row['age']];
    }

    /** @return array{0: string, 1: list<mixed>} extra WHERE clause and its parameters */
    private static function scope(?string $conference): array
    {
        $sql = '';
        $params = [];
        $notBefore = EmailSafety::workerNotBefore();
        if ($notBefore !== null) {
            $sql .= ' AND queued_at >= ?';
            $params[] = $notBefore;
        }
        if ($conference !== null) {
            $sql .= ' AND conference_id = ?';
            $params[] = $conference;
        }
        return [$sql, $params];
    }
}
