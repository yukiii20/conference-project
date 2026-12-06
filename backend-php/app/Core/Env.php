<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Port of server/src/config/env.ts: the same variable names, defaults and refusal rules,
 * so the Render dashboard values carry over unchanged. NODE_ENV is still the switch for
 * development/test/production (APP_ENV is read only when NODE_ENV is absent).
 */
final class Env
{
    /** Databases holding real operational data (never used by tests or contract servers). */
    public const WORKING_DATABASES = ['conference_cms_local'];

    /** @var array<string,mixed>|null */
    private static ?array $values = null;

    private const WEAK_SESSION_SECRETS = ['changeme', 'change-me', 'secret', 'dev-secret', 'development'];

    public static function raw(string $key): ?string
    {
        $v = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);
        if ($v === false || $v === null) {
            return null;
        }
        return (string) $v;
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$values === null) {
            [$values, $issues] = self::parse();
            if ($issues !== []) {
                $lines = ['Invalid environment configuration:'];
                foreach ($issues as [$path, $message]) {
                    $lines[] = "  {$path}: {$message}";
                }
                fwrite(STDERR, implode("\n", $lines) . "\n");
                exit(1);
            }
            self::$values = $values;
        }
        return self::$values;
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key] ?? null;
    }

    public static function isProduction(): bool
    {
        return self::get('NODE_ENV') === 'production';
    }

    public static function isTest(): bool
    {
        return self::get('NODE_ENV') === 'test';
    }

    /** For tests: override values after parsing. */
    public static function override(array $values): void
    {
        self::all();
        self::$values = array_merge(self::$values, $values);
    }

    public static function reset(): void
    {
        self::$values = null;
    }

    /** @return array{0: array<string,mixed>, 1: list<array{0:string,1:string}>} */
    public static function parse(): array
    {
        $issues = [];
        $v = [];
        $str = fn (string $k): ?string => self::raw($k);
        $nonEmpty = function (string $k) use (&$issues, $str): string {
            $x = $str($k);
            if ($x === null) {
                $issues[] = [$k, 'Invalid input: expected string, received undefined'];
                return '';
            }
            if ($x === '') {
                $issues[] = [$k, 'Too small: expected string to have >=1 characters'];
            }
            return $x;
        };
        $posInt = function (string $k, ?int $default) use (&$issues, $str): ?int {
            $x = $str($k);
            if ($x === null) {
                return $default;
            }
            $n = JsNumber::from($x);
            if (!is_finite($n) || floor($n) !== $n || $n <= 0) {
                $issues[] = [$k, 'Invalid input'];
                return $default;
            }
            return (int) $n;
        };
        $bool = fn (string $k): bool => $str($k) === 'true';
        $optionalSecret = function (string $k) use (&$issues, $str): ?string {
            $x = $str($k);
            if ($x === null || $x === '') {
                return null;
            }
            if (strlen($x) < 24) {
                $issues[] = [$k, "{$k} must be at least 24 characters."];
            }
            return $x;
        };
        $url = function (string $k, ?string $default) use (&$issues, $str): ?string {
            $x = $str($k);
            if ($x === null) {
                return $default;
            }
            if (!preg_match('#^[a-z][a-z0-9+.-]*://[^\s/?\#]+#i', $x)) {
                $issues[] = [$k, 'Invalid URL'];
            }
            return $x;
        };

        $v['DB_HOST'] = $nonEmpty('DB_HOST');
        $v['DB_PORT'] = $posInt('DB_PORT', 3306);
        $v['DB_USER'] = $nonEmpty('DB_USER');
        $v['DB_PASSWORD'] = $nonEmpty('DB_PASSWORD');
        $v['DB_NAME'] = $nonEmpty('DB_NAME');
        $v['DB_POOL_SIZE'] = $posInt('DB_POOL_SIZE', 20);
        $v['DB_SSL'] = $bool('DB_SSL');
        $v['DB_SSL_CA'] = $str('DB_SSL_CA');
        $v['DB_SSL_CA_PATH'] = $str('DB_SSL_CA_PATH');

        $secret = $str('SESSION_SECRET');
        if ($secret === null || strlen($secret) < 16) {
            $issues[] = ['SESSION_SECRET', 'SESSION_SECRET must be at least 16 characters.'];
        }
        $v['SESSION_SECRET'] = $secret ?? '';

        $v['CLIENT_ORIGIN'] = $url('CLIENT_ORIGIN', null);
        if ($v['CLIENT_ORIGIN'] === null) {
            $issues[] = ['CLIENT_ORIGIN', 'Invalid input: expected string, received undefined'];
        }
        $v['PORT'] = $posInt('PORT', 4000);

        $nodeEnv = $str('NODE_ENV') ?? self::mapAppEnv($str('APP_ENV')) ?? 'development';
        if (!in_array($nodeEnv, ['development', 'test', 'production'], true)) {
            $issues[] = ['NODE_ENV', 'Invalid option: expected one of "development"|"test"|"production"'];
        }
        $v['NODE_ENV'] = $nodeEnv;
        // The PHP backend never connects to the Node reference databases (AGENTS.md).
        if (in_array(strtolower((string) $v['DB_NAME']), ['conference_cms_test'], true)
            || ($nodeEnv !== 'production' && strtolower((string) $v['DB_NAME']) === 'conference_cms')) {
            $issues[] = ['DB_NAME', 'This database is reserved for the Node reference backend; use a dedicated PHP database.'];
        }
        // The working database holds real data: test mode (no rate limits, fixture tooling,
        // contract servers) must never run against it. See DATABASE_SETUP.md.
        if ($nodeEnv === 'test' && in_array(strtolower((string) $v['DB_NAME']), self::WORKING_DATABASES, true)) {
            $issues[] = ['DB_NAME', 'NODE_ENV=test must never use the working database; use conference_cms_php_verify.'];
        }
        $v['TRUST_PROXY'] = $str('TRUST_PROXY');
        $trustProxyError = \App\Http\Kernel::trustProxyError($v['TRUST_PROXY']);
        if ($trustProxyError !== null) {
            $issues[] = ['TRUST_PROXY', $trustProxyError];
        }

        // Additional exact browser origins (App\Http\TrustedOrigins). Not present in the Node reference.
        if ($v['CLIENT_ORIGIN'] !== null && \App\Http\TrustedOrigins::normalise($v['CLIENT_ORIGIN']) === null) {
            $issues[] = ['CLIENT_ORIGIN', 'CLIENT_ORIGIN must be an exact origin (scheme://host[:port], no path or trailing slash).'];
        }
        [$origins, $originsError] = \App\Http\TrustedOrigins::parse($str('CLIENT_ORIGINS'), $nodeEnv === 'production');
        if ($originsError !== null) {
            $issues[] = ['CLIENT_ORIGINS', $originsError];
        }
        $v['CLIENT_ORIGINS'] = $origins;

        $mode = $str('EMAIL_MODE') ?? 'console';
        if (!in_array($mode, ['console', 'smtp', 'brevo'], true)) {
            $issues[] = ['EMAIL_MODE', 'Invalid option: expected one of "console"|"smtp"|"brevo"'];
        }
        $v['EMAIL_MODE'] = $mode;
        $v['SMTP_HOST'] = $str('SMTP_HOST');
        $v['SMTP_PORT'] = $posInt('SMTP_PORT', null);
        $v['SMTP_SECURE'] = $bool('SMTP_SECURE');
        // Refuse to send over a connection that did not negotiate TLS (STARTTLS downgrade protection).
        // On by default in production; a local mail catcher usually speaks plain SMTP.
        $requireTls = $str('SMTP_REQUIRE_TLS');
        if ($requireTls !== null && $requireTls !== '' && !in_array($requireTls, ['true', 'false'], true)) {
            $issues[] = ['SMTP_REQUIRE_TLS', 'Invalid option: expected one of "true"|"false"'];
        }
        $v['SMTP_REQUIRE_TLS'] = ($requireTls === null || $requireTls === '') ? $nodeEnv === 'production' : $requireTls === 'true';
        $v['SMTP_USER'] = $str('SMTP_USER');
        $v['SMTP_PASS'] = $str('SMTP_PASS');
        $v['MAIL_FROM'] = $str('MAIL_FROM');
        $v['BREVO_API_KEY'] = $str('BREVO_API_KEY');
        // Which IP version reaches Brevo: '' (system default), '4' or '6' (App\Email\EmailDelivery::brevoClient).
        $ipVersion = $str('BREVO_IP_VERSION') ?? '';
        if (!in_array($ipVersion, ['', '4', '6'], true)) {
            $issues[] = ['BREVO_IP_VERSION', 'Invalid option: expected "4", "6" or empty'];
        }
        $v['BREVO_IP_VERSION'] = $ipVersion;
        $v['CRON_SECRET'] = $optionalSecret('CRON_SECRET');
        $v['BREVO_WEBHOOK_SECRET'] = $optionalSecret('BREVO_WEBHOOK_SECRET');
        // Query-string tokens end up in proxy and access logs; accepted only when explicitly allowed.
        $v['BREVO_WEBHOOK_ALLOW_QUERY_TOKEN'] = $bool('BREVO_WEBHOOK_ALLOW_QUERY_TOKEN');

        // Email safety (App\Email\EmailSafety). Not present in the Node reference.
        [$allowList, $allowListError] = \App\Email\EmailSafety::parseAllowList($str('EMAIL_ALLOWED_RECIPIENTS'));
        if ($allowListError !== null) {
            $issues[] = ['EMAIL_ALLOWED_RECIPIENTS', $allowListError];
        }
        $v['EMAIL_ALLOWED_RECIPIENTS'] = $allowList;
        // 'open': the operational copy delivers to any real recipient (reserved test domains are still refused), like
        // production. Honoured only on a working database outside test mode (App\Email\EmailSafety::openDelivery).
        $recipients = $str('EMAIL_RECIPIENTS') ?? '';
        if (!in_array($recipients, ['', 'allow-list', 'open'], true)) {
            $issues[] = ['EMAIL_RECIPIENTS', 'Invalid option: expected "allow-list" (default) or "open"'];
        }
        if ($recipients === 'open' && $nodeEnv === 'test') {
            $issues[] = ['EMAIL_RECIPIENTS', 'EMAIL_RECIPIENTS=open is not allowed when NODE_ENV=test.'];
        }
        $v['EMAIL_RECIPIENTS'] = $recipients === 'open' ? 'open' : 'allow-list';
        $workerFlag = $str('EMAIL_WORKER_ENABLED');
        $workerFlag = ($workerFlag === null || $workerFlag === '') ? null : $workerFlag;
        if ($workerFlag !== null && !in_array($workerFlag, ['true', 'false'], true)) {
            $issues[] = ['EMAIL_WORKER_ENABLED', 'Invalid option: expected one of "true"|"false"'];
        }
        $v['EMAIL_WORKER_ENABLED'] = $workerFlag;
        $notBeforeRaw = $str('EMAIL_WORKER_NOT_BEFORE');
        $v['EMAIL_WORKER_NOT_BEFORE'] = \App\Email\EmailSafety::parseNotBefore($notBeforeRaw);
        if ($notBeforeRaw !== null && trim($notBeforeRaw) !== '' && $v['EMAIL_WORKER_NOT_BEFORE'] === null) {
            $issues[] = ['EMAIL_WORKER_NOT_BEFORE', 'Use an ISO-8601 time with a zone, e.g. 2026-12-01T00:00:00Z.'];
        }
        $v['EMAIL_DAILY_LIMIT'] = $posInt('EMAIL_DAILY_LIMIT', \App\Email\EmailQuota::DEFAULT_DAILY_LIMIT);
        // Accounts created at or after this instant must confirm their email (App\Modules\Auth\EmailVerification).
        $verifyFromRaw = $str('EMAIL_VERIFICATION_ENFORCED_FROM');
        $v['EMAIL_VERIFICATION_ENFORCED_FROM'] = \App\Email\EmailSafety::parseNotBefore($verifyFromRaw);
        if ($verifyFromRaw !== null && trim($verifyFromRaw) !== '' && $v['EMAIL_VERIFICATION_ENFORCED_FROM'] === null) {
            $issues[] = ['EMAIL_VERIFICATION_ENFORCED_FROM', 'Use an ISO-8601 time with a zone, e.g. 2026-12-01T00:00:00Z.'];
        }
        if ($nodeEnv === 'production' && $v['EMAIL_VERIFICATION_ENFORCED_FROM'] !== null
            && $v['EMAIL_VERIFICATION_ENFORCED_FROM'] > gmdate('Y-m-d H:i:s.v')) {
            // A future date would silently switch verification off for every new account.
            $issues[] = ['EMAIL_VERIFICATION_ENFORCED_FROM', 'Must not be in the future in production.'];
        }
        // Every emailed link is APP_URL + '/path': a trailing slash would give '//path'.
        $v['APP_URL'] = rtrim((string) $url('APP_URL', 'http://localhost:5173'), '/');
        $v['STORAGE_DIR'] = $str('STORAGE_DIR') ?: ($str('STORAGE_ROOT') ?: null);

        $driver = $str('STORAGE_DRIVER') ?? 'local';
        if (!in_array($driver, ['local', 's3', 'r2'], true)) {
            $issues[] = ['STORAGE_DRIVER', 'Invalid option: expected one of "local"|"s3"|"r2"'];
        }
        $v['STORAGE_DRIVER'] = $driver;
        $v['S3_ENDPOINT'] = ($str('S3_ENDPOINT') ?? '') === '' ? null : $url('S3_ENDPOINT', null);
        foreach (['S3_REGION', 'S3_BUCKET', 'S3_ACCESS_KEY_ID', 'S3_SECRET_ACCESS_KEY', 'R2_ACCOUNT_ID',
            'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY', 'R2_BUCKET'] as $k) {
            $v[$k] = $str($k);
        }
        $fps = $str('S3_FORCE_PATH_STYLE');
        $v['S3_FORCE_PATH_STYLE'] = ($fps === '' ? null : $fps);
        if ($v['S3_FORCE_PATH_STYLE'] !== null && !in_array($v['S3_FORCE_PATH_STYLE'], ['true', 'false'], true)) {
            $issues[] = ['S3_FORCE_PATH_STYLE', 'Invalid option: expected one of "true"|"false"'];
        }
        $rateLimitStore = $str('RATE_LIMIT_STORE') ?: ($nodeEnv === 'production' ? 'apcu' : 'file');
        if (!in_array($rateLimitStore, ['apcu', 'file', 'redis'], true)) {
            $issues[] = ['RATE_LIMIT_STORE', 'Invalid option: expected one of "apcu"|"file"|"redis"'];
        }
        if ($nodeEnv === 'production' && $rateLimitStore === 'file') {
            $issues[] = ['RATE_LIMIT_STORE', 'RATE_LIMIT_STORE must be apcu (one server) or redis (several) in production.'];
        }
        if ($nodeEnv === 'production' && (!function_exists('apcu_enabled') || !apcu_enabled())) {
            $issues[] = ['RATE_LIMIT_STORE', 'The APCu extension must be enabled in production.'];
        }
        $v['RATE_LIMIT_STORE'] = $rateLimitStore;
        $v['REDIS_HOST'] = $str('REDIS_HOST');
        $v['REDIS_PORT'] = $posInt('REDIS_PORT', 6379);
        $v['REDIS_PASSWORD'] = $str('REDIS_PASSWORD');
        if ($rateLimitStore === 'redis' && (!$v['REDIS_HOST'] || !extension_loaded('redis'))) {
            $issues[] = ['REDIS_HOST', 'RATE_LIMIT_STORE=redis needs REDIS_HOST and the PHP redis extension.'];
        }
        $v['LOG_LEVEL'] = $str('LOG_LEVEL') ?: 'info';

        // superRefine rules, same order and messages as env.ts.
        if ($mode === 'smtp') {
            // A local mail catcher needs no login; real SMTP in production does.
            $smtpRequired = $nodeEnv === 'production' ? ['SMTP_HOST', 'SMTP_USER', 'SMTP_PASS', 'MAIL_FROM'] : ['SMTP_HOST', 'MAIL_FROM'];
            foreach ($smtpRequired as $k) {
                if (!$v[$k]) {
                    $issues[] = [$k, "{$k} is required when EMAIL_MODE=smtp."];
                }
            }
        }
        if ($mode === 'brevo') {
            if (!$v['BREVO_API_KEY']) {
                $issues[] = ['BREVO_API_KEY', 'BREVO_API_KEY is required when EMAIL_MODE=brevo.'];
            }
            if (!$v['MAIL_FROM']) {
                $issues[] = ['MAIL_FROM', 'MAIL_FROM is required when EMAIL_MODE=brevo (must be a Brevo-verified sender).'];
            }
        }
        if ($driver === 's3' || $driver === 'r2') {
            $s3Complete = $v['S3_BUCKET'] && $v['S3_ACCESS_KEY_ID'] && $v['S3_SECRET_ACCESS_KEY'];
            $r2Complete = $v['R2_ACCOUNT_ID'] && $v['R2_BUCKET'] && $v['R2_ACCESS_KEY_ID'] && $v['R2_SECRET_ACCESS_KEY'];
            if (!$s3Complete && !$r2Complete) {
                foreach (['S3_BUCKET', 'S3_ACCESS_KEY_ID', 'S3_SECRET_ACCESS_KEY'] as $k) {
                    if (!$v[$k]) {
                        $issues[] = [$k, "{$k} is required when STORAGE_DRIVER={$driver}."];
                    }
                }
            }
            if ($s3Complete && !$v['S3_ENDPOINT'] && !$v['S3_REGION']) {
                $issues[] = ['S3_REGION', 'Set S3_ENDPOINT (R2, B2, MinIO) or S3_REGION (AWS S3).'];
            }
        }
        if ($v['DB_SSL'] && !$v['DB_SSL_CA'] && !$v['DB_SSL_CA_PATH']) {
            $issues[] = ['DB_SSL_CA', 'DB_SSL_CA (or DB_SSL_CA_PATH) is required when DB_SSL=true.'];
        }
        if ($nodeEnv === 'production') {
            if (strlen($v['SESSION_SECRET']) < 32 || in_array(strtolower($v['SESSION_SECRET']), self::WEAK_SESSION_SECRETS, true)) {
                $issues[] = ['SESSION_SECRET', 'SESSION_SECRET must be a strong, unique value (32+ characters) in production.'];
            }
            if (!str_starts_with((string) $v['CLIENT_ORIGIN'], 'https://')) {
                $issues[] = ['CLIENT_ORIGIN', 'CLIENT_ORIGIN must use https:// in production.'];
            }
            if (!str_starts_with((string) $v['APP_URL'], 'https://')) {
                $issues[] = ['APP_URL', 'APP_URL must use https:// in production.'];
            }
            // Production mode turns the email worker on by default; never against a test database.
            if (preg_match('/(^|_)test($|_)/i', (string) $v['DB_NAME'])) {
                $issues[] = ['DB_NAME', 'NODE_ENV=production must not use a test database.'];
            }
        }
        return [$v, $issues];
    }

    private static function mapAppEnv(?string $appEnv): ?string
    {
        return match ($appEnv) {
            'production' => 'production',
            'testing', 'test' => 'test',
            'local', 'development' => 'development',
            default => null,
        };
    }
}
