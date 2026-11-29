<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Env;
use App\Db\Db;
use App\Storage\Storage;
use App\Support\Crypto;

final class AdminDashboard
{
    public static function get(): array
    {
        $counts = Db::pool()->first(
            "SELECT
                (SELECT COUNT(*) FROM conferences WHERE deleted_at IS NOT NULL) AS archived_conferences,
                (SELECT COUNT(*) FROM users) AS total_users,
                (SELECT COUNT(*) FROM users WHERE status = 'suspended') AS suspended_users,
                (SELECT COUNT(*) FROM role_requests WHERE status = 'pending') AS pending_role_requests,
                (SELECT COUNT(*) FROM submissions WHERE deleted_at IS NULL) AS total_submissions,
                (SELECT COUNT(*) FROM registrations WHERE active_flag = 1) AS active_registrations",
        );
        return ['conferences_by_status' => Db::query('SELECT status, COUNT(*) AS count FROM conferences WHERE deleted_at IS NULL GROUP BY status')]
            + array_map('intval', $counts ?? [])
            + ['recent_actions' => AdminAuditLog::recent(10), 'health' => self::health()];
    }

    private static function health(): array
    {
        $db = ['ok' => false, 'latency_ms' => null];
        $started = Crypto::nowMs();
        try {
            Db::query('SELECT 1');
            $db = ['ok' => true, 'latency_ms' => Crypto::nowMs() - $started];
        } catch (\Throwable) {
        }
        $email = ['failed_emails_24h' => null, 'queued_emails' => null];
        try {
            $queue = Db::pool()->first(
                "SELECT SUM(status = 'failed' AND queued_at >= NOW(3) - INTERVAL 24 HOUR) AS failed,
                    SUM(status = 'queued') AS queued FROM email_logs",
            );
            $email = ['failed_emails_24h' => (int) ($queue['failed'] ?? 0), 'queued_emails' => (int) ($queue['queued'] ?? 0)];
        } catch (\Throwable) {
        }
        $disk = ['free_bytes' => null, 'total_bytes' => null];
        if (Storage::driver()->name() === 'local') {
            $free = @disk_free_space(Storage::root());
            $total = @disk_total_space(Storage::root());
            if ($free !== false && $total !== false) {
                $disk = ['free_bytes' => (int) $free, 'total_bytes' => (int) $total];
            }
        }
        return ['database' => $db, 'email_mode' => Env::get('EMAIL_MODE')] + $email + ['storage_disk' => $disk];
    }
}
