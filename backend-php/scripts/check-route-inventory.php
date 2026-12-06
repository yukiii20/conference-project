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
    'GET /api/conferences/:parameter/email-log/summary', 'GET /api/conferences/:parameter/email-log/:parameter/preview'];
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
