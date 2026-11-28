<?php

declare(strict_types=1);

namespace App\Modules\Emails;

use App\Db\Db;

final class EmailLogService
{
    public static function list(array $filters, ?string $conferenceId = null): array
    {
        $conditions = [];
        $params = [];
        if ($conferenceId !== null) {
            $conditions[] = 'conference_id = ?';
            $params[] = $conferenceId;
        }
        if (isset($filters['status'])) {
            $conditions[] = 'status = ?';
            $params[] = $filters['status'];
        }
        $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $page = $filters['page'];
        $entries = Db::query(
            "SELECT id, conference_id, recipient_email, template_key, subject, status, attempts, error_message, queued_at, sent_at
            FROM email_logs $where ORDER BY queued_at DESC LIMIT ? OFFSET ?",
            [...$params, 50, ($page - 1) * 50],
        );
        return ['entries' => $entries, 'page' => $page];
    }
}
