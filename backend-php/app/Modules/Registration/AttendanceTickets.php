<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\AppError;
use App\Core\BadRequestError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Notifications;

/**
 * QR ticket state: which registration a scanned token belongs to, whether that ticket may be used, and the
 * controlled revocation / reissue of a ticket. The token (registrations.qr_token, 48 random URL-safe characters)
 * is the only thing inside the QR; it is a lookup key, never an authorisation: every scan is made by a signed-in
 * member of staff whose conference permission the routes check first.
 */
final class AttendanceTickets
{
    /** Accepts the bare token or the URL printed in the QR (…/checkin/<token>). */
    public static function normaliseToken(string $scanned): string
    {
        $scanned = trim($scanned);
        if (preg_match('~/checkin/([A-Za-z0-9_-]+)/?$~', $scanned, $m) === 1) {
            return $m[1];
        }
        return $scanned;
    }

    /**
     * The registration a token belongs to. A token retired by a reissue is reported as replaced (410), not as
     * unknown, so desk staff can tell the participant to open their current ticket.
     */
    public static function registrationForToken(Connection $conn, string $token, string $unknownMessage): array
    {
        $token = self::normaliseToken($token);
        $row = $token === '' || strlen($token) > 200 ? null : $conn->first(
            'SELECT r.id, r.conference_id, r.status, r.user_id, r.registration_number, r.ticket_revoked_at,
                    r.ticket_revoked_reason, u.full_name
             FROM registrations r JOIN users u ON u.id = r.user_id WHERE r.qr_token = ? LIMIT 1',
            [$token],
        );
        if ($row !== null) {
            return $row;
        }
        if ($token !== '' && strlen($token) <= 200) {
            $retired = $conn->first(
                'SELECT conference_id FROM attendance_ticket_events WHERE old_token_sha256 = ? LIMIT 1',
                [Crypto::sha256($token)],
            );
            if ($retired !== null) {
                throw new AppError(410, 'This ticket was replaced by a newer one. Ask the participant to open their current ticket.', null, 'ticket_replaced');
            }
        }
        throw new NotFoundError($unknownMessage);
    }

    /** Throws the specific reason a revoked ticket cannot be used (registration status is checked by the callers). */
    public static function assertNotRevoked(array $registration): void
    {
        if (($registration['ticket_revoked_at'] ?? null) !== null) {
            $reason = trim((string) ($registration['ticket_revoked_reason'] ?? ''));
            throw new AppError(410, 'This ticket has been revoked' . ($reason !== '' ? ': ' . $reason : '') . '. Ask the registration desk.', null, 'ticket_revoked');
        }
    }

