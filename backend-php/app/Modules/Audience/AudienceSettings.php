<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\DateInput;

final class AudienceSettings
{
    public static function read(string $conference, ?Connection $conn = null): array
    {
        $row = ($conn ?? Db::pool())->first(
            'SELECT qa_minutes_after_end, audience_feedback_closes_at, schedule_change_emails,
                    audience_abstracts_enabled, public_abstracts_enabled
             FROM conference_settings WHERE conference_id = ? LIMIT 1',
            [$conference],
        );
        return [
            'qa_minutes_after_end' => (int) ($row['qa_minutes_after_end'] ?? 30),
            'audience_feedback_closes_at' => isset($row['audience_feedback_closes_at'])
                ? Json::isoDate($row['audience_feedback_closes_at']) : null,
            'schedule_change_emails' => (bool) ($row['schedule_change_emails'] ?? true),
            'audience_abstracts_enabled' => (bool) ($row['audience_abstracts_enabled'] ?? true),
            'public_abstracts_enabled' => (bool) ($row['public_abstracts_enabled'] ?? false),
        ];
    }

    public static function save(string $actor, string $conference, array $input, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $input, $context): void {
            if ($conn->first('SELECT 1 FROM conference_settings WHERE conference_id = ? FOR UPDATE', [$conference]) === null) {
                throw new NotFoundError('Save the conference settings once before changing the Audience settings.');
            }
            $old = self::read($conference, $conn);
            $closes = $input['audience_feedback_closes_at'] === null ? null
                : DateInput::parse($input['audience_feedback_closes_at']);
            $conn->run(
                'UPDATE conference_settings
                 SET qa_minutes_after_end = ?, audience_feedback_closes_at = ?, schedule_change_emails = ?,
                     audience_abstracts_enabled = ?, public_abstracts_enabled = ?
                 WHERE conference_id = ?',
                [$input['qa_minutes_after_end'], $closes, $input['schedule_change_emails'],
                    $input['audience_abstracts_enabled'], $input['public_abstracts_enabled'], $conference],
            );
            $input['audience_feedback_closes_at'] = $closes === null ? null : Json::isoDate($closes);
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conference,
                'action' => 'settings.audience_update', 'entityType' => 'conference_settings', 'entityId' => $conference,
                'oldValues' => $old, 'newValues' => $input,
            ] + $context);
        });
    }
}
