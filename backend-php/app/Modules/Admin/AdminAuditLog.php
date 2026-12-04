<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Db\Db;
use App\Support\Csv;

final class AdminAuditLog
{
    private const PAGE_SIZE = 50;
    private const EXPORT_LIMIT = 5000;
    private const COLUMNS = [
        'occurred_at' => 'a.occurred_at', 'actor_user_id' => 'a.actor_user_id',
        'actor_name' => 'u.full_name AS actor_name', 'conference_id' => 'a.conference_id',
        'action' => 'a.action', 'entity_type' => 'a.entity_type', 'entity_id' => 'a.entity_id',
        'old_values' => 'a.old_values', 'new_values' => 'a.new_values',
    ];

    public static function list(array $filters): array
    {
        $page = $filters['page'];
        $offset = ($page - 1) * self::PAGE_SIZE;
        $entries = $offset >= PHP_INT_MAX ? [] : self::query(
            $filters, ['a.id', ...array_values(self::COLUMNS)], self::PAGE_SIZE, (int) $offset,
        );
        return ['entries' => $entries, 'page' => $page];
    }

    public static function export(array $filters): string
    {
        $lines = [implode(',', array_keys(self::COLUMNS))];
        foreach (self::query($filters, array_values(self::COLUMNS), self::EXPORT_LIMIT) as $entry) {
            $lines[] = Csv::row($entry);
        }
        return implode("\r\n", $lines);
    }

    public static function recent(int $limit): array
    {
        return self::query([], ['a.id', ...array_values(self::COLUMNS)], $limit);
    }

    private static function query(array $filters, array $columns, int $limit, ?int $offset = null): array
    {
        $conditions = [];
        $params = [];
        foreach ([
            'actor' => 'a.actor_user_id = ?', 'conference' => 'a.conference_id = ?',
            'action' => 'a.action = ?', 'from' => 'a.occurred_at >= ?', 'to' => 'a.occurred_at <= ?',
        ] as $key => $condition) {
            if (($filters[$key] ?? '') !== '') {
                $conditions[] = $condition;
                $params[] = $filters[$key];
            }
        }
        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM audit_logs a LEFT JOIN users u ON u.id = a.actor_user_id';
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        // Entries are only ever appended, so without a filter the primary key gives the same order
        // without sorting the whole log.
        $sql .= ' ORDER BY ' . ($conditions === [] ? 'a.id' : 'a.occurred_at') . ' DESC LIMIT ?';
        $params[] = $limit;
        if ($offset !== null) {
            $sql .= ' OFFSET ?';
            $params[] = $offset;
        }
        return Db::query($sql, $params);
    }
}
