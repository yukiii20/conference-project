<?php

declare(strict_types=1);

use App\Http\Routes;

require dirname(__DIR__) . '/vendor/autoload.php';

$signature = static fn (string $method, string $path): string =>
    $method . ' ' . preg_replace('/:[A-Za-z0-9_]+/', ':parameter', rtrim($path, '/'));
$canonical = ['GET /api/health', 'GET /files/public/*'];
foreach (file(dirname(__DIR__, 2) . '/PHP_MIGRATION_PLAN.md') as $line) {
    if (preg_match('/^\| \d+ \| ([A-Z]+) \| `([^`]+)` \|/', $line, $parts)) {
        $canonical[] = $signature($parts[1], $parts[2]);
    }
}
$mounted = [];
foreach ((new Routes())->mounts() as [$prefix, , $router]) {
    foreach ($router->describe() as $route) {
        $mounted[] = $signature($route['method'], $prefix . $route['path']);
    }
}
// PHP-only routes added after the migration for approved security features (HARDENING_PROGRESS.md).
// They are not part of the 368-route Node contract; any other extra route still fails this check.
// Also the email page's summary and preview (2026-12-06, EMAIL_SYSTEM_GUIDE.md section 7).
$phpOnly = ['POST /api/auth/verify-email', 'POST /api/auth/resend-verification',
    'GET /api/admin/email-log/summary', 'GET /api/admin/email-log/:parameter/preview',
    'GET /api/conferences/:parameter/email-log/summary', 'GET /api/conferences/:parameter/email-log/:parameter/preview',
    // The 2026-12-15 conference features (QR attendance, certificate verification, live Q&A and polls), 34 routes,
    // each listed in CONFERENCE_FEATURES_ARCHITECTURE.md section 3 and verified by scripts/test-lab/feature-api.mjs.
    'GET /api/conferences/:parameter/attendance/summary',
    'GET /api/conferences/:parameter/attendance/sessions',
    'GET /api/conferences/:parameter/attendance/attendees',
    'GET /api/conferences/:parameter/attendance/export.csv',
    'GET /api/conferences/:parameter/attendance/export.xlsx',
    'GET /api/conferences/:parameter/sessions/:parameter/attendance',
    'POST /api/conferences/:parameter/attendance/corrections',
    'GET /api/conferences/:parameter/attendance/corrections',
    'PUT /api/conferences/:parameter/sessions/:parameter/attendance-settings',
    'GET /api/conferences/:parameter/registrations/:parameter/ticket',
    'POST /api/conferences/:parameter/registrations/:parameter/ticket/revoke',
    'POST /api/conferences/:parameter/registrations/:parameter/ticket/reissue',
    'PATCH /api/conferences/:parameter/sessions/:parameter/questions/:parameter/highlight',
    'PUT /api/conferences/:parameter/sessions/:parameter/qa-settings',
    'GET /api/conferences/:parameter/sessions/:parameter/questions/history',
    'GET /api/conferences/:parameter/sessions/:parameter/questions/export.csv',
    'GET /api/conferences/:parameter/audience/sessions/:parameter/live',
    'PUT /api/conferences/:parameter/audience/polls/:parameter/vote',
    'GET /api/conferences/:parameter/sessions/:parameter/live/moderate',
    'GET /api/conferences/:parameter/sessions/:parameter/live/display',
    'GET /api/conferences/:parameter/sessions/:parameter/polls',
    'POST /api/conferences/:parameter/sessions/:parameter/polls',
    'PUT /api/conferences/:parameter/sessions/:parameter/polls/:parameter',
    'DELETE /api/conferences/:parameter/sessions/:parameter/polls/:parameter',
    'POST /api/conferences/:parameter/sessions/:parameter/polls/:parameter/open',
    'POST /api/conferences/:parameter/sessions/:parameter/polls/:parameter/close',
    'PATCH /api/conferences/:parameter/sessions/:parameter/polls/:parameter/visibility',
    'GET /api/conferences/:parameter/sessions/:parameter/polls/:parameter/export.csv',
    'POST /api/conferences/:parameter/certificates/manual',
    'POST /api/conferences/:parameter/certificates/:parameter/reissue',
    'GET /api/conferences/:parameter/certificates/:parameter/history',
    'GET /api/conferences/:parameter/certificates/eligibility',
    'GET /api/conferences/:parameter/my-certificate-eligibility',
    'GET /api/certificates/verify/:parameter',
    // Search-engine support (2026-12-23, SEO_IMPLEMENTATION_GUIDE.md): robots.txt, sitemap.xml and the React pages
    // ("GET " is "/" after the trailing slash is removed). Not API routes; /api and /files never reach them.
    'GET /robots.txt', 'GET /sitemap.xml', 'GET ', 'GET /*'];
$missing = array_diff($canonical, $mounted);
$unexpected = array_diff($mounted, $canonical, $phpOnly);
$missingPhpOnly = array_diff($phpOnly, $mounted);
$duplicates = array_filter(array_count_values($mounted), static fn (int $count) => $count > 1);
printf("%d canonical signatures, %d matching PHP signatures.\n", count($canonical), count(array_intersect(array_unique($mounted), $canonical)));
printf("%d documented PHP-only routes mounted.
", count(array_intersect($phpOnly, $mounted)));
foreach (['Missing' => [...$missing, ...$missingPhpOnly], 'Unexpected' => $unexpected, 'Duplicate' => array_keys($duplicates)] as $label => $routes) {
    foreach ($routes as $route) {
        fwrite(STDERR, "$label: $route\n");
    }
}
exit(count($canonical) === 368 && $missing === [] && $missingPhpOnly === [] && $unexpected === [] && $duplicates === [] ? 0 : 1);
