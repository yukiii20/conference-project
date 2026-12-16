<?php

declare(strict_types=1);

namespace App\Support;

final class RedisLiveCacheStore implements LiveCacheStore
{
    private \Redis $redis;

    public function __construct(string $host, int $port, ?string $password)
    {
        $this->redis = new \Redis();
        $this->redis->pconnect($host, $port, 0.25, 'live-cache');
        $this->redis->setOption(\Redis::OPT_READ_TIMEOUT, 0.25);
        if ($password !== null && $password !== '') {
            $this->redis->auth($password);
        }
    }

    public function get(string $key): ?string
    {
        $v = $this->redis->get($key);
        return is_string($v) ? $v : null;
    }

    public function set(string $key, string $value, int $ttlMs): void
    {
        $this->redis->set($key, $value, ['px' => $ttlMs]);
    }

    public function setNx(string $key, string $value, int $ttlMs): bool
    {
        return (bool) $this->redis->set($key, $value, ['nx', 'px' => $ttlMs]);
    }

    public function del(string ...$keys): void
    {
        $this->redis->del($keys);
    }
}
