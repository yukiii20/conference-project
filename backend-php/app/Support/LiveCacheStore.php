<?php

declare(strict_types=1);

namespace App\Support;

/** Storage behind LiveCache (Redis in production, memory in tests). */
interface LiveCacheStore
{
    public function get(string $key): ?string;
    public function set(string $key, string $value, int $ttlMs): void;
    public function setNx(string $key, string $value, int $ttlMs): bool;
    public function del(string ...$keys): void;
}
