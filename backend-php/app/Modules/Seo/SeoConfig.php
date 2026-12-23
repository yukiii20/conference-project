<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Core\Env;

/**
 * Search-engine settings. Every public address is built from APP_URL (trusted configuration), never from the
 * request's Host or X-Forwarded-* headers. Indexing is off unless SEO_INDEXING=true is set on a production server
 * whose APP_URL is a public https:// address, so a local, test or staging copy can never invite search engines in.
 */
final class SeoConfig
{
    public const SITE_NAME = 'Conference Management System';

    /** APP_URL without a trailing slash, e.g. https://conference.example.org */
    public static function baseUrl(): string
    {
        return rtrim((string) Env::get('APP_URL'), '/');
    }

    public static function indexingEnabled(): bool
    {
        if (strtolower(trim((string) self::setting('SEO_INDEXING'))) !== 'true' || !Env::isProduction()) {
            return false;
        }
        return self::isPublicHttpsUrl(self::baseUrl());
    }

    /** https:// with a real host name: not localhost, an IP address or a reserved test/local name. */
    public static function isPublicHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            return false;
        }
        $host = strtolower($parts['host']);
        if ($host === 'localhost' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || !str_contains($host, '.')) {
            return false;
        }
        foreach (['.localhost', '.local', '.test', '.example', '.invalid', '.internal', '.lan', '.home.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Conferences kept out of search and the sitemap even though they are published (for example a demonstration
     * conference): SEO_EXCLUDE_SLUGS=demo-conf,training-2026. The pages still work for visitors.
     *
     * @return list<string>
     */
    public static function excludedSlugs(): array
    {
        $raw = (string) (self::setting('SEO_EXCLUDE_SLUGS') ?? '');
        $slugs = array_filter(array_map(static fn (string $s) => strtolower(trim($s)), explode(',', $raw)), static fn (string $s) => $s !== '');
        return array_values(array_unique($slugs));
    }

    /** Set by the gateway for page answers only (FastCGI parameter, never from a request header): see site.conf @page. */
    public static function gatewayAssets(): bool
    {
        return self::setting('CMS_SSI_ASSETS') === '1';
    }

    /** A setting from the environment; tests can replace it with Env::override(). */
    private static function setting(string $key): ?string
    {
        $all = Env::all();
        if (array_key_exists($key, $all)) {
            return $all[$key] === null ? null : (string) $all[$key];
        }
        return Env::raw($key);
    }

    /** The built React page (index.html) that every page response is made from. */
    public static function shellFile(): ?string
    {
        $candidates = [self::setting('SEO_SHELL_FILE'), '/var/www/web/index.html', dirname(__DIR__, 4) . '/dist/index.html'];
        foreach ($candidates as $file) {
            if (is_string($file) && $file !== '' && is_file($file) && is_readable($file)) {
                return $file;
            }
        }
        return null;
    }
}
