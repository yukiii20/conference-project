<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Http\Middleware\RateLimit;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages, robots.txt and sitemap.xml. nginx sends a page here only when no built file matches the address (the old
 * `try_files $uri /index.html`), so this answers with the same React page plus the right status code and <head> for
 * that address. If PHP cannot be reached nginx still serves the plain index.html (site.conf, @shell).
 */
final class SeoRoutes
{
    /** The headers nginx gave every page before (site.conf); PHP's API defaults would block the React app. */
    private const PAGE_HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-cache',
        'Content-Security-Policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
        'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), payment=(), usb=()',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Strict-Transport-Security' => 'max-age=63072000; includeSubDomains',
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
    ];

    private const NOINDEX = 'noindex, nofollow';
    private const INDEX = 'index, follow, max-image-preview:large';

    public static function router(): Router
    {
        $router = new Router();
        $router->get('/robots.txt', RateLimit::machine(), self::robots(...));
        $router->get('/sitemap.xml', RateLimit::machine(), self::sitemap(...));
        $router->get('/', self::page(...));
        $router->get('/*', self::page(...));
        return $router;
    }

    public static function robots(Req $req): Response
    {
        $headers = ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'public, max-age=3600'];
        if (!SeoConfig::indexingEnabled()) {
            // A local, test or staging copy: nothing may be crawled. (Pages also say noindex, in case this file is ignored.)
            return Res::send("# Search engines are not invited on this copy (SEO_INDEXING is off).\nUser-agent: *\nDisallow: /\n", 200,
                $headers + ['X-Robots-Tag' => self::NOINDEX]);
        }
        $base = SeoConfig::baseUrl();
        $lines = [
            '# robots.txt only asks well-behaved crawlers not to fetch; private pages are protected by sign-in and permissions.',
            'User-agent: *',
            'Allow: /',
            // Machine endpoints and addresses that carry secret tokens (invitations, password resets, calendar feeds).
            'Disallow: /api/internal/',
            'Disallow: /api/webhooks/',
            'Disallow: /api/calendar/',
            'Disallow: /reset-password',
            'Disallow: /set-password',
            'Disallow: /verify-email',
            'Disallow: /invitations/',
            'Disallow: /c/*/reset-password',
            '',
            'Sitemap: ' . $base . '/sitemap.xml',
        ];
        return Res::send(implode("\n", $lines) . "\n", 200, $headers);
    }

    public static function sitemap(Req $req): Response
    {
        if (!SeoConfig::indexingEnabled()) {
            return Res::send(Sitemap::render([]), 404, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'no-cache', 'X-Robots-Tag' => self::NOINDEX]);
        }
        $base = SeoConfig::baseUrl();
        $entries = [];
        foreach (array_keys(SeoRouteTable::PAGES) as $path) {
            $entries[] = ['loc' => $base . ($path === '/' ? '/' : $path), 'lastmod' => null];
        }
        $excluded = SeoConfig::excludedSlugs();
        try {
            $conferences = SeoData::sitemapConferences();
        } catch (\Throwable) {
            // Never publish a sitemap that silently dropped every conference.
            return Res::send('', 503, ['Retry-After' => '300', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => self::NOINDEX]);
        }
        foreach ($conferences as $c) {
            if (in_array(strtolower($c['slug']), $excluded, true)) {
                continue;
            }
            $entries[] = ['loc' => $base . '/c/' . rawurlencode($c['slug']), 'lastmod' => Sitemap::w3cDate($c['lastmod'])];
        }
        return Res::send(Sitemap::render($entries), 200, ['Content-Type' => 'application/xml; charset=utf-8', 'Cache-Control' => 'public, max-age=900']);
    }

    public static function page(Req $req): ?Response
    {
        $path = $req->path;
        if (preg_match('#^/(api|files)(/|$)#i', $path) === 1 || !in_array($req->method, ['GET', 'HEAD'], true)) {
            return null;   // the kernel's own 404, as before
        }
        $shell = SeoShell::load();
        if ($shell === null) {
            return null;   // no built frontend (API-only development server)
        }
        $query = str_contains($req->originalUrl, '?') ? explode('?', $req->originalUrl, 2)[1] : '';
        $route = SeoRouteTable::classify($path);
        $indexing = SeoConfig::indexingEnabled();
        $base = SeoConfig::baseUrl();
        $site = SeoConfig::SITE_NAME;
        $fallbackImage = $base . SeoHead::FALLBACK_IMAGE;

        switch ($route['kind']) {
            case 'redirect':
                return Res::end(301, ['Location' => SeoRouteTable::safeLocation($route['location'], $query), 'Cache-Control' => 'public, max-age=3600']);

            case 'index':
                $canonical = $base . $route['path'];
                return self::html($shell, [
                    'title' => $route['title'],
                    'description' => $route['description'],
                    'canonical' => $canonical,
                    'robots' => $indexing ? self::INDEX : self::NOINDEX,
                    'image' => $fallbackImage,
                    'imageAlt' => SeoHead::FALLBACK_IMAGE_ALT,
                    'imageSize' => [1200, 630],
                    'jsonLd' => $route['path'] === '/' ? [
                        '@context' => 'https://schema.org',
                        '@graph' => [
                            ['@type' => 'WebSite', '@id' => $base . '/#website', 'name' => $site, 'url' => $base . '/', 'description' => $route['description'], 'inLanguage' => 'en'],
                            ['@type' => 'Organization', '@id' => $base . '/#organization', 'name' => $site, 'url' => $base . '/', 'logo' => $base . '/logo.png'],
                        ],
                    ] : null,
                ], self::noscript('<h1>' . SeoHead::e($route['path'] === '/' ? $site : $route['title']) . '</h1><p>' . SeoHead::e($route['description']) . '</p>'), 200, $indexing);

            case 'private':
                return self::html($shell, ['title' => $route['title'] . ' | ' . $site, 'robots' => self::NOINDEX], '', 200, false);

            case 'conference':
                return self::conference($shell, $route['slug'], $route['segment'], $query, $indexing, $base, $fallbackImage);

            default:
                return self::html($shell, ['title' => 'Page not found | ' . $site, 'robots' => self::NOINDEX],
                    self::noscript('<h1>Page not found</h1><p>The page you’re looking for doesn’t exist, or may have moved. <a href="/">Go to home</a></p>'), 404, false);
        }
    }

    private static function conference(string $shell, string $slug, string $segment, string $query, bool $indexing, string $base, string $fallbackImage): Response
    {
        $site = SeoConfig::SITE_NAME;
        try {
            $c = SeoData::conference($slug);
        } catch (\Throwable) {
            // Database unavailable: a temporary answer, so search engines keep the page and come back later.
            return self::html($shell, ['title' => $site, 'robots' => self::NOINDEX], '', 503, false, ['Retry-After' => '120']);
        }
        if ($c === null) {
            return self::html($shell, ['title' => 'Conference not found | ' . $site, 'robots' => self::NOINDEX],
                self::noscript('<h1>Conference not found</h1><p>This conference doesn’t exist or hasn’t been published yet. <a href="/">Browse conferences</a></p>'), 404, false);
        }
        if ($c['slug'] !== $segment) {
            // /c/My-Conf, /c/my%2Dconf and /c/my-conf showed the same page: one address only.
            return Res::end(301, ['Location' => SeoRouteTable::safeLocation('/c/' . rawurlencode((string) $c['slug']), $query), 'Cache-Control' => 'public, max-age=3600']);
        }
        $canonical = $base . '/c/' . rawurlencode((string) $c['slug']);
        $name = (string) $c['name'];
        $description = SeoHead::conferenceDescription($c);
        $banner = is_string($c['banner_path'] ?? null) && $c['banner_path'] !== '' ? $base . '/files/public/' . self::pathEncode($c['banner_path']) : null;
        $indexable = $indexing && !in_array(strtolower((string) $c['slug']), SeoConfig::excludedSlugs(), true);
        $event = SeoHead::eventJsonLd($c, $canonical, $description, $banner);
        $graph = [
            ['@type' => 'WebPage', '@id' => $canonical, 'url' => $canonical, 'name' => $name, 'description' => $description, 'inLanguage' => 'en',
                'isPartOf' => ['@type' => 'WebSite', 'name' => $site, 'url' => $base . '/']],
        ];
        if ($event !== null) {
            $graph[] = $event;
        }

        $facts = SeoHead::dateRange((string) $c['start_date'], (string) $c['end_date']);
        $place = SeoHead::conferencePlace($c);
        $body = '<h1>' . SeoHead::e($name) . '</h1>';
        $lead = SeoHead::plainText(($c['tagline'] ?? '') ?: ($c['theme'] ?? ''), 300);
        if ($lead !== '') {
            $body .= '<p>' . SeoHead::e($lead) . '</p>';
        }
        $body .= '<p>' . SeoHead::e(trim($facts . ($place !== '' ? ' · ' . $place : ''))) . '</p>';
        $about = SeoHead::plainText($c['description'] ?? null, 600);
        if ($about !== '') {
            $body .= '<p>' . SeoHead::e($about) . '</p>';
        }
        $body .= '<p><a href="/">All conferences</a></p>';

        return self::html($shell, [
            'title' => $name . ' | Conference Details',
            'description' => $description,
            'canonical' => $canonical,
            'robots' => $indexable ? self::INDEX : self::NOINDEX,
            'image' => $banner ?? $fallbackImage,
            'imageAlt' => $banner !== null ? 'Banner of ' . $name : SeoHead::FALLBACK_IMAGE_ALT,
            'imageSize' => $banner !== null ? null : [1200, 630],
            'jsonLd' => ['@context' => 'https://schema.org', '@graph' => $graph],
        ], self::noscript($body), 200, $indexable);
    }

    /** @param array<string, mixed> $meta @param array<string, string> $extra */
    private static function html(string $shell, array $meta, string $body, int $status, bool $indexable, array $extra = []): Response
    {
        if (($meta['imageSize'] ?? false) === null) {
            unset($meta['imageSize']);
        }
        $headers = self::PAGE_HEADERS + $extra;
        if (!$indexable) {
            $headers['X-Robots-Tag'] = self::NOINDEX;
        }
        $html = SeoShell::fill($shell, SeoHead::render($meta), $body);
        if (SeoConfig::gatewayAssets()) {
            $html = SeoShell::gatewayAssets($html);
        }
        return Res::send($html, $status, $headers);
    }

    private static function noscript(string $html): string
    {
        return '<noscript data-seo="1"><main>' . $html . '</main></noscript>';
    }

    /** Each segment of a stored public image key, URL-encoded (keys are server-made, but never trust them in HTML). */
    private static function pathEncode(string $key): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $key)));
    }
}
