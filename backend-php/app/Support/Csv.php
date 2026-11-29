<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Json;
use DateTimeInterface;

final class Csv
{
    public static function row(array $values): string
    {
        return implode(',', array_map(self::cell(...), $values));
    }

    private static function cell(mixed $value): string
    {
        $text = match (true) {
            $value === null => '',
            is_string($value) => preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value,
            is_int($value), is_float($value) => (string) $value,
            $value instanceof DateTimeInterface => Json::isoDate($value),
            is_bool($value), is_array($value), is_object($value) => Json::encode($value),
        };
        return '"' . str_replace('"', '""', $text) . '"';
    }
}
