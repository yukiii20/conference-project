<?php

// Focused isolated contract worker: never load this router outside migration tests.
// These are synthetic test settings, not application or provider credentials.
$_ENV['NODE_ENV'] = $_SERVER['NODE_ENV'] = 'test';
$_ENV['BREVO_WEBHOOK_SECRET'] = $_SERVER['BREVO_WEBHOOK_SECRET'] = 'migration-contract-synthetic-secret-2026';
$_ENV['CLIENT_ORIGIN'] = $_SERVER['CLIENT_ORIGIN'] = 'http://localhost:5275';
putenv('NODE_ENV=test');
// Explicit opt-in for serving HTTP in test mode (see App\Http\Kernel::testModeRefusal).
$_ENV['CMS_TEST_SERVER'] = $_SERVER['CMS_TEST_SERVER'] = '1';
putenv('CMS_TEST_SERVER=1');
putenv('BREVO_WEBHOOK_SECRET=migration-contract-synthetic-secret-2026');
putenv('CLIENT_ORIGIN=http://localhost:5275');

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$file = __DIR__ . '/../public' . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/../public/index.php';
