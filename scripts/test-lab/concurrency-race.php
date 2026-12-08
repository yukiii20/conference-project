<?php
// Concurrency race harness for the Docker TEST copy only (synthetic data). Run inside a test-copy app container by
// scripts/test-lab/concurrency-race.sh: many processes call the real application code at the same instant.
//   php concurrency-race.php <scenario> <userId> <conferenceId> <categoryId> <startAtUnixMs>
// Prints one line: "<outcome> <detail>" where outcome is ok, conflict, or error.
declare(strict_types=1);

require '/var/www/html/vendor/autoload.php';

use App\Modules\Registration\RegistrationCore;

if (getenv('DB_NAME') !== 'conference_cms_scale') {
    fwrite(STDERR, "Refusing: not the test copy\n");
    exit(2);
}
[, $scenario, $userId, $conferenceId, $categoryId, $startAt] = $argv;
while ((int) (microtime(true) * 1000) < (int) $startAt) {
    usleep(500);
}
try {
    if ($scenario !== 'register') {
        throw new RuntimeException('unknown scenario');
    }
    $r = RegistrationCore::register($conferenceId, $userId, $categoryId);
    echo 'ok ', $r['registration_number'], "\n";
} catch (\App\Core\ConflictError $e) {
    echo 'conflict ', $e->getMessage(), "\n";
} catch (\Throwable $e) {
    echo 'error ', get_class($e), ' ', ($e->errno ?? ''), ' ', substr($e->getMessage(), 0, 120), "\n";
}
