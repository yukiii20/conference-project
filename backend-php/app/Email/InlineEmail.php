<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Json;
use App\Db\Db;
use App\Support\Timezone;

final class InlineEmail
{
    public const MAX_ATTEMPTS = 5;
    /** error_message prefix of a queued row that waits because the provider refused the whole account. */
    public const WAITING_PREFIX = 'Waiting for the email provider: ';

    public static function sendQueued(int $id): array
    {
        $claimed = Db::run("UPDATE email_logs SET status = 'sending' WHERE id = ? AND status = 'queued'", [$id]);
        if ($claimed->affectedRows === 1) {
            $row = Db::pool()->first(
                'SELECT id, conference_id, recipient_email, template_key, subject, template_data, attempts FROM email_logs WHERE id = ?',
                [$id],
            );
            if ($row !== null) {
                self::processClaimed($row);
            }
        }
        $row = Db::pool()->first('SELECT status, error_message FROM email_logs WHERE id = ?', [$id]);
        return match ($row['status'] ?? null) {
            'sent', 'delivered' => ['status' => 'sent', 'error_message' => null],
            'failed' => ['status' => 'failed', 'error_message' => $row['error_message']],
            'bounced' => ['status' => 'failed', 'error_message' => $row['error_message'] ?? 'The email bounced.'],
            null => ['status' => 'failed', 'error_message' => 'The email record was not found.'],
            // Still queued: either waiting for the worker, or for the provider (the reason is then kept).
            default => ['status' => 'queued', 'error_message' => $row['error_message']],
        };
    }

    /**
     * Sends one claimed row and records the outcome. Returns the provider-wide refusal, if any: the row
     * is then back in the queue (attempts unchanged) and the caller should stop asking the provider.
     */
    public static function processClaimed(array $row): ?DeliveryException
    {
        $id = $row['id'];
        $data = (array) $row['template_data'];
        $key = $row['template_key'];
        try {
            $body = self::loadBody($key, $row['conference_id'], $data);
            if (!$body) {
                $error = $key === 'bulk_email'
                    ? 'The bulk email this message belongs to no longer exists.'
                    : "Email template \"$key\" is missing. Run the latest database update (database/2026-11-13).";
                Db::run("UPDATE email_logs SET status = 'failed', attempts = ?, error_message = ? WHERE id = ?", [
                    self::MAX_ATTEMPTS, $error, $id,
                ]);
                return null;
            }
            [$subject, $shown] = self::withLocalTimes($row, $data);
            $messageId = EmailDelivery::send($row['recipient_email'], $subject, EmailRenderer::render($body, $shown), (string) $id);
        } catch (DeliveryException $exception) {
            if ($exception->providerWide) {
                // Nothing is wrong with this message: back to the queue, no attempt used, reason kept for the log.
                Db::run("UPDATE email_logs SET status = 'queued', error_message = ? WHERE id = ? AND status = 'sending'",
                    [self::WAITING_PREFIX . $exception->getMessage(), $id]);
                return $exception;
            }
            self::failed($id, $row['attempts'], $data, $exception->getMessage(), $exception->isFinal());
            return null;
        } catch (\Throwable) {
            self::failed($id, $row['attempts'], $data, 'Unknown error sending this email.', false);
            return null;
        }
        Db::run(
            "UPDATE email_logs SET status = 'sent', sent_at = NOW(3), provider_message_id = ?, error_message = NULL, template_data = ? WHERE id = ?",
            [$messageId, self::redacted($data), $id],
        );
        return null;
    }

    /**
     * Senders store due_at / starts_at as UTC timestamps; people get them in the conference's time
     * zone. Only the outgoing copy changes, never the stored row.
     * @return array{0: string, 1: array}
     */
    private static function withLocalTimes(array $row, array $data): array
    {
        $pattern = '/\b\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z/';
        $keys = array_filter(['due_at', 'starts_at'], static fn (string $k): bool => is_string($data[$k] ?? null) && preg_match($pattern, $data[$k]) === 1);
        if ($keys === []) {
            return [$row['subject'], $data];
        }
        $zone = $row['conference_id'] === null ? null
            : (Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [$row['conference_id']])['timezone'] ?? null);
        $zone = $zone ?: Timezone::PLATFORM;
        $format = static fn (array $m): string => (new \DateTimeImmutable($m[0]))->setTimezone(new \DateTimeZone($zone))->format('j F Y, g:i a') . " ($zone)";
        $subject = $row['subject'];
        foreach ($keys as $key) {
            $local = preg_replace_callback($pattern, $format, $data[$key]);
            $subject = str_replace($data[$key], $local, $subject);
            $data[$key] = $local;
        }
        return [$subject, $data];
    }

    public static function loadBody(string $key, ?string $conference, array $data): ?string
    {
        if ($key === 'bulk_email') {
            $bulkId = $data['bulk_email_id'] ?? null;
            return is_string($bulkId)
                ? (Db::pool()->first('SELECT body_html FROM bulk_emails WHERE id = ? LIMIT 1', [$bulkId])['body_html'] ?? null)
                : null;
        }
        $body = Db::pool()->first(
            'SELECT body_html FROM email_templates WHERE template_key = ? AND is_active = TRUE
            AND (conference_id = ? OR conference_id IS NULL) ORDER BY conference_id IS NULL ASC LIMIT 1',
            [$key, $conference],
        )['body_html'] ?? null;
        // PHP-only template with a built-in default, so no reference-data row is required.
        if ($body === null && $key === \App\Modules\Auth\EmailVerification::TEMPLATE_KEY) {
            return \App\Modules\Auth\EmailVerification::DEFAULT_BODY;
        }
        if ($body === null && $key === EmailHealth::TEST_TEMPLATE_KEY) {
            return EmailHealth::TEST_BODY;
        }
        return $body;
    }

    private static function failed(int $id, int $attempts, array $data, string $message, bool $final): void
    {
        $attempts = $final ? self::MAX_ATTEMPTS : $attempts + 1;
        if ($attempts >= self::MAX_ATTEMPTS) {
            Db::run("UPDATE email_logs SET status = 'failed', attempts = ?, error_message = ?, template_data = ? WHERE id = ?",
                [$attempts, $message, self::redacted($data), $id]);
            return;
        }
        Db::run("UPDATE email_logs SET status = 'failed', attempts = ?, error_message = ? WHERE id = ?",
            [$attempts, $message, $id]);
    }

    private static function redacted(array $data): string
    {
        foreach ($data as $key => &$value) {
            if (preg_match('/(_url|_link|token)$/i', (string) $key)) {
                $value = '[redacted]';
            }
        }
        return Json::encode((object) $data);
    }
}
