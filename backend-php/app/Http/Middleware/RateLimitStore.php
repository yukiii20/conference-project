<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Env;

/**
 * Fixed-window counters. redis: shared by every server. apcu: shared by the PHP workers of one server.
 * file: local development. When Redis cannot be reached each server counts for itself in APCu, so
 * sign-in and password limits keep working during an outage (at most one allowance per server).
 */
final class RateLimitStore
{
    /** @return array{0: int, 1: int} [hits in the current window, window reset time in ms] */
    public static function increment(string $key, int $windowMs): array
    {
        $now = (int) floor(microtime(true) * 1000);
        if (Env::get('RATE_LIMIT_STORE') === 'redis') {
            $entry = self::redis($key, $windowMs, $now);
            if ($entry !== null) {
                return $entry;
            }
        }
        $useApcu = Env::get('RATE_LIMIT_STORE') !== 'file' && function_exists('apcu_enabled') && apcu_enabled();
        return $useApcu ? self::apcu($key, $windowMs, $now) : self::file($key, $windowMs, $now);
    }

    /** @return array{0: int, 1: int}|null null when Redis is unavailable */
    private static function redis(string $key, int $windowMs, int $now): ?array
    {
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        if ($apcu && apcu_exists('rl-redis-down')) {
            return null;
        }
        try {
            $redis = new \Redis();
            $redis->pconnect((string) Env::get('REDIS_HOST'), (int) Env::get('REDIS_PORT'), 0.25, 'rate-limit');
            $redis->setOption(\Redis::OPT_READ_TIMEOUT, 0.25);
            if (Env::get('REDIS_PASSWORD')) {
                $redis->auth((string) Env::get('REDIS_PASSWORD'));
            }
            // One atomic step, so a counter can never be left without an expiry time. Keys are hashed
            // because some contain email addresses.
            $result = $redis->eval(
                "local n = redis.call('INCR', KEYS[1]) if n == 1 then redis.call('PEXPIRE', KEYS[1], ARGV[1]) end return {n, redis.call('PTTL', KEYS[1])}",
                ['rl:' . hash('sha256', $key), $windowMs],
                1,
            );
            if (!is_array($result)) {
                throw new \RedisException((string) $redis->getLastError());
            }
            return [(int) $result[0], $now + max(0, (int) $result[1])];
        } catch (\RedisException $e) {
            \App\Support\Log::error('Redis is unavailable; this server is counting rate limits by itself.');
            if ($apcu) {
                apcu_store('rl-redis-down', 1, 5);
            }
            return null;
        }
    }

    private static function apcu(string $key, int $windowMs, int $now): array
    {
        $k = 'rl:' . $key;
        $lockKey = $k . ':lock';
        for ($i = 0; $i < 50 && !apcu_add($lockKey, 1, 2); $i++) {
            usleep(1000);
        }
        try {
            $entry = apcu_fetch($k);
            if (!is_array($entry) || $entry[1] <= $now) {
                $entry = [0, $now + $windowMs];
            }
            $entry[0]++;
            apcu_store($k, $entry, (int) ceil(($entry[1] - $now) / 1000) + 1);
            return $entry;
        } finally {
            apcu_delete($lockKey);
        }
    }

    private static function file(string $key, int $windowMs, int $now): array
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms-rate-limit.json';
        $fh = fopen($path, 'c+');
        if ($fh === false) {
            // Fails open (one hit) rather than blocking every user, but never silently.
            \App\Support\Log::error('Rate-limit store file could not be opened; limits are not being counted.');
            return [1, $now + $windowMs];
        }
        try {
            flock($fh, LOCK_EX);
            $data = json_decode((string) stream_get_contents($fh), true) ?: [];
            foreach ($data as $k => $e) {
                if ($e[1] <= $now) {
                    unset($data[$k]);
                }
            }
            $entry = $data[$key] ?? [0, $now + $windowMs];
            $entry[0]++;
            $data[$key] = $entry;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) json_encode($data));
            fflush($fh);
            return $entry;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
