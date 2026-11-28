<?php

declare(strict_types=1);

namespace App\Modules\Settings;

use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\DateInput;

final class SettingsService
{
    private const COLUMNS = [
        'review_mode', 'reviews_required', 'max_submissions_per_author', 'max_abstract_words', 'max_file_size_mb',
        'allowed_file_types', 'authors_see_review_comments', 'bidding_enabled', 'bidding_start_at', 'bidding_end_at',
        'registration_requires_payment', 'session_attendance_enabled', 'certificate_min_sessions', 'default_currency',
        'review_reminders_enabled', 'review_reminder_days_before', 'review_overdue_reminder_enabled',
    ];
    private const FLAGS = [
        'authors_see_review_comments', 'bidding_enabled', 'registration_requires_payment', 'session_attendance_enabled',
        'review_reminders_enabled', 'review_overdue_reminder_enabled',
    ];
    private const MISSING = 'This conference has no settings row yet.';

    public static function get(string $conferenceId): array
    {
        return self::load(Db::pool(), $conferenceId, false);
    }

    public static function update(string $actor, string $conferenceId, array $settings): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $settings): void {
            $before = self::load($conn, $conferenceId, true);
            $values = [];
            foreach (self::COLUMNS as $column) {
                $value = $settings[$column];
                $values[] = match ($column) {
                    'allowed_file_types', 'review_reminder_days_before' => Json::encode($value),
                    // mysql2 serializes a JavaScript Invalid Date as SQL NULL.
                    'bidding_start_at', 'bidding_end_at' => $value === null ? null : DateInput::parse($value),
                    default => $value,
                };
            }
            $assignments = implode(', ', array_map(static fn (string $column) => "$column = ?", self::COLUMNS));
            $conn->run("UPDATE conference_settings SET $assignments WHERE conference_id = ?", [...$values, $conferenceId]);
            Audit::insert($conn, [
                'actorUserId' => $actor,
                'conferenceId' => $conferenceId,
                'action' => 'settings.update',
                'entityType' => 'conference_settings',
                'entityId' => $conferenceId,
                'oldValues' => $before,
                'newValues' => $settings,
            ]);
        });
    }

    private static function load(Connection $conn, string $conferenceId, bool $lock): array
    {
        $columns = implode(', ', self::COLUMNS);
        $lockingClause = $lock ? ' FOR UPDATE' : '';
        $row = $conn->first(
            "SELECT $columns FROM conference_settings WHERE conference_id = ? LIMIT 1$lockingClause",
            [$conferenceId],
        ) ?? throw new NotFoundError(self::MISSING);
        foreach (self::FLAGS as $column) {
            $row[$column] = (bool) $row[$column];
        }
        return $row;
    }
}
