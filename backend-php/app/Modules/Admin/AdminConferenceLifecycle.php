<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\AppError;
use App\Core\BadRequestError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class AdminConferenceLifecycle
{
    public static function create(string $actor, array $input, array $context): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $input, $context): array {
            $conn->run(
                "INSERT INTO conferences (slug, code, name, short_name, city, country, timezone,
                   start_date, end_date, status, social_links, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', JSON_OBJECT(), ?)",
                [$input['slug'], $input['code'], $input['name'], $input['short_name'], $input['city'] ?? null,
                    $input['country'], $input['timezone'], $input['start_date'], $input['end_date'], $actor],
            );
            $row = $conn->first('SELECT id FROM conferences WHERE slug = ? AND deleted_at IS NULL LIMIT 1', [$input['slug']]);
            $id = $row['id'] ?? throw new \RuntimeException('Could not create the conference.');
            $conn->run('INSERT INTO conference_settings (conference_id) VALUES (?)', [$id]);
            $now = Crypto::now();
            foreach (['registration' => 60, 'abstract_submission' => 30, 'review' => 45,
                'full_paper' => 55, 'final_paper' => 58] as $deadline => $days) {
                $conn->run(
                    'INSERT INTO conference_deadlines (conference_id, deadline_type, opens_at, closes_at) VALUES (?, ?, ?, ?)',
                    [$id, $deadline, $now, $now->modify("+$days days")],
                );
            }
            self::audit($conn, $actor, $id, 'conference.create', [
                'newValues' => array_intersect_key($input, array_flip(['name', 'code', 'slug'])),
            ] + $context);
            return ['id' => $id];
        });
    }

    public static function setPublished(string $actor, string $conference, bool $publish, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $publish, $context): void {
            $row = $conn->first('SELECT status FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE', [$conference]);
            if ($row === null) {
                throw new NotFoundError('This conference does not exist.');
            }
            $status = $row['status'];
            if ($publish !== ($status === 'draft')) {
                return;
            }
            if (!$publish && !in_array($status, ['registration_open', 'submission_open', 'under_review', 'scheduling', 'published'], true)) {
                throw new BadRequestError('This conference has already run and can no longer be unpublished.');
            }
            $new = $publish ? 'submission_open' : 'draft';
            $conn->run('UPDATE conferences SET status = ? WHERE id = ?', [$new, $conference]);
            self::audit($conn, $actor, $conference, $publish ? 'conference.publish' : 'conference.unpublish', [
                'oldValues' => ['status' => $status], 'newValues' => ['status' => $new],
            ] + $context);
        });
    }

    public static function archive(string $actor, string $conference, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $context): void {
            $result = $conn->run(
                'UPDATE conferences SET deleted_at = NOW(3) WHERE id = ? AND deleted_at IS NULL',
                [$conference],
            );
            if ($result->affectedRows === 0) {
                throw new NotFoundError('This conference does not exist or is already archived.');
            }
            self::audit($conn, $actor, $conference, 'conference.archive', $context);
        });
    }

    public static function restore(string $actor, string $conference, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $context): void {
            try {
                $result = $conn->run(
                    'UPDATE conferences SET deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL',
                    [$conference],
                );
            } catch (DbError $exception) {
                if ($exception->errno !== 1062) {
                    throw $exception;
                }
                throw new AppError(
                    409,
                    'Another conference now uses this web address (slug) or code, so this one cannot be restored as it is. Delete or rename the other conference first.',
                    errorCode: 'conference_slug_taken',
                );
            }
            if ($result->affectedRows === 0) {
                throw new NotFoundError('This conference does not exist or is not archived.');
            }
            self::audit($conn, $actor, $conference, 'conference.restore', $context);
        });
    }

    private static function audit(Connection $conn, string $actor, string $conference, string $action, array $context): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor,
            'conferenceId' => $conference,
            'action' => $action,
            'entityType' => 'conferences',
            'entityId' => $conference,
        ] + $context);
    }
}
