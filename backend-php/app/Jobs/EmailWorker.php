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
            $ids = array_column($conn->query(
                "SELECT id FROM email_logs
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
        foreach ($rows as $i => $row) {
            if ($shouldStop !== null && $shouldStop()) {
                Db::run("UPDATE email_logs SET status = 'queued' WHERE id IN (?) AND status = 'sending'",
                    [array_column(array_slice($rows, $i), 'id')]);
                break;
            }
            try {
                InlineEmail::processClaimed($row);
            } catch (\Throwable) {
                error_log('Email worker could not update queue row ' . $row['id'] . '.');
            }
        }
        return true;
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
