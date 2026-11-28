<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Core\BadRequestError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

final class ManageService
{
    private const EDITABLE = [
        'code', 'name', 'short_name', 'tagline', 'theme', 'description', 'welcome_text', 'submission_guidelines',
        'primary_color', 'venue_name', 'address', 'city', 'country', 'location_map_url', 'contact_email',
        'contact_phone', 'website_url', 'start_date', 'end_date',
    ];
    private const MISSING = 'This conference does not exist.';

    public static function details(string $id): array
    {
        return Db::pool()->first(
            'SELECT id, slug, code, name, short_name, tagline, theme, description, welcome_text, submission_guidelines,
                logo_path, banner_path, primary_color, venue_name, address, city, country, location_map_url,
                timezone, start_date, end_date, contact_email, contact_phone, website_url, status
            FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1',
            [$id],
        ) ?? throw new NotFoundError(self::MISSING);
    }

    public static function update(string $actor, string $id, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $id, $input): void {
            $columns = implode(', ', self::EDITABLE);
            $current = $conn->first(
                "SELECT $columns, status FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
                [$id],
            ) ?? throw new NotFoundError(self::MISSING);
            if (isset($input['code']) && $input['code'] !== $current['code'] && $current['status'] !== 'draft') {
                $message = 'The conference code can only be changed while it is still a draft.';
                throw new BadRequestError($message, ['code' => $message]);
            }
            $start = substr($input['start_date'] ?? $current['start_date'], 0, 10);
            $end = substr($input['end_date'] ?? $current['end_date'], 0, 10);
            if (strcmp($end, $start) < 0) {
                $message = 'End date must be on or after the start date.';
                throw new BadRequestError($message, ['end_date' => $message]);
            }

            $before = [];
            $after = [];
            foreach (self::EDITABLE as $column) {
                if (array_key_exists($column, $input) && $input[$column] !== $current[$column]) {
                    $before[$column] = $current[$column];
                    $after[$column] = $input[$column];
                }
            }
            if ($after === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn ($column) => "$column = ?", array_keys($after)));
            $conn->run("UPDATE conferences SET $assignments WHERE id = ?", [...array_values($after), $id]);
            self::audit($conn, $actor, $id, 'conference.update', $before, $after);
        });
    }

    public static function setImage(string $actor, string $id, string $slot, ?string $path): ?string
    {
        $column = match ($slot) {
            'logo' => 'logo_path',
            'banner' => 'banner_path',
        };
        return Db::tx($actor, static function (Connection $conn) use ($actor, $id, $column, $path): ?string {
            $row = $conn->first(
                "SELECT $column AS current_path FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
                [$id],
            ) ?? throw new NotFoundError(self::MISSING);
            $conn->run("UPDATE conferences SET $column = ? WHERE id = ?", [$path, $id]);
            self::audit($conn, $actor, $id, "conference.$column", [$column => $row['current_path']], [$column => $path]);
            return $row['current_path'];
        });
    }

    private static function audit(Connection $conn, string $actor, string $id, string $action, array $old, array $new): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor,
            'conferenceId' => $id,
            'action' => $action,
            'entityType' => 'conferences',
            'entityId' => $id,
            'oldValues' => $old,
            'newValues' => $new,
        ]);
    }
}
