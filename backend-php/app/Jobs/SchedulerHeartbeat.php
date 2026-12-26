<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Db\Db;

/**
 * Proof that the scheduler runs: written once a minute by the scheduler (bootstrap/app.php), read by
 * `deploy/production/cms.sh health` (alert when older than 3 minutes). Same storage as the e-mail worker's heartbeat
 * (platform_settings, one row, no schema change); settings are only ever read by exact key, so no API shows it.
 * Contains only the time, the host name and the process id.
 */
final class SchedulerHeartbeat
{
    public const STATUS_KEY = 'scheduler_status';

    public static function beat(): void
    {
        $value = \App\Core\Json::encode((object) ['at' => gmdate('Y-m-d\TH:i:s\Z'), 'host' => gethostname() ?: 'unknown', 'pid' => getmypid()]);
        try {
            Db::run(
                'INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW(3)',
                [self::STATUS_KEY, $value],
            );
        } catch (\Throwable) {
            // Monitoring only: a failed write must never stop the other scheduled jobs.
        }
    }
}