    /** Revokes the current ticket. The token is kept so a scan says "revoked"; a reissue replaces it. */
    public static function revoke(string $actor, string $conferenceId, string $registrationId, string $reason, array $ctx): array
    {
        $result = Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $registrationId, $reason, $ctx): array {
            $row = self::lockRegistration($conn, $conferenceId, $registrationId);
            if ($row['ticket_revoked_at'] !== null) {
                throw new AppError(409, 'This ticket is already revoked.', null, 'ticket_revoked');
            }
            $conn->run('UPDATE registrations SET ticket_revoked_at = NOW(3), ticket_revoked_reason = ? WHERE id = ?', [$reason, $registrationId]);
            $conn->run(
                "INSERT INTO attendance_ticket_events (conference_id, registration_id, event, reason, actor_user_id) VALUES (?, ?, 'revoked', ?, ?)",
                [$conferenceId, $registrationId, $reason, $actor],
            );
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'ticket.revoke',
                'entityType' => 'registrations', 'entityId' => $registrationId, 'newValues' => ['reason' => $reason],
            ] + $ctx);
            Notifications::notifyUser($conn, [
                'userId' => $row['user_id'], 'conferenceId' => $conferenceId, 'type' => 'system',
                'title' => 'Your ticket was revoked', 'body' => 'Please contact the registration desk. Reason: ' . $reason,
                'entityType' => 'registrations', 'entityId' => $registrationId,
            ]);
            return ['message' => 'Ticket revoked.'];
        });
        AttendanceAdmin::forgetSummary($conferenceId);
        return $result;
    }

    /**
     * Issues a new token (old printouts and screenshots stop working and scan as "replaced") and clears a
     * revocation. Only confirmed registrations have a usable ticket, so only they can be reissued.
     */
    public static function reissue(string $actor, string $conferenceId, string $registrationId, string $reason, array $ctx): array
    {
        $result = Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $registrationId, $reason, $ctx): array {
            $row = self::lockRegistration($conn, $conferenceId, $registrationId);
            if ($row['status'] !== 'confirmed') {
                throw new BadRequestError('Only a confirmed registration has a ticket to reissue.');
            }
            $conn->run(
                'UPDATE registrations SET qr_token = ?, ticket_issued_at = NOW(3), ticket_revoked_at = NULL, ticket_revoked_reason = NULL WHERE id = ?',
                [Crypto::generateUrlSafeToken(48), $registrationId],
            );
            $conn->run(
                "INSERT INTO attendance_ticket_events (conference_id, registration_id, event, old_token_sha256, reason, actor_user_id) VALUES (?, ?, 'reissued', ?, ?, ?)",
                [$conferenceId, $registrationId, Crypto::sha256((string) $row['qr_token']), $reason, $actor],
            );
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'ticket.reissue',
                'entityType' => 'registrations', 'entityId' => $registrationId,
                'oldValues' => ['revoked' => $row['ticket_revoked_at'] !== null], 'newValues' => ['reason' => $reason],
            ] + $ctx);
            Notifications::notifyUser($conn, [
                'userId' => $row['user_id'], 'conferenceId' => $conferenceId, 'type' => 'system',
                'title' => 'Your ticket was reissued', 'body' => 'Open "My ticket" for the new QR code. Older copies no longer work.',
                'entityType' => 'registrations', 'entityId' => $registrationId,
            ]);
            return ['message' => 'A new ticket was issued. Older copies no longer work.'];
        });
        AttendanceAdmin::forgetSummary($conferenceId);
        return $result;
    }

    /** Revocation / reissue history of one registration (never the tokens). */
    public static function history(string $conferenceId, string $registrationId): array
    {
        if (Db::pool()->first('SELECT id FROM registrations WHERE id = ? AND conference_id = ? LIMIT 1', [$registrationId, $conferenceId]) === null) {
            throw new NotFoundError('This registration does not exist.');
        }
        $current = Db::pool()->first('SELECT ticket_revoked_at, ticket_revoked_reason, ticket_issued_at FROM registrations WHERE id = ?', [$registrationId]);
        return [
            'ticket' => [
                'status' => $current['ticket_revoked_at'] === null ? 'active' : 'revoked',
                'revoked_at' => $current['ticket_revoked_at'], 'revoked_reason' => $current['ticket_revoked_reason'],
                'reissued_at' => $current['ticket_issued_at'],
            ],
            'events' => Db::query(
                'SELECT e.event, e.reason, e.created_at, u.full_name AS actor_name FROM attendance_ticket_events e
                 LEFT JOIN users u ON u.id = e.actor_user_id WHERE e.registration_id = ? ORDER BY e.created_at DESC LIMIT 50',
                [$registrationId],
            ),
        ];
    }

    private static function lockRegistration(Connection $conn, string $conferenceId, string $registrationId): array
    {
        $row = $conn->first(
            'SELECT id, user_id, status, qr_token, ticket_revoked_at FROM registrations WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE',
            [$registrationId, $conferenceId],
        );
        if ($row === null) {
            throw new NotFoundError('This registration does not exist.');
        }
        if ($row['status'] === 'cancelled') {
            throw new BadRequestError('This registration has been cancelled.');
        }
        return $row;
    }
}
