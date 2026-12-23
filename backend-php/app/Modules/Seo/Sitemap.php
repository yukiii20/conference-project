<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/** sitemaps.org 0.9 urlset writer. */
final class Sitemap
{
    /** @param list<array{loc: string, lastmod: ?string}> $entries */
    public static function render(array $entries): string
    {
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($entries as $e) {
            $out .= '  <url><loc>' . htmlspecialchars($e['loc'], ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</loc>';
            if ($e['lastmod'] !== null) {
                $out .= '<lastmod>' . htmlspecialchars($e['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>';
            }
            $out .= "</url>\n";
        }
        return $out . "</urlset>\n";
    }

    /** A stored UTC DATETIME ("2026-12-21 10:11:12.345") as a W3C date-time; null when it cannot be read. */
    public static function w3cDate(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        try {
            return (new \DateTimeImmutable(substr($utc, 0, 19), new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable) {
            return null;
        }
    }
}
