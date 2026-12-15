<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Auth\SessionScope;
use App\Core\AppError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** Port of modules/audience/ticket.ts. */
final class Ticket
{
    private const STATUS_LABELS = [
        'pending' => 'Waiting for payment or confirmation',
        'confirmed' => 'Confirmed',
        'waitlisted' => 'On the waiting list',
    ];

    private static function dateOnly(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return \App\Core\Json::isoDate($value) !== '' ? substr(\App\Core\Json::isoDate($value), 0, 10) : '';
        }
        return substr((string) $value, 0, 10);
    }

    private static function timestamp(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return \App\Core\Json::isoDate($value);
        }
        return \App\Core\Json::isoDate(new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')));
    }

    /** Returns only the signed-in owner's active ticket; the QR token stays inside its PNG. */
    public static function myTicket(string $conferenceRef, string $userId): ?array
    {
        $row = Db::pool()->first(
            "SELECT r.id, r.registration_number, r.status, r.registered_at, r.qr_token, r.ticket_revoked_at, r.ticket_revoked_reason, r.ticket_issued_at, rc.name AS category_name,
                    EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS checked_in,
                    u.full_name, u.email, c.id AS conference_id, c.name, c.short_name, c.slug, c.start_date, c.end_date,
                    c.timezone, c.venue_name, c.address, c.city
             FROM registrations r
             JOIN registration_categories rc ON rc.id = r.category_id
             JOIN users u ON u.id = r.user_id
             JOIN conferences c ON c.id = r.conference_id AND c.deleted_at IS NULL
             WHERE (c.id = ? OR c.slug = ?) AND r.user_id = ? AND r.status <> 'cancelled'
             ORDER BY r.registered_at DESC LIMIT 1",
            [$conferenceRef, mb_strtolower($conferenceRef), $userId],
        );
        if ($row === null) {
            $conference = Db::pool()->first(
                'SELECT id FROM conferences WHERE (id = ? OR slug = ?) AND deleted_at IS NULL LIMIT 1',
                [$conferenceRef, mb_strtolower($conferenceRef)],
            );
            if ($conference !== null) {
                SessionScope::assertConferenceInSession((string) $conference['id']);
            }
            return null;
        }
        SessionScope::assertConferenceInSession((string) $row['conference_id']);

        $qrDataUrl = null;
        if ($row['status'] === 'confirmed' && $row['ticket_revoked_at'] === null) {
            $options = new QROptions([
                'outputInterface' => QRGdImagePNG::class,
                'outputBase64' => false,
                'scale' => 5,
                'quietzoneSize' => 2,
            ]);
            $png = (new QRCode($options))->render((string) Env::get('APP_URL') . '/checkin/' . $row['qr_token']);
            $source = imagecreatefromstring($png);
            if ($source === false) {
                throw new \RuntimeException('Could not render the ticket QR code.');
            }
            $image = imagecreatetruecolor(360, 360);
            imagecopyresized($image, $source, 0, 0, 0, 0, 360, 360, imagesx($source), imagesy($source));
            ob_start();
            imagepng($image);
            $resized = ob_get_clean();
            imagedestroy($source);
            imagedestroy($image);
            $qrDataUrl = 'data:image/png;base64,' . base64_encode((string) $resized);
        }

        $registration = [
            'id' => $row['id'], 'registration_number' => $row['registration_number'], 'status' => $row['status'],
            'category_name' => $row['category_name'], 'registered_at' => self::timestamp($row['registered_at']),
            'checked_in' => (bool) $row['checked_in'],
        ];
        // Only present after a revocation or reissue, so ordinary tickets keep their previous shape.
        if ($row['ticket_revoked_at'] !== null) {
            $registration['ticket'] = ['status' => 'revoked', 'reason' => $row['ticket_revoked_reason'], 'revoked_at' => self::timestamp($row['ticket_revoked_at'])];
        } elseif ($row['ticket_issued_at'] !== null) {
            $registration['ticket'] = ['status' => 'active', 'reissued_at' => self::timestamp($row['ticket_issued_at'])];
        }
        return [
            'registration' => $registration,
            'holder' => ['full_name' => $row['full_name'], 'email' => $row['email']],
            'conference' => [
                'id' => $row['conference_id'], 'name' => $row['name'], 'short_name' => $row['short_name'],
                'slug' => $row['slug'], 'start_date' => self::dateOnly($row['start_date']), 'end_date' => self::dateOnly($row['end_date']),
                'timezone' => $row['timezone'], 'venue_name' => $row['venue_name'], 'address' => $row['address'], 'city' => $row['city'],
            ],
            'qr_data_url' => $qrDataUrl,
        ];
    }

    /** Queues the ticket email for the person's current registration; null when there is none. */
    public static function queueTicketEmail(Connection $conn, string $conferenceId, string $userId): ?int
    {
        $row = $conn->first(
            "SELECT r.id AS registration_id, r.registration_number, r.status, rc.name AS category_name,
                    u.full_name, u.email, c.code AS conference_code, c.name AS conference_name, c.slug, c.start_date, c.end_date
             FROM registrations r
             JOIN registration_categories rc ON rc.id = r.category_id
             JOIN users u ON u.id = r.user_id
             JOIN conferences c ON c.id = r.conference_id
             WHERE r.conference_id = ? AND r.user_id = ? AND r.status <> 'cancelled'
             ORDER BY r.registered_at DESC LIMIT 1",
            [$conferenceId, $userId],
        );
        if ($row === null) {
            return null;
        }
        $template = $conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'audience_ticket' LIMIT 1");
        $start = self::dateOnly($row['start_date']);
        $end = self::dateOnly($row['end_date']);
        $data = [
            'full_name' => $row['full_name'],
            'conference_code' => $row['conference_code'],
            'conference_name' => $row['conference_name'],
            'conference_dates' => $start === $end ? $start : "{$start} to {$end}",
            'registration_number' => $row['registration_number'],
            'category_name' => $row['category_name'],
            'status' => self::STATUS_LABELS[$row['status']] ?? $row['status'],
            'ticket_url' => Env::get('APP_URL') . '/c/' . $row['slug'] . '/ticket',
        ];
        $subject = $template['subject'] ?? '[{{conference_code}}] Your ticket {{registration_number}}';
        return EmailQueue::queue($conn, [
            'userId' => $userId,
            'conferenceId' => $conferenceId,
            'recipientEmail' => $row['email'],
            'templateKey' => 'audience_ticket',
            'subject' => EmailQueue::render($subject, $data),
            'templateData' => $data,
            'entityType' => 'registrations',
            'entityId' => $row['registration_id'],
        ]);
    }

    /** "Email me my ticket": at most 3 per hour per person (counted in email_logs). */
    public static function resendTicketEmail(string $conferenceId, string $userId, array $ctx = []): void
    {
        $recent = Db::pool()->first(
            "SELECT COUNT(*) AS n FROM email_logs
             WHERE user_id = ? AND conference_id = ? AND template_key = 'audience_ticket' AND queued_at > NOW(3) - INTERVAL 1 HOUR",
            [$userId, $conferenceId],
        );
        if ((int) ($recent['n'] ?? 0) >= 3) {
            throw new AppError(429, 'Your ticket was already emailed several times in the last hour. Please check your inbox and spam folder.');
        }
        Db::tx($userId, static function (Connection $conn) use ($conferenceId, $userId, $ctx): void {
            $id = self::queueTicketEmail($conn, $conferenceId, $userId);
            if ($id === null) {
                throw new NotFoundError('You do not have an active registration for this conference.');
            }
            Audit::insert($conn, [
                'actorUserId' => $userId,
                'conferenceId' => $conferenceId,
                'action' => 'registration.ticket_emailed',
                'entityType' => 'users',
                'entityId' => $userId,
                'ipAddress' => $ctx['ipAddress'] ?? null,
                'userAgent' => $ctx['userAgent'] ?? null,
            ]);
        });
    }
}
