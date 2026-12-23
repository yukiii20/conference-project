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

    /** The asset tags Vite writes into the built page (the Dockerfile extracts the same ones into _shell-assets.html). */
    public const ASSET_TAG = '#<(script|link)[^>]*(src|href)="/assets/[^"]+"[^>]*>(</script>)?#';
    public const ASSET_INCLUDE = '<!--# include virtual="/_shell-assets.html" -->';

    /**
     * Behind the gateway (it sets CMS_SSI_ASSETS): the page's own script and style tags are replaced by an SSI include
     * of the gateway's copy, so a page and its assets always come from the same release.
     */
    public static function gatewayAssets(string $html): string
    {
        $count = 0;
        $out = preg_replace(self::ASSET_TAG, '', $html, -1, $count);
        if (!is_string($out) || $count === 0 || !str_contains($out, '</head>')) {
            return $html;
        }
        $out = preg_replace('#\n[ \t]*(?=\n)#', '', $out) ?? $out;   // the lines the tags stood on
        return str_replace('</head>', self::ASSET_INCLUDE . "\n  </head>", $out);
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
