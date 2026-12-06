<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Env;

/**
 * Fail-closed guards that keep application email from leaving the machine by accident.
 *
 * Three independent layers:
 *  0. Database guard (worker and every outbound transport): real mail leaves only from a working
 *     database (Env::WORKING_DATABASES; in production, the production database). Test, verification
 *     and restore databases can never send, whatever else is configured. A loopback SMTP catcher is
 *     exempt because it relays nothing.
 *  1. Recipient guard (every outbound transport: smtp, brevo). Outside production a recipient must
 *     match EMAIL_ALLOWED_RECIPIENTS (exact addresses and/or "@domain" entries); an empty list
 *     blocks everyone. In production, and on the operational copy with EMAIL_RECIPIENTS=open (only
 *     on a working database, never in test mode), the list is optional (staging can set it), and
 *     reserved non-deliverable domains (RFC 2606 / RFC 6761) are always refused.
 *  2. Queue-worker gate (EmailWorker::run/recover via `artisan emails:work`, the internal tick,
 *     the scheduler and the Docker supervisor). Outside production the worker is off unless
 *     EMAIL_WORKER_ENABLED=true, and then only rows queued at or after EMAIL_WORKER_NOT_BEFORE are
 *     touched, so pre-existing (e.g. synthetic) queue rows are never claimed, sent or rewritten.
 *
 * Console mode never sends anything, so the recipient guard does not apply to it; the worker gate
 * does, because a console "send" still rewrites a queued row to `sent`.
 *
 * Intentional difference from the frozen Node reference, which has neither guard.
 */
final class EmailSafety
{
    /** Domains that can never receive real mail. Subdomains are covered too. */
    private const RESERVED_DOMAINS = ['example.com', 'example.net', 'example.org'];
    private const RESERVED_TLDS = ['test', 'example', 'invalid', 'localhost', 'local'];

    /** Parses and validates EMAIL_ALLOWED_RECIPIENTS. @return array{0: list<string>, 1: ?string} [entries, error] */
    public static function parseAllowList(?string $raw): array
    {
        $entries = [];
        foreach (explode(',', (string) $raw) as $part) {
            $entry = strtolower(trim($part));
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '*')) {
                return [[], 'Wildcards are not allowed; list exact addresses or @domain entries.'];
            }
            if (str_starts_with($entry, '@')) {
                $domain = substr($entry, 1);
                if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain)) {
                    return [[], "\"$entry\" is not a valid @domain entry."];
                }
            } elseif (filter_var($entry, FILTER_VALIDATE_EMAIL) === false) {
                return [[], "\"$entry\" is not a valid email address."];
            }
            $entries[] = $entry;
        }
        return [array_values(array_unique($entries)), null];
    }

    public static function isReservedRecipient(string $recipient): bool
    {
        $domain = self::domainOf($recipient);
        if ($domain === null) {
            return true;
        }
        foreach (self::RESERVED_DOMAINS as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.' . $reserved)) {
                return true;
            }
        }
        $labels = explode('.', $domain);
        return in_array(end($labels), self::RESERVED_TLDS, true);
    }

    /** @param list<string> $allowList */
    public static function matchesAllowList(string $recipient, array $allowList): bool
    {
        $address = strtolower(trim($recipient));
        $domain = self::domainOf($address);
        foreach ($allowList as $entry) {
            if ($entry === $address || ($domain !== null && $entry === '@' . $domain)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Mail catchers that relay nothing: this computer, and the catcher service of the local Docker
     * environment (a one-word name that does not exist outside its private network).
     */
    private const LOCAL_CATCHERS = ['127.0.0.1', 'localhost', '::1', 'mail-catcher'];

    /** True when the configured transport can reach the outside world (not console, not a loopback catcher). */
    public static function transportIsExternal(): bool
    {
        return match (Env::get('EMAIL_MODE')) {
            'brevo' => true,
            'smtp' => !in_array(strtolower((string) Env::get('SMTP_HOST')), self::LOCAL_CATCHERS, true),
            default => false,
        };
    }

    /** Whether the connected database may send real email. */
    public static function databaseMayDeliver(): bool
    {
        $name = strtolower((string) Env::get('DB_NAME'));
        if (preg_match('/(^|_)(test|verify|restore)(_|$)/', $name)) {
            return false;
        }
        return Env::isProduction() || in_array($name, Env::WORKING_DATABASES, true);
    }

    /**
     * Throws a permanent DeliveryException when this recipient must not be sent to through an
     * outbound transport. Called by EmailDelivery for every non-console mode, before connecting.
     */
    public static function assertDeliverable(string $recipient): void
    {
        if (self::transportIsExternal() && !self::databaseMayDeliver()) {
            throw new DeliveryException('Not delivered: this database is not allowed to send real email.', permanent: true);
        }
        $allowList = Env::get('EMAIL_ALLOWED_RECIPIENTS') ?? [];
        if (Env::isProduction() || self::openDelivery()) {
            if (self::isReservedRecipient($recipient)) {
                throw new DeliveryException('Not delivered: the recipient domain is reserved and cannot receive email.', permanent: true);
            }
            if ($allowList !== [] && !self::matchesAllowList($recipient, $allowList)) {
                throw new DeliveryException('Not delivered: the recipient is not on EMAIL_ALLOWED_RECIPIENTS.', permanent: true);
            }
            return;
        }
        if (!self::matchesAllowList($recipient, $allowList)) {
            throw new DeliveryException(
                'Not delivered: outside production only recipients on EMAIL_ALLOWED_RECIPIENTS can receive email.',
                permanent: true,
            );
        }
    }

    /**
     * The operational copy runs outside production mode (it has no https address) but serves real people:
     * EMAIL_RECIPIENTS=open lets it deliver to any real recipient. Ignored on test, verification and restore
     * databases and in test mode, so isolated environments keep their allow-list.
     */
    public static function openDelivery(): bool
    {
        return Env::get('EMAIL_RECIPIENTS') === 'open' && !Env::isTest() && self::databaseMayDeliver();
    }

    /** Whether the queue worker may claim/recover rows in this process. */
    public static function workerEnabled(): bool
    {
        if (self::transportIsExternal() && !self::databaseMayDeliver()) {
            return false;
        }
        $flag = Env::get('EMAIL_WORKER_ENABLED');
        if (Env::isProduction()) {
            return $flag !== 'false';
        }
        return $flag === 'true' && self::workerNotBefore() !== null;
    }

    /** Outside production: the earliest queued_at (UTC, 'Y-m-d H:i:s.v') the worker may touch. */
    public static function workerNotBefore(): ?string
    {
        if (Env::isProduction()) {
            return null;
        }
        $value = Env::get('EMAIL_WORKER_NOT_BEFORE');
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Normalises an EMAIL_WORKER_NOT_BEFORE value to UTC SQL datetime, or null when invalid. */
    public static function parseNotBefore(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/', trim($raw))) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable(trim($raw));
        } catch (\Exception) {
            return null;
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }

    private static function domainOf(string $recipient): ?string
    {
        $at = strrpos($recipient, '@');
        if ($at === false || $at === strlen($recipient) - 1) {
            return null;
        }
        return strtolower(rtrim(trim(substr($recipient, $at + 1)), '.'));
    }
}
