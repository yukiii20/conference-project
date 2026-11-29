<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Db\Db;

final class SessionCleanup
{
    public static function run(?string $user = null): void
    {
        $filter = $user === null ? '' : ' AND user_id = ?';
        $params = $user === null ? [] : [$user];
        Db::run("DELETE FROM auth_sessions WHERE (expires_at < NOW(3) OR revoked_at IS NOT NULL)$filter", $params);
        Db::run("DELETE FROM auth_tokens WHERE (used_at IS NOT NULL OR expires_at < NOW(3))$filter", $params);
    }
}
