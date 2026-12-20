<?php

declare(strict_types=1);

namespace App\Modules\Announcements;

use App\Core\BadRequestError;
use App\Core\Json;
use App\Core\JsString;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\Notifications;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

final class AnnouncementService
{
    private const ROLE_MAP = [
        'authors' => 'author', 'reviewers' => 'reviewer', 'session_chairs' => 'session_chair',
        'staff' => 'staff', 'audience' => 'attendee',
    ];

    public static function list(string $conference): array
    {
        return Db::query('SELECT id, title, body, audience, status, publish_at, send_email, created_at, updated_at
            FROM announcements WHERE conference_id = ? ORDER BY created_at DESC', [$conference]);
    }

    public static function publicList(int $limit): array
    {
        // Public (no sign-in): only announcements addressed to everyone, from published, non-archived conferences — the
        // same rule as the conference page (PublicConferenceService). It used to list every published announcement,
        // including ones meant only for reviewers, staff or the audience (code review audit, CR-18).
        return Db::query("SELECT a.id, a.title, a.body, a.publish_at, a.created_at,
                c.name AS conference_name, c.slug AS conference_slug
            FROM announcements a JOIN conferences c ON c.id = a.conference_id
            WHERE a.status = 'published' AND JSON_CONTAINS(a.audience, '\"all\"')
              AND c.status <> 'draft' AND c.deleted_at IS NULL
            ORDER BY a.created_at DESC LIMIT ?", [$limit]);
    }

    public static function create(string $actor, string $conference, array $input): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $input): array {
            if (!$conn->first('SELECT id FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conference])) {
                throw new NotFoundError('This conference does not exist.');
            }
            $publishAt = ($input['status'] ?? 'draft') === 'scheduled' ? self::parseDate($input['publish_at']) : null;
            $conn->run('INSERT INTO announcements (conference_id, title, body, audience, status, publish_at, send_email, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [$conference, $input['title'], $input['body'], Json::encode($input['audience']),
                    $input['status'], $publishAt, $input['send_email'], $actor]);
            $row = $conn->first('SELECT id FROM announcements WHERE conference_id = ? ORDER BY created_at DESC LIMIT 1', [$conference]);
            $id = $row['id'] ?? throw new \RuntimeException('Could not create the announcement.');
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'announcement.create',
                'entityType' => 'announcements', 'entityId' => $id,
                'newValues' => ['title' => $input['title'], 'status' => $input['status'], 'audience' => $input['audience']]]);
            if ($input['status'] === 'published') self::fanOut($conn, $conference, $id, $input['audience'], $input['send_email']);
            return ['id' => $id];
        });
    }

    public static function update(string $actor, string $conference, string $id, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $id, $input): void {
            $current = self::loadLocked($conn, $conference, $id);
            if (in_array($current['status'], ['published', 'archived'], true)) {
                throw new BadRequestError('This announcement has already been published and can no longer be edited.');
            }
            $nextStatus = $input['status'] ?? $current['status'];
            $nextPublish = $input['publish_at'] ?? $current['publish_at'];
            if ($nextStatus === 'scheduled' && !$nextPublish) throw new BadRequestError('Set a publish date for a scheduled announcement.');
            $sets = []; $values = [];
            foreach (['title', 'body', 'audience', 'send_email', 'status'] as $key) {
                if (!array_key_exists($key, $input)) continue;
                $sets[] = "$key = ?";
                $values[] = $key === 'audience' ? Json::encode($input[$key]) : $input[$key];
            }
            if (array_key_exists('publish_at', $input)) {
                $sets[] = 'publish_at = ?';
                $values[] = $nextStatus === 'scheduled' && $nextPublish ? self::parseDate($nextPublish) : null;
            } elseif (($input['status'] ?? null) === 'draft') {
                $sets[] = 'publish_at = ?'; $values[] = null;
            }
            if ($sets === []) return;
            $values[] = $id;
            $conn->run('UPDATE announcements SET ' . implode(', ', $sets) . ' WHERE id = ?', $values);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'announcement.update',
                'entityType' => 'announcements', 'entityId' => $id, 'oldValues' => $current, 'newValues' => $input]);
        });
    }

    public static function delete(string $actor, string $conference, string $id): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $id): void {
            $current = self::loadLocked($conn, $conference, $id);
            if ($current['status'] !== 'draft') throw new BadRequestError('Only a draft announcement can be deleted — archive it instead.');
            $conn->run('DELETE FROM announcements WHERE id = ?', [$id]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'announcement.delete',
                'entityType' => 'announcements', 'entityId' => $id, 'oldValues' => $current]);
        });
    }

    public static function archive(string $actor, string $conference, string $id): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $id): void {
            $current = self::loadLocked($conn, $conference, $id);
            if ($current['status'] === 'archived') return;
            $conn->run("UPDATE announcements SET status = 'archived' WHERE id = ?", [$id]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'announcement.archive',
                'entityType' => 'announcements', 'entityId' => $id, 'oldValues' => ['status' => $current['status']],
                'newValues' => ['status' => 'archived']]);
        });
    }

    public static function publishNow(string $actor, string $conference, string $id): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $id): void {
            $current = self::loadLocked($conn, $conference, $id);
            if (in_array($current['status'], ['published', 'archived'], true)) throw new BadRequestError('This announcement has already been published.');
            $conn->run("UPDATE announcements SET status = 'published' WHERE id = ?", [$id]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'announcement.publish',
                'entityType' => 'announcements', 'entityId' => $id, 'oldValues' => ['status' => $current['status']],
                'newValues' => ['status' => 'published']]);
            self::fanOut($conn, $conference, $id, self::audience($current['audience']), (bool) $current['send_email']);
        });
    }

    /** Publishes due rows like server/src/modules/announcements/service.ts; the scheduler/tick remains separate. */
    public static function publishDue(): int
    {
        $due = Db::query("SELECT id, conference_id FROM announcements WHERE status = 'scheduled' AND publish_at <= NOW(3)");
        foreach ($due as $row) {
            Db::tx(null, static function (Connection $conn) use ($row): void {
                $current = $conn->first('SELECT audience, send_email, status FROM announcements WHERE id = ? LIMIT 1 FOR UPDATE', [$row['id']]);
                if (!$current || $current['status'] !== 'scheduled') return;
                $conn->run("UPDATE announcements SET status = 'published' WHERE id = ?", [$row['id']]);
                Audit::insert($conn, ['actorUserId' => null, 'conferenceId' => $row['conference_id'],
                    'action' => 'announcement.publish_scheduled', 'entityType' => 'announcements', 'entityId' => $row['id'],
                    'newValues' => ['status' => 'published']]);
                self::fanOut($conn, $row['conference_id'], $row['id'], self::audience($current['audience']), (bool) $current['send_email']);
            });
        }
        return count($due);
    }

    private static function loadLocked(Connection $conn, string $conference, string $id): array
    {
        return $conn->first('SELECT id, title, body, audience, status, publish_at, send_email, created_at, updated_at
            FROM announcements WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$id, $conference])
            ?? throw new NotFoundError('This announcement does not exist.');
    }

    private static function fanOut(Connection $conn, string $conferenceId, string $id, array $audience, bool $sendEmail): void
    {
        $conf = $conn->first('SELECT name, code, slug FROM conferences WHERE id = ? LIMIT 1', [$conferenceId]);
        $announcement = $conn->first('SELECT title, body FROM announcements WHERE id = ? LIMIT 1', [$id]);
        if (!$conf || !$announcement) return;
        if (in_array('all', $audience, true)) {
            $recipients = $conn->query("SELECT DISTINCT cm.user_id, u.email FROM conference_members cm JOIN users u ON u.id = cm.user_id
                WHERE cm.conference_id = ? AND cm.status = 'active'", [$conferenceId]);
        } else {
            $roles = array_values(array_filter(array_map(static fn ($item) => self::ROLE_MAP[$item] ?? null, $audience)));
            if ($roles === []) return;
            $recipients = $conn->query("SELECT DISTINCT cm.user_id, u.email FROM conference_members cm JOIN users u ON u.id = cm.user_id
                WHERE cm.conference_id = ? AND cm.status = 'active' AND cm.role_code IN (?)", [$conferenceId, $roles]);
        }
        $template = $conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'announcement' LIMIT 1");
        $path = '/c/' . rawurlencode((string) $conf['slug']) . '#about';
        foreach ($recipients as $recipient) {
            Notifications::notifyUser($conn, ['userId' => $recipient['user_id'], 'conferenceId' => $conferenceId,
                'type' => 'announcement', 'title' => $announcement['title'], 'body' => JsString::slice($announcement['body'], 0, 500),
                'linkPath' => $path, 'entityType' => 'announcements', 'entityId' => $id]);
            if ($sendEmail) {
                $data = ['conference_code' => $conf['code'], 'title' => $announcement['title'], 'body' => $announcement['body']];
                $subject = $template ? EmailQueue::render($template['subject'], $data) : '[' . ($conf['code'] ?? 'undefined') . '] ' . $announcement['title'];
                EmailQueue::queue($conn, ['userId' => $recipient['user_id'], 'conferenceId' => $conferenceId,
                    'recipientEmail' => $recipient['email'], 'templateKey' => 'announcement', 'subject' => $subject,
                    'templateData' => $data, 'entityType' => 'announcements', 'entityId' => $id]);
            }
        }
    }

    private static function audience(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value)) return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        return [];
    }

    private static function parseDate(string|DateTimeInterface $date): DateTimeImmutable
    {
        $value = $date instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($date) : new DateTimeImmutable($date);
        return $value->setTimezone(new DateTimeZone('UTC'));
    }
}
