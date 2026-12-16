<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Env;
use App\Core\Json;

/**
 * Short-lived shared cache for values many people request every few seconds and that are the same for all of them
 * (poll totals, a session's approved questions, a conference's attendance totals). MySQL stays the only record:
 * nothing is ever written here first, and a missing, broken or unreachable Redis just means the value is computed.
 *
 * - Keys are scoped by conference (`live:<conference>:…`) and never contain tokens, e-mail addresses or user ids;
 *   cached values hold no secrets (no QR tokens, no voter identities).
 * - Expiry is short (seconds); callers delete keys after their transaction has committed (forget()), so a change a
 *   person just made is visible on their next refresh. Votes are not invalidated one by one: poll totals may be up
 *   to their TTL old while voting is open, and are exact immediately after the poll closes.
 * - Stampede protection: on a miss only one process rebuilds (SET NX lock); the others wait briefly for its value
 *   and, if it does not arrive, compute it themselves rather than wait longer.
 * Off when REDIS_HOST is unset, LIVE_CACHE=off, the redis extension is missing, or under NODE_ENV=test.
 */
final class LiveCache
{
    /** Test hook: an in-memory store, or null to use Redis. */
    public static ?LiveCacheStore $store = null;
    private static ?LiveCacheStore $redis = null;
    private static bool $redisFailed = false;

    public static function remember(string $key, int $ttlMs, callable $compute): mixed
    {
        $store = self::store();
        if ($store === null) {
            return $compute();
        }
        try {
            $hit = $store->get($key);
            if ($hit !== null) {
                return json_decode($hit, true, 512, JSON_THROW_ON_ERROR);
            }
            if (!$store->setNx($key . ':lock', '1', 3000)) {
                for ($i = 0; $i < 4; $i++) {
                    usleep(40_000);
                    $hit = $store->get($key);
                    if ($hit !== null) {
                        return json_decode($hit, true, 512, JSON_THROW_ON_ERROR);
                    }
                }
                return $compute();
            }
        } catch (\Throwable) {
            return $compute();
        }
        try {
            $value = $compute();
        } catch (\Throwable $e) {
            try { $store->del($key . ':lock'); } catch (\Throwable) {}
            throw $e;
        }
        try {
            $store->set($key, Json::encode($value), $ttlMs);
            $store->del($key . ':lock');
        } catch (\Throwable) {
        }
        // Same shape as a cache hit (dates as the API's ISO strings), so a response never depends on hit or miss.
        return json_decode(Json::encode($value), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Call after the transaction that changed the data has committed. Never throws. */
    public static function forget(string ...$keys): void
    {
        $store = self::store();
        if ($store === null || $keys === []) {
            return;
        }
        try {
            $store->del(...$keys);
        } catch (\Throwable) {
        }
    }

    public static function pollKey(string $conferenceId, string $pollId): string
    {
        return "live:{$conferenceId}:poll:{$pollId}:results";
    }

    public static function questionsKey(string $conferenceId, string $sessionId, string $sort): string
    {
        return "live:{$conferenceId}:session:{$sessionId}:questions:" . ($sort === 'recent' ? 'recent' : 'votes');
    }

    /** @return list<string> both sort orders */
    public static function questionKeys(string $conferenceId, string $sessionId): array
    {
        return [self::questionsKey($conferenceId, $sessionId, 'votes'), self::questionsKey($conferenceId, $sessionId, 'recent')];
    }

    public static function attendanceKey(string $conferenceId, string $date): string
    {
        return "live:{$conferenceId}:attendance:summary:{$date}";
    }

    private static function store(): ?LiveCacheStore
    {
        if (self::$store !== null) {
            return self::$store;
        }
        if (self::$redisFailed || Env::isTest() || strtolower((string) (Env::raw('LIVE_CACHE') ?? 'on')) === 'off'
            || !Env::get('REDIS_HOST') || !extension_loaded('redis')) {
            return null;
        }
        if (self::$redis === null) {
            try {
                self::$redis = new RedisLiveCacheStore((string) Env::get('REDIS_HOST'), (int) (Env::get('REDIS_PORT') ?: 6379), Env::get('REDIS_PASSWORD') ?: null);
            } catch (\Throwable) {
                self::$redisFailed = true; // for the rest of this request: no repeated 250 ms connect attempts
                return null;
            }
        }
        return self::$redis;
    }
}
