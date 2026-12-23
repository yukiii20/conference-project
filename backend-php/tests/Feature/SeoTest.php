<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Env;
use App\Http\Req;
use App\Modules\Seo\SeoConfig;
use App\Modules\Seo\SeoHead;
use App\Modules\Seo\SeoRoutes;
use App\Modules\Seo\SeoRouteTable;
use App\Modules\Seo\SeoShell;
use App\Modules\Seo\Sitemap;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Search-engine support. No test opens a database connection: where a lookup is needed the database port is set to
 * 1 (nothing listens there), which is also the database-outage case. Synthetic conference data only.
 */
final class SeoTest extends TestCase
{
    private string $shell;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shell = tempnam(sys_get_temp_dir(), 'seo-shell');
        file_put_contents($this->shell, "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"UTF-8\" />\n<!--seo:start-->\n<title>Default</title>\n<!--seo:end-->\n<script type=\"module\" src=\"/assets/index-abc.js\"></script></head><body><div id=\"root\"></div><!--seo:body--></body></html>\n");
        SeoShell::reset();
        Env::override(['SEO_SHELL_FILE' => $this->shell, 'DB_HOST' => '127.0.0.1', 'DB_PORT' => 1, 'APP_URL' => 'http://localhost:8080',
            'SEO_INDEXING' => null, 'SEO_EXCLUDE_SLUGS' => null, 'CMS_SSI_ASSETS' => null]);
    }

    protected function tearDown(): void
    {
        Env::reset();
        SeoShell::reset();
        @unlink($this->shell);
        parent::tearDown();
    }

    /** Production settings without going through the kernel (whose production mode needs APCu for rate limits). */
    private static function production(array $extra = []): void
    {
        Env::override($extra + ['NODE_ENV' => 'production', 'APP_URL' => 'https://conference.example.org', 'SEO_INDEXING' => 'true']);
    }

    private static function req(string $url, array $headers = []): Req
    {
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        return new Req('GET', $path, $url, $headers, [], '203.0.113.9', $query, '');
    }

    private static function page(string $url, array $headers = []): Response
    {
        $r = SeoRoutes::page(self::req($url, $headers));
        self::assertNotNull($r, $url);
        return $r;
    }

    // ---- indexing policy ---------------------------------------------------------------------------------------

    public function test_indexing_needs_the_flag_production_and_a_public_https_address(): void
    {
        self::assertFalse(SeoConfig::indexingEnabled(), 'test mode');
        self::production();
        self::assertTrue(SeoConfig::indexingEnabled());
        foreach (['https://localhost', 'http://conference.example.org', 'https://127.0.0.1', 'https://cms.local', 'https://cms.test',
            'https://intranet', 'https://conference.example.org/sub'] as $url) {
            Env::override(['APP_URL' => $url]);
            self::assertFalse(SeoConfig::indexingEnabled(), $url);
        }
        self::production(['SEO_INDEXING' => 'false']);
        self::assertFalse(SeoConfig::indexingEnabled());
        self::production(['NODE_ENV' => 'development']);
        self::assertFalse(SeoConfig::indexingEnabled());
    }

    public function test_non_production_robots_txt_blocks_everything_and_sitemap_is_absent(): void
    {
        $robots = $this->get('/robots.txt');
        $robots->assertOk();
        self::assertStringContainsString("User-agent: *\nDisallow: /\n", (string) $robots->getContent());
        self::assertStringNotContainsString('Sitemap:', (string) $robots->getContent());
        self::assertSame('noindex, nofollow', $robots->headers->get('X-Robots-Tag'));
        $this->get('/sitemap.xml')->assertNotFound();
    }

    public function test_production_robots_txt_allows_public_pages_and_names_the_https_sitemap(): void
    {
        self::production();
        $body = (string) SeoRoutes::robots(self::req('/robots.txt', ['host' => 'evil.example']))->getContent();
        self::assertStringContainsString("Allow: /\n", $body);
        self::assertStringContainsString("Sitemap: https://conference.example.org/sitemap.xml\n", $body);
        self::assertStringNotContainsString("Disallow: /\n", $body);
        foreach (['/api/internal/', '/api/webhooks/', '/api/calendar/', '/reset-password', '/invitations/'] as $p) {
            self::assertStringContainsString('Disallow: ' . $p, $body);
        }
        self::assertStringNotContainsString('evil', $body);
    }

    // ---- pages: status codes, robots, canonical ------------------------------------------------------------------

    public function test_public_page_in_production_is_indexable_with_canonical_from_app_url_not_the_host_header(): void
    {
        self::production();
        $r = self::page('/privacy?utm_source=x', ['host' => 'evil.example', 'x-forwarded-host' => 'evil.example']);
        $html = (string) $r->getContent();
        self::assertSame(200, $r->getStatusCode());
        self::assertNull($r->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('<link rel="canonical" href="https://conference.example.org/privacy" data-seo="1" />', $html);
        self::assertStringContainsString('<meta name="robots" content="index, follow, max-image-preview:large" data-seo="1" />', $html);
        self::assertStringContainsString('<title data-seo="1">Privacy policy | Conference Management System</title>', $html);
        self::assertStringContainsString('<meta property="og:image" content="https://conference.example.org/og-image.png" data-seo="1" />', $html);
        self::assertStringNotContainsString('evil', $html);
        self::assertStringNotContainsString('utm_source', $html);
        self::assertStringNotContainsString('<title>Default</title>', $html);
        self::assertStringContainsString('<script type="module" src="/assets/index-abc.js">', $html, 'the app still loads');
    }

    public function test_home_page_has_website_and_organization_structured_data(): void
    {
        self::production();
        $html = (string) self::page('/')->getContent();
        preg_match('#<script type="application/ld\+json" data-seo="1">(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['WebSite', 'Organization'], array_column($data['@graph'], '@type'));
        self::assertSame('https://conference.example.org/', $data['@graph'][0]['url']);
        self::assertStringContainsString('<title data-seo="1">Conference Management System | Academic Conferences</title>', $html);
    }

    public function test_non_production_pages_say_noindex_in_html_and_header(): void
    {
        $r = $this->get('/privacy');
        $r->assertOk();
        self::assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow" data-seo="1" />', (string) $r->getContent());
        self::assertStringContainsString('href="http://localhost:8080/privacy"', (string) $r->getContent());
        // The page keeps the headers nginx gave it, not the API's (which would block the app's scripts and requests).
        self::assertSame("frame-ancestors 'self'; base-uri 'self'; object-src 'none'", $r->headers->get('Content-Security-Policy'));
        self::assertStringStartsWith('no-cache', (string) $r->headers->get('Cache-Control'));   // the kernel writes exactly no-cache; the test client adds ", private"
        self::assertSame('SAMEORIGIN', $r->headers->get('X-Frame-Options'));
        self::assertStringStartsWith('text/html', (string) $r->headers->get('Content-Type'));
        self::assertNotNull($r->headers->get('ETag'));
    }

    #[DataProvider('privatePaths')]
    public function test_private_pages_are_never_indexable_even_in_production(string $path): void
    {
        self::production();
        $r = self::page($path);
        $html = (string) $r->getContent();
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('content="noindex, nofollow"', $html);
        self::assertStringNotContainsString('rel="canonical"', $html);
        self::assertStringNotContainsString('og:url', $html);
    }

    public static function privatePaths(): array
    {
        return array_map(static fn (string $p) => [$p], ['/login', '/signup', '/reset-password?token=secret-reset-token', '/invitations/accept?token=t',
            '/set-password', '/verify-email', '/profile', '/super-admin', '/super-admin/login', '/convenor/submissions', '/portal/author',
            '/manager/x', '/moderate/a/b', '/display/a/b', '/timer/a/b', '/verify', '/verify/AbCdEfGhIjKlMnOp1234', '/c/some-conf/ticket']);
    }

    public function test_tokens_in_the_address_never_appear_in_the_page(): void
    {
        self::production();
        $html = (string) self::page('/reset-password?token=secret-reset-token')->getContent();
        self::assertStringNotContainsString('secret-reset-token', $html);
        $html = (string) self::page('/verify/AbCdEfGhIjKlMnOp1234')->getContent();
        self::assertStringNotContainsString('AbCdEfGhIjKlMnOp1234', $html);
    }

    public function test_unknown_page_is_a_real_404_not_a_soft_404(): void
    {
        $r = $this->get('/no-such-page');
        $r->assertNotFound();
        self::assertStringContainsString('<title data-seo="1">Page not found | Conference Management System</title>', (string) $r->getContent());
        self::assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('<div id="root"></div>', (string) $r->getContent(), 'the app still renders its own page');
    }

    public function test_api_and_files_paths_keep_their_own_404(): void
    {
        $r = $this->get('/api/no-such-endpoint');
        $r->assertNotFound();
        self::assertStringContainsString('Cannot GET /api/no-such-endpoint', (string) $r->getContent(), 'the Express-compatible 404, unchanged');
        self::assertStringNotContainsString('data-seo', (string) $r->getContent());
        self::assertNull(SeoRoutes::page(self::req('/api/conferences')));
        self::assertNull(SeoRoutes::page(self::req('/files/private/x')));
    }

    public function test_conference_page_answers_503_while_the_database_is_unreachable(): void
    {
        $r = $this->get('/c/synthetic-conf');
        self::assertSame(503, $r->getStatusCode());
        self::assertSame('120', $r->headers->get('Retry-After'));
        self::assertSame('noindex, nofollow', $r->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('<div id="root"></div>', (string) $r->getContent(), 'visitors still get the app');
    }

    public function test_impossible_slug_is_404_without_a_query(): void
    {
        // DB_PORT=1: a lookup would answer 503, so 404 proves no query was made.
        $this->get('/c/' . str_repeat('a', 81))->assertNotFound();
        $this->get('/c/bad_slug!')->assertNotFound();
    }

    // ---- redirects -----------------------------------------------------------------------------------------------

    #[DataProvider('redirects')]
    public function test_moved_addresses_redirect_permanently_once(string $from, string $to): void
    {
        $r = self::page($from);
        self::assertSame(301, $r->getStatusCode(), $from);
        self::assertSame($to, $r->headers->get('Location'));
        if (!str_starts_with($to, '/c/')) {
            self::assertNotSame('redirect', SeoRouteTable::classify(explode('?', $to)[0])['kind'], 'no chain');
        }
    }

    public static function redirects(): array
    {
        return [
            ['/author', '/portal/author'],
            ['/reviewer?tab=assigned', '/portal/reviewer?tab=assigned'],
            ['/author/', '/portal/author'],
            ['/privacy/', '/privacy'],
            ['/PRIVACY', '/privacy'],
            ['/sypn', '/SYPN'],
            ['/c/some-conf/', '/c/some-conf'],
        ];
    }

    public function test_redirects_cannot_point_off_site(): void
    {
        self::assertSame('/', SeoRouteTable::safeLocation('//evil.example', ''));
        self::assertSame('/', SeoRouteTable::safeLocation('https://evil.example', ''));
        self::assertSame('/', SeoRouteTable::safeLocation('/\\evil.example', ''));
        $r = self::page('//evil.example/');
        self::assertNotSame(301, $r->getStatusCode());
        $r = self::page('/privacy//');
        self::assertSame('/privacy', $r->headers->get('Location'));
    }

    // ---- escaping, structured data --------------------------------------------------------------------------------

    private static function hostileConference(): array
    {
        return [
            'slug' => 'synthetic-conf', 'name' => 'Evil </title><script>alert(1)</script> "Conf" & <b>', 'short_name' => null,
            'tagline' => '</script><img src=x onerror=alert(2)>', 'theme' => null,
            'description' => "## About\nA **synthetic** [research](https://example.com) conference <iframe src=//x></iframe> on graphs.",
            'start_date' => '2027-03-12', 'end_date' => '2027-03-14', 'venue_name' => 'Hall "A" <x>', 'address' => 'Street 1', 'city' => 'Kathmandu',
            'country' => 'NP', 'banner_path' => 'banners/a b.png', 'logo_path' => null, 'website_url' => null, 'status' => 'published',
            'organizers' => [['name' => 'Org <One>', 'website_url' => 'javascript:alert(3)'], ['name' => 'Org Two', 'website_url' => 'https://org.example.com']],
            'keynotes' => ['Dr. Ānanda Śrī', '</script>'],
        ];
    }

    public function test_head_escapes_every_convenor_value(): void
    {
        $c = self::hostileConference();
        $html = SeoHead::render([
            'title' => $c['name'] . ' | Conference Details', 'description' => SeoHead::conferenceDescription($c),
            'canonical' => 'https://conference.example.org/c/synthetic-conf', 'robots' => 'noindex, nofollow',
            'image' => 'https://conference.example.org/files/public/banners/a%20b.png',
            'jsonLd' => ['@context' => 'https://schema.org', '@graph' => [SeoHead::eventJsonLd($c, 'https://conference.example.org/c/synthetic-conf', 'd', null)]],
        ]);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('</title><', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertSame(1, substr_count(strtolower($html), '</script>'), 'only the JSON-LD element closes a script');
        self::assertStringContainsString('&lt;/title&gt;&lt;script&gt;', $html);
        preg_match('#<script type="application/ld\+json" data-seo="1">(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($c['name'], $data['@graph'][0]['name'], 'the value survives escaping');
        self::assertSame(['Dr. Ānanda Śrī', '</script>'], array_column($data['@graph'][0]['performer'], 'name'));
    }

    public function test_event_uses_only_real_facts(): void
    {
        $c = self::hostileConference();
        $e = SeoHead::eventJsonLd($c, 'https://conference.example.org/c/synthetic-conf', 'desc', 'https://conference.example.org/files/public/b.png');
        self::assertSame('2027-03-12', $e['startDate']);
        self::assertSame('2027-03-14', $e['endDate']);
        self::assertSame('Kathmandu', $e['location']['address']['addressLocality']);
        self::assertSame('NP', $e['location']['address']['addressCountry']);
        self::assertArrayNotHasKey('offers', $e);
        self::assertArrayNotHasKey('eventStatus', $e);
        self::assertArrayNotHasKey('aggregateRating', $e);
        self::assertArrayNotHasKey('url', $e['organizer'][0], 'javascript: URL dropped');
        self::assertSame('https://org.example.com', $e['organizer'][1]['url']);
        // No venue, address or city: Google requires a location and none is invented.
        self::assertNull(SeoHead::eventJsonLd(['venue_name' => null, 'address' => '', 'city' => null] + $c, 'u', 'd', null));
    }

    public function test_description_is_plain_text_and_short(): void
    {
        $c = self::hostileConference();
        $d = SeoHead::conferenceDescription($c);
        self::assertLessThanOrEqual(SeoHead::DESCRIPTION_LENGTH, mb_strlen($d));
        self::assertStringContainsString('12–14 March 2027', $d);
        self::assertStringNotContainsString('<', $d);
        self::assertSame('A synthetic research conference on graphs.', SeoHead::plainText('A **synthetic** [research](https://x) conference <b>on</b> graphs.', 200));
        self::assertSame('About A synthetic conference.', SeoHead::plainText("## About

> A _synthetic_ conference.", 200));
        self::assertSame('30 December 2026 – 2 January 2027', SeoHead::dateRange('2026-12-30', '2027-01-02'));
        self::assertSame('30 March – 2 April 2027', SeoHead::dateRange('2027-03-30', '2027-04-02'));
        self::assertSame('5 May 2027', SeoHead::dateRange('2027-05-05', '2027-05-05'));
    }

    // ---- assets from the gateway (SSI) ---------------------------------------------------------------------------

    public function test_behind_the_gateway_the_asset_tags_come_from_its_own_copy(): void
    {
        $plain = (string) self::page('/privacy')->getContent();
        self::assertStringContainsString('src="/assets/index-abc.js"', $plain, 'without the gateway: the shell as built');
        self::assertStringNotContainsString('<!--#', $plain);
        Env::override(['CMS_SSI_ASSETS' => '1']);
        foreach (['/privacy', '/no-such-page', '/login'] as $path) {
            $html = (string) self::page($path)->getContent();
            self::assertStringNotContainsString('/assets/', $html, $path);
            self::assertSame(1, substr_count($html, '<!--#'), $path);
            self::assertStringContainsString(SeoShell::ASSET_INCLUDE . "\n  </head>", $html, $path);
            self::assertStringContainsString('<title data-seo="1">', $html, 'head still filled');
        }
    }

    public function test_gateway_asset_swap_matches_what_vite_writes(): void
    {
        $vite = "<head>\n    <!--seo:end-->\n    <script type=\"module\" crossorigin src=\"/assets/index-CUne3ib4.js\"></script>\n"
            . "    <link rel=\"modulepreload\" crossorigin href=\"/assets/x--5yPbcxH.js\">\n"
            . "    <link rel=\"stylesheet\" crossorigin href=\"/assets/index-DDzr7pDf.css\">\n  </head>";
        preg_match_all(SeoShell::ASSET_TAG, $vite, $m);
        self::assertCount(3, $m[0], 'the Dockerfile extracts the same three tags');
        self::assertSame("<head>\n    <!--seo:end-->\n  " . SeoShell::ASSET_INCLUDE . "\n  </head>", SeoShell::gatewayAssets($vite));
        self::assertSame('<p>no assets</p>', SeoShell::gatewayAssets('<p>no assets</p>'));
    }

    public function test_conference_data_cannot_inject_ssi_commands(): void
    {
        $c = ['name' => '<!--# echo var="http_cookie" --> Conf', 'tagline' => '<!--# include virtual="/api/me" -->'] + self::hostileConference();
        $html = SeoHead::render(['title' => $c['name'], 'description' => SeoHead::conferenceDescription($c), 'canonical' => 'https://c.example.org/c/x',
            'robots' => 'noindex', 'jsonLd' => ['@graph' => [SeoHead::eventJsonLd($c, 'https://c.example.org/c/x', 'd', null)]]]);
        self::assertStringNotContainsString('<!--', $html);
    }

    // ---- sitemap ---------------------------------------------------------------------------------------------------

    public function test_sitemap_xml_is_valid_and_escaped(): void
    {
        $xml = Sitemap::render([
            ['loc' => 'https://conference.example.org/', 'lastmod' => null],
            ['loc' => 'https://conference.example.org/c/a?x=1&y=<2>', 'lastmod' => Sitemap::w3cDate('2026-12-21 10:11:12.345')],
        ]);
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml));
        self::assertSame('http://www.sitemaps.org/schemas/sitemap/0.9', $doc->documentElement->namespaceURI);
        self::assertSame(2, $doc->getElementsByTagName('url')->length);
        self::assertSame('https://conference.example.org/c/a?x=1&y=<2>', $doc->getElementsByTagName('loc')->item(1)->textContent);
        self::assertSame('2026-12-21T10:11:12Z', $doc->getElementsByTagName('lastmod')->item(0)->textContent);
        self::assertSame(1, $doc->getElementsByTagName('lastmod')->length, 'no invented lastmod for static pages');
        self::assertNull(Sitemap::w3cDate(null));
        self::assertNull(Sitemap::w3cDate('not a date'));
    }

    public function test_production_sitemap_refuses_to_publish_an_incomplete_list_when_the_database_is_down(): void
    {
        self::production();
        $r = SeoRoutes::sitemap(self::req('/sitemap.xml'));
        self::assertSame(503, $r->getStatusCode());
    }

    // ---- shell -----------------------------------------------------------------------------------------------------

    public function test_missing_or_unmarked_shell_leaves_the_kernel_404(): void
    {
        file_put_contents($this->shell, '<html><head><title>x</title></head></html>');
        SeoShell::reset();
        self::assertNull(SeoRoutes::page(self::req('/privacy')));
    }

    public function test_every_app_route_is_classified(): void
    {
        $app = (string) file_get_contents(dirname(__DIR__, 3) . '/src/App.tsx');
        preg_match_all('/path=\s*"([^"]+)"/', $app, $m);
        $paths = array_filter($m[1], static fn (string $p) => $p !== '*');
        self::assertGreaterThan(25, count($paths));
        foreach ($paths as $p) {
            $concrete = preg_replace(['/:[A-Za-z]+/', '#/\*$#'], ['x1', '/section'], $p);
            self::assertNotSame('notfound', SeoRouteTable::classify($concrete)['kind'], $p);
        }
        foreach (array_keys(SeoRouteTable::REDIRECTS) as $old) {
            self::assertStringContainsString("'$old'", (string) file_get_contents(dirname(__DIR__, 3) . '/src/pages/portal/sidebarConfig.ts'));
        }
    }
}
