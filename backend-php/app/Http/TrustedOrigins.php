<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Env;

/**
 * The explicit browser-origin allow-list: CLIENT_ORIGIN (canonical, used for links) plus any
 * exact origins in CLIENT_ORIGINS (comma-separated). No wildcards, paths or "null".
 *
 * Used for the state-changing-request origin check and for CORS (the matching request origin is
 * echoed; otherwise the canonical CLIENT_ORIGIN is sent, as the Node reference always did).
 * Intentional difference from the frozen Node reference, which accepts exactly one origin.
 */
final class TrustedOrigins
{
    /** @return array{0: list<string>, 1: ?string} [normalised origins, error] */
    public static function parse(?string $raw, bool $requireHttps): array
    {
        $origins = [];
        foreach (explode(',', (string) $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $normalised = self::normalise($part);
            if ($normalised === null) {
                return [[], "\"$part\" is not an exact origin like https://app.example.org or http://127.0.0.1:5276 (no wildcard, path or trailing slash)."];
            }
            if ($requireHttps && !str_starts_with($normalised, 'https://')) {
                return [[], "\"$part\" must use https:// in production."];
            }
            $origins[] = $normalised;
        }
        return [array_values(array_unique($origins)), null];
    }

    /** Browser-style serialisation: lowercase scheme and host, default port dropped. */
    public static function normalise(string $origin): ?string
    {
        if (!preg_match('#^(https?)://(\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::(\d{1,5}))?$#i', $origin, $m)) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $host = strtolower($m[2]);
        $port = $m[3] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return null;
        }
        if (($scheme === 'http' && $port === '80') || ($scheme === 'https' && $port === '443')) {
            $port = '';
        }
        return $scheme . '://' . $host . ($port === '' ? '' : ':' . $port);
    }

    /** @return list<string> */
    public static function all(): array
    {
        $canonical = self::normalise((string) Env::get('CLIENT_ORIGIN'));
        $extra = Env::get('CLIENT_ORIGINS') ?? [];
        return array_values(array_unique(array_filter([$canonical, ...$extra])));
    }

    public static function isAllowed(?string $origin): bool
    {
        if ($origin === null || $origin === '') {
            return false;
        }
        $normalised = self::normalise($origin);
        return $normalised !== null && in_array($normalised, self::all(), true);
    }

    /** The Access-Control-Allow-Origin value for this request. */
    public static function corsOrigin(?string $requestOrigin): string
    {
        return self::isAllowed($requestOrigin) ? (string) self::normalise((string) $requestOrigin) : (string) Env::get('CLIENT_ORIGIN');
    }
}
