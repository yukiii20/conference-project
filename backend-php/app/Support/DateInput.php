<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** The absolute date strings accepted by the API's JavaScript Date-based schemas. */
final class DateInput
{
    public static function parse(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        // Anchor year-only and month-only ISO values to the first day.
        if (preg_match('/^\d{4}(?:-\d{2})?$/D', $value) === 1) {
            $value .= strlen($value) === 4 ? '-01-01' : '-01';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]/D', $value) === 1) {
            // JavaScript removes precision beyond milliseconds and PHP accepts at most six places.
            $value = preg_replace('/(\d{2}:\d{2}:\d{2}\.\d{3})\d+/', '$1', $value);
        }
        $parts = date_parse($value);
        if ($parts['error_count'] !== 0 || $parts['year'] === false
            || $parts['month'] === false || $parts['day'] === false || isset($parts['relative'])) {
            return null;
        }
        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
