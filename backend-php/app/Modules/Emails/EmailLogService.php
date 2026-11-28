<?php

declare(strict_types=1);

namespace App\Modules\Emails;

use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Req;
use App\Support\Audit;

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

    public static function retry(string $actor, float $id, ?string $conferenceId, Req $req): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $id, $conferenceId, $req): void {
            $conditions = ['id = ?'];
            $params = [$id];
            if ($conferenceId !== null) {
                $conditions[] = 'conference_id = ?';
                $params[] = $conferenceId;
            }
            $row = $conn->first(
                'SELECT status, recipient_email, template_key, conference_id FROM email_logs WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1',
                $params,
            );
            if ($row === null) throw new NotFoundError('This email log entry does not exist.');
            if ($row['status'] !== 'failed') throw new ConflictError('Only a failed email can be retried.');

            $conn->run("UPDATE email_logs SET status = 'queued' WHERE id = ?", [$id]);
            Audit::insert($conn, [
                'actorUserId'=>$actor,
                'conferenceId'=>$row['conference_id'],
                'action'=>'email.retry',
                'entityType'=>'email_log',
                'entityId'=>(string)(int)$id,
                'newValues'=>['recipient_email'=>$row['recipient_email'],'template_key'=>$row['template_key']],
                ...Audit::context($req),
            ]);
        });
    }
}
