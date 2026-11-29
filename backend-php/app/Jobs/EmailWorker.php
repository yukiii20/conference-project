<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Db\Connection;
use App\Db\Db;
use App\Email\InlineEmail;

final class EmailWorker
{
    private const BATCH_SIZE = 20;
    private const STUCK_SENDING_MINUTES = 10;

    public static function recover(?string $conference = null): void
    {
        $filter = $conference === null ? '' : ' AND conference_id = ?';
        Db::run(
            "UPDATE email_logs SET status = 'queued'
             WHERE status = 'sending' AND updated_at < DATE_SUB(NOW(3), INTERVAL ? MINUTE)$filter",
            $conference === null ? [self::STUCK_SENDING_MINUTES] : [self::STUCK_SENDING_MINUTES, $conference],
        );
    }

    public static function run(?string $conference = null): void
    {
        $ids = Db::tx(null, static function (Connection $conn) use ($conference): array {
            $filter = $conference === null ? '' : ' AND conference_id = ?';
            $params = $conference === null
                ? [InlineEmail::MAX_ATTEMPTS, self::BATCH_SIZE]
                : [InlineEmail::MAX_ATTEMPTS, $conference, self::BATCH_SIZE];
            $ids = array_column($conn->query(
                "SELECT id FROM email_logs
                 WHERE (status = 'queued'
                    OR (status = 'failed' AND attempts < ?
                        AND updated_at < DATE_SUB(NOW(3), INTERVAL POW(2, attempts) MINUTE)))$filter
                 ORDER BY queued_at LIMIT ? FOR UPDATE SKIP LOCKED",
                $params,
            ), 'id');
            if ($ids !== []) {
                $conn->run("UPDATE email_logs SET status = 'sending' WHERE id IN (?)", [$ids]);
            }
            return $ids;
        });
        if ($ids === []) {
            return;
        }
        $rows = Db::query(
            'SELECT id, conference_id, recipient_email, template_key, subject, template_data, attempts
             FROM email_logs WHERE id IN (?)',
            [$ids],
        );
        foreach ($rows as $row) {
            try {
                InlineEmail::processClaimed($row);
            } catch (\Throwable) {
                error_log('Email worker could not update queue row ' . $row['id'] . '.');
            }
        }
    }
}
