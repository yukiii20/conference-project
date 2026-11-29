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
$missing = array_diff($canonical, $mounted);
$unexpected = array_diff($mounted, $canonical);
$duplicates = array_filter(array_count_values($mounted), static fn (int $count) => $count > 1);
printf("%d canonical signatures, %d matching PHP signatures.\n", count($canonical), count(array_unique($mounted)) - count(array_unique($unexpected)));
foreach (['Missing' => $missing, 'Unexpected' => $unexpected, 'Duplicate' => array_keys($duplicates)] as $label => $routes) {
    foreach ($routes as $route) {
        fwrite(STDERR, "$label: $route\n");
    }
}
exit(count($canonical) === 368 && $missing === [] && $unexpected === [] && $duplicates === [] ? 0 : 1);
