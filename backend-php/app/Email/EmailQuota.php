<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;
use App\Db\Connection;
use App\Db\Db;

/**
 * The one daily email budget shared by bulk email, feedback invitations and review "remind all".
 * It is platform-wide on purpose: providers cap the sending account, not each conference
 * (Brevo's free plan is 300/day, the long-standing default). Configure with EMAIL_DAILY_LIMIT.
 * Counts rows queued since 00:00 UTC that are queued, sending or sent.
 */
final class EmailQuota
{
    public const DEFAULT_DAILY_LIMIT = 300;

    public static function dailyLimit(): int
    {
        $limit = Env::get('EMAIL_DAILY_LIMIT');
        return is_int($limit) && $limit > 0 ? $limit : self::DEFAULT_DAILY_LIMIT;
    }

    public static function usedToday(?Connection $conn = null): int
    {
        $row = ($conn ?? Db::pool())->first(
            "SELECT COUNT(*) AS c FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at >= UTC_DATE()",
        );
        return (int) ($row['c'] ?? 0);
    }

    /** How many more messages the provider's daily cap still allows; the worker never claims beyond it. */
    public static function sendableNow(?Connection $conn = null): int
    {
        $row = ($conn ?? Db::pool())->first(
            "SELECT COUNT(*) AS c FROM email_logs
             WHERE status = 'sending' OR (status IN ('sent','delivered','bounced') AND sent_at >= UTC_DATE())",
        );
        return max(0, self::dailyLimit() - (int) ($row['c'] ?? 0));
    }

    /** @return array{limit: int, used: int, remaining: int} */
    public static function snapshot(?Connection $conn = null): array
    {
        $limit = self::dailyLimit();
        $used = self::usedToday($conn);
        return ['limit' => $limit, 'used' => $used, 'remaining' => max(0, $limit - $used)];
    }
}
