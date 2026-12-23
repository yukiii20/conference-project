<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/**
 * The built index.html with two markers (see the repository's index.html): the head block between
 * <!--seo:start--> and <!--seo:end--> is replaced by the page's own tags, and <!--seo:body--> receives the
 * <noscript> summary. The file is read once per PHP worker and again only when it changes.
 */
final class SeoShell
{
    public const HEAD_START = '<!--seo:start-->';
    public const HEAD_END = '<!--seo:end-->';
    public const BODY = '<!--seo:body-->';

    /** @var array{file: string, mtime: int, html: string}|null */
    private static ?array $cache = null;

    public static function load(): ?string
    {
        $file = SeoConfig::shellFile();
        if ($file === null) {
            return null;
        }
        $mtime = (int) @filemtime($file);
        if (self::$cache !== null && self::$cache['file'] === $file && self::$cache['mtime'] === $mtime) {
            return self::$cache['html'];
        }
        $html = @file_get_contents($file);
        if (!is_string($html) || !str_contains($html, self::HEAD_START) || !str_contains($html, self::HEAD_END)) {
            return null;
        }
        self::$cache = ['file' => $file, 'mtime' => $mtime, 'html' => $html];
        return $html;
    }

    public static function fill(string $shell, string $head, string $body): string
    {
        $start = strpos($shell, self::HEAD_START);
        $end = strpos($shell, self::HEAD_END);
        if ($start === false || $end === false || $end < $start) {
            return $shell;
        }
        $html = substr($shell, 0, $start + strlen(self::HEAD_START)) . "\n    " . $head . "\n    " . substr($shell, $end);
        return str_replace(self::BODY, $body, $html);
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$cache = null;
    }
}
