<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Env;
use App\Core\Json;

/**
 * Optional Redis copy of answers that are the same for every visitor (the public conference pages).
 * Off unless PUBLIC_CACHE_SECONDS > 0 and REDIS_HOST is set. Never use it for anything that depends on who
 * is signed in. If Redis cannot be reached the value is simply computed.
 */
final class SharedCache
{
    public static function remember(string $key, callable $compute): mixed
    {
        $ttl = (int) (Env::raw('PUBLIC_CACHE_SECONDS') ?? 0);
        if ($ttl <= 0 || !Env::get('REDIS_HOST') || !extension_loaded('redis')) {
            return $compute();
        }
        $redis = null;
        try {
            $redis = new \Redis();
            $redis->pconnect((string) Env::get('REDIS_HOST'), (int) Env::get('REDIS_PORT'), 0.25, 'shared-cache');
            $redis->setOption(\Redis::OPT_READ_TIMEOUT, 0.25);
            if (Env::get('REDIS_PASSWORD')) {
                $redis->auth((string) Env::get('REDIS_PASSWORD'));
            }
            $hit = $redis->get('cache:' . $key);
            if (is_string($hit)) {
                return json_decode($hit, true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (\Throwable) {
            return $compute();
        }
        $value = $compute();
        try {
            $redis->setex('cache:' . $key, $ttl, Json::encode($value));   // the API's own date and number format
        } catch (\Throwable) {
        }
        return $value;
    }
}
