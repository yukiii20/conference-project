<?php

declare(strict_types=1);

namespace App\Email;

use App\Core\Json;
use App\Db\Db;

final class InlineEmail
{
    private const MAX_ATTEMPTS = 5;

    public static function sendQueued(int $id): array
    {
        $claimed = Db::run("UPDATE email_logs SET status = 'sending' WHERE id = ? AND status = 'queued'", [$id]);
        if ($claimed->affectedRows === 1) {
            $row = Db::pool()->first(
                'SELECT id, conference_id, recipient_email, template_key, subject, template_data, attempts FROM email_logs WHERE id = ?',
                [$id],
            );
            if ($row !== null) {
                self::send($row);
            }
        }
        $row = Db::pool()->first('SELECT status, error_message FROM email_logs WHERE id = ?', [$id]);
        return match ($row['status'] ?? null) {
            'sent', 'delivered' => ['status' => 'sent', 'error_message' => null],
            'failed' => ['status' => 'failed', 'error_message' => $row['error_message']],
            'bounced' => ['status' => 'failed', 'error_message' => $row['error_message'] ?? 'The email bounced.'],
            null => ['status' => 'failed', 'error_message' => 'The email record was not found.'],
            default => ['status' => 'queued', 'error_message' => null],
        };
    }

    private static function send(array $row): void
    {
        $id = $row['id'];
        $data = (array) $row['template_data'];
        $key = $row['template_key'];
        $template = Db::pool()->first(
            'SELECT body_html FROM email_templates WHERE template_key = ? AND is_active = TRUE
            AND (conference_id = ? OR conference_id IS NULL) ORDER BY conference_id IS NULL ASC LIMIT 1',
            [$key, $row['conference_id']],
        );
        if (empty($template['body_html'])) {
            Db::run("UPDATE email_logs SET status = 'failed', attempts = ?, error_message = ? WHERE id = ?", [
                self::MAX_ATTEMPTS, "Email template \"$key\" is missing. Run the latest database update (database/2026-11-13).", $id,
            ]);
            return;
        }
        try {
            $messageId = EmailDelivery::send($row['recipient_email'], $row['subject'], EmailRenderer::render($template['body_html'], $data));
        } catch (DeliveryException $exception) {
            self::failed($id, $row['attempts'], $data, $exception->getMessage(), $exception->uncertain);
            return;
        } catch (\Throwable) {
            self::failed($id, $row['attempts'], $data, 'Unknown error sending this email.', false);
            return;
        }
        Db::run(
            "UPDATE email_logs SET status = 'sent', sent_at = NOW(3), provider_message_id = ?, template_data = ? WHERE id = ?",
            [$messageId, self::redacted($data), $id],
        );
    }

    private static function failed(int $id, int $attempts, array $data, string $message, bool $uncertain): void
    {
        $attempts = $uncertain ? self::MAX_ATTEMPTS : $attempts + 1;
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
