<?php
// LiveCache against a real Redis (run inside the application image; see CONFERENCE_FEATURES_DATABASE_REPORT.md).
//   php tests/cache/redis-integration.php up|down
declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';
use App\Support\LiveCache;
use App\Support\RedisLiveCacheStore;
$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void { echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail = 1; };
$host = getenv('REDIS_HOST') ?: 'lab-redis';
if (($argv[1] ?? 'up') === 'up') {
    LiveCache::$store = $store = new RedisLiveCacheStore($host, 6379, null);
    $raw = new Redis(); $raw->connect($host, 6379); $raw->flushAll();
    $n = 0; $f = static function () use (&$n) { $n++; return ['ballots' => 10000, 'options' => [['id' => 'a', 'votes' => 6000]]]; };
    $a = LiveCache::remember('live:c1:poll:p1:results', 2000, $f); $b = LiveCache::remember('live:c1:poll:p1:results', 2000, $f);
    $check('miss then hit (computed once)', $n === 1 && $a === $b);
    $ttl = $raw->pttl('live:c1:poll:p1:results');
    $check("expiry set in Redis ({$ttl} ms of 2000)", $ttl > 0 && $ttl <= 2000);
    $check('rebuild lock released', $raw->exists('live:c1:poll:p1:results:lock') === 0);
    LiveCache::forget('live:c1:poll:p1:results');
    $check('forget deletes the key', $raw->exists('live:c1:poll:p1:results') === 0);
    // Stampede: 20 child processes miss at the same moment; count how many compute.
    $raw->del('live:c1:stampede', 'live:c1:stampede:lock', 'computed');
    $pids = [];
    for ($i = 0; $i < 20; $i++) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            LiveCache::$store = new RedisLiveCacheStore($host, 6379, null);
            $r = new Redis(); $r->connect($host, 6379);
            LiveCache::remember('live:c1:stampede', 2000, static function () use ($r) { $r->incr('computed'); usleep(60000); return 'v'; });
            exit(0);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $p) pcntl_waitpid($p, $st);
    $computed = (int) $raw->get('computed');
    $check("stampede: 20 simultaneous misses -> {$computed} computation(s) (single-flight)", $computed === 1);
    $keys = $raw->keys('*');
    $check('no secrets in keys: ' . implode(', ', $keys), count(array_filter($keys, static fn ($k) => preg_match('/@|token|[A-Za-z0-9_-]{48}/', $k))) === 0);
    file_put_contents('/tmp/ok', 'x');
} else {
    // Redis has been stopped: the cache must fall back to the database value without errors or long waits.
    // The production path: REDIS_HOST is set (environment), Redis cannot be reached, LiveCache::$store is not overridden.
    LiveCache::$store = null;
    $connected = false;
    $t = microtime(true);
    $v = LiveCache::remember('live:c1:poll:p1:results', 2000, static fn () => 'from-mysql');
    $ms = (microtime(true) - $t) * 1000;
    $check(sprintf('Redis down: value served from the database (%s, %.0f ms)', $connected ? 'connection lost' : 'no connection', $ms), $v === 'from-mysql' && $ms < 1000);
    LiveCache::forget('anything');
    $check('Redis down: forget does not throw', true);
}
exit($fail);
