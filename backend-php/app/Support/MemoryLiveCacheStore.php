<?php

declare(strict_types=1);

namespace App\Support;

/** In-memory store for tests (and a reference for the expected semantics). */
final class MemoryLiveCacheStore implements LiveCacheStore
{
    /** @var array<string, array{0:string,1:float}> */
    public array $data = [];
    public bool $broken = false;
    public int $gets = 0;

    public function get(string $key): ?string
    {
        $this->check();
        $this->gets++;
        $e = $this->data[$key] ?? null;
        if ($e === null || $e[1] < microtime(true)) {
            unset($this->data[$key]);
            return null;
        }
        return $e[0];
    }

    public function set(string $key, string $value, int $ttlMs): void
    {
        $this->check();
        $this->data[$key] = [$value, microtime(true) + $ttlMs / 1000];
    }

    public function setNx(string $key, string $value, int $ttlMs): bool
    {
        if ($this->get($key) !== null) {
            return false;
        }
        $this->set($key, $value, $ttlMs);
        return true;
    }

    public function del(string ...$keys): void
    {
        $this->check();
        foreach ($keys as $k) {
            unset($this->data[$k]);
        }
    }

    private function check(): void
    {
        if ($this->broken) {
            throw new \RuntimeException('store unavailable');
        }
    }
}
