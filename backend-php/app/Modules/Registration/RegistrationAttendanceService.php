<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\AppError;
use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\Timezone;

/**
 * Conference-desk and session check-in. Duplicate attendance is prevented by the unique keys
 * (conference_attendance: registration + local day; session_attendance: session + person), so two devices scanning
 * the same ticket at the same moment produce one row and one "Already checked in" answer. Rows voided by a
 * correction (voided_at) are not attendance; a genuine later check-in revives them. All times are the server's.
 */
final class RegistrationAttendanceService
{
    /** Optional client-generated id of one scan attempt: a retried request after a lost answer succeeds again. */
    private const REPLAY_MINUTES = 10;

    public static function sessionCheckin(
        string $actor, string $conference, string $session, string $method, string $key, array $context, ?string $requestId = null,
    ): array {
        self::assertCanRecordSession($actor, $conference, $session);
        if ($method === 'qr') {
            $registration = AttendanceTickets::registrationForToken(Db::pool(), $key, 'This QR code is not registered for any conference.');
        } else {
            $registration = Db::pool()->first(
                'SELECT r.id, r.conference_id, r.status, r.user_id, r.ticket_revoked_at, r.ticket_revoked_reason FROM registrations r WHERE r.id = ? LIMIT 1',
                [$key],
            );
            if ($registration === null) {
                throw new NotFoundError('This registration does not exist.');
            }
        }
        return Db::txRetry($actor, static function (Connection $conn) use ($actor, $conference, $session, $method, $registration, $context, $requestId): array {
            $settings = $conn->first('SELECT session_attendance_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conference]);
            $sessionRow = $conn->first(
                'SELECT s.id, s.status, s.starts_at, s.ends_at, l.attendance_enabled, l.checkin_window_enforced,
                        l.checkin_opens_minutes_before, l.checkin_closes_minutes_after
                 FROM conference_sessions s LEFT JOIN session_live_settings l ON l.session_id = s.id
                 WHERE s.id = ? AND s.conference_id = ? LIMIT 1',
                [$session, $conference],
            );
            $enabled = $sessionRow !== null && $sessionRow['attendance_enabled'] !== null
                ? (bool) $sessionRow['attendance_enabled']
                : !empty($settings['session_attendance_enabled']);
            if (!$enabled) {
                throw new ConflictError($sessionRow !== null && $sessionRow['attendance_enabled'] !== null
                    ? 'Attendance is not enabled for this session.'
                    : 'Session attendance is not enabled for this conference.');
            }
            if ($registration['conference_id'] !== $conference || $registration['status'] !== 'confirmed') {
                throw new BadRequestError('This registration is not confirmed for this conference.');
            }
            AttendanceTickets::assertNotRevoked($registration);
            if ($sessionRow === null) {
                throw new NotFoundError('This session does not exist.');
            }
            if ($sessionRow['status'] === 'cancelled') {
                throw new ConflictError('This session has been cancelled.');
            }
            if (!empty($sessionRow['checkin_window_enforced'])) {
                self::assertInsideWindow($conn, $conference, $sessionRow);
            }
            try {
                $conn->run(
                    'INSERT INTO session_attendance (conference_id, session_id, user_id, registration_id, method, recorded_by)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$conference, $session, $registration['user_id'], $registration['id'], $method, $actor],
                );
                $revived = false;
            } catch (DbError $exception) {
                if ($exception->errno !== 1062) {
                    throw $exception;
                }
                $existing = $conn->first(
                    'SELECT id, voided_at FROM session_attendance WHERE session_id = ? AND user_id = ? LIMIT 1 FOR UPDATE',
                    [$session, $registration['user_id']],
                );
                if ($existing !== null && $existing['voided_at'] !== null) {
                    $conn->run(
                        'UPDATE session_attendance SET voided_at = NULL, checked_in_at = NOW(3), method = ?, recorded_by = ?, registration_id = ? WHERE id = ?',
                        [$method, $actor, $registration['id'], $existing['id']],
                    );
                    $revived = true;
                } elseif (self::isReplay($conn, $actor, 'session_attendance.check_in', $requestId)) {
                    return ['full_name' => self::fullName($conn, (string) $registration['user_id'])];
                } else {
                    throw new ConflictError('Already checked in to this session.');
                }
            }
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conference,
                'action' => 'session_attendance.check_in', 'entityType' => 'session_attendance', 'entityId' => $session,
                'newValues' => array_filter(['registration_id' => $registration['id'], 'method' => $method, 'revived' => $revived ?: null, 'request_id' => $requestId]),
            ] + $context);
            return ['full_name' => self::fullName($conn, (string) $registration['user_id'])];
        });
    }

    /** Server clock only: the scanning device's clock is never consulted. */
    private static function assertInsideWindow(Connection $conn, string $conference, array $session): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $opens = self::utc($session['starts_at'])->modify('-' . (int) $session['checkin_opens_minutes_before'] . ' minutes');
        $closes = self::utc($session['ends_at'])->modify('+' . (int) $session['checkin_closes_minutes_after'] . ' minutes');
        if ($now >= $opens && $now <= $closes) {
            return;
        }
        $zone = new \DateTimeZone((string) ($conn->first('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [$conference])['timezone'] ?? 'UTC'));
        $message = $now < $opens
            ? 'Check-in for this session opens at ' . $opens->setTimezone($zone)->format('j M, H:i') . '.'
            : 'Check-in for this session closed at ' . $closes->setTimezone($zone)->format('j M, H:i') . '.';
        throw new AppError(409, $message, null, 'outside_window');
    }

    private static function utc(mixed $value): \DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }

    private static function fullName(Connection $conn, string $userId): string
    {
        return (string) ($conn->first('SELECT full_name FROM users WHERE id = ? LIMIT 1', [$userId])['full_name'] ?? '');
    }

    /** True when this member of staff already recorded this exact scan attempt (same request id) recently. */
    private static function isReplay(Connection $conn, string $actor, string $action, ?string $requestId, ?string $registrationId = null, ?string $date = null): bool
    {
        if ($requestId === null || $requestId === '') {
            return false;
        }
        $scope = $registrationId === null ? '' :
            " AND entity_id = ? AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.attendance_date')) = ?";
        return $conn->first(
            "SELECT 1 AS seen FROM audit_logs
             WHERE actor_user_id = ? AND action = ? AND occurred_at > NOW(3) - INTERVAL " . self::REPLAY_MINUTES . " MINUTE
               AND JSON_UNQUOTE(JSON_EXTRACT(new_values, '$.request_id')) = ? $scope LIMIT 1",
            [$actor, $action, $requestId, ...($registrationId === null ? [] : [$registrationId, $date])],
        ) !== null;
    }

    public static function assertCanRecordSession(string $actor, string $conference, string $session): void
    {
        try {
            Guards::assertConferencePermission($actor, $conference, 'attendance.record');
            return;
        } catch (ForbiddenError) {
            // Schedule managers and the session's chairs can also record attendance.
        }
        $permissions = AuthService::getConferencePermissions($actor, $conference);
        if (AuthService::isPlatformAdmin($actor) || isset($permissions['schedule.manage'])) {
            return;
        }
        if (Db::pool()->first('SELECT 1 FROM session_chairs WHERE session_id = ? AND user_id = ? LIMIT 1', [$session, $actor]) === null) {
            throw new ForbiddenError('You do not have permission to do this.');
        }
    }

    public static function search(string $userId,string $conferenceId,string $search): array
    {
        try { \App\Http\Middleware\Guards::assertConferencePermission($userId,$conferenceId,'attendance.record'); }
        catch(\Throwable) {
            $chair=Db::pool()->first('SELECT 1 FROM session_chairs sc JOIN conference_sessions cs ON cs.id=sc.session_id WHERE cs.conference_id=? AND sc.user_id=? LIMIT 1',[$conferenceId,$userId]);
            if($chair===null)throw new ForbiddenError();
        }
        if($search==='')return ['registrations'=>[]];
        $like='%'.$search.'%';
        return ['registrations'=>Db::query("SELECT r.id,r.registration_number,u.full_name,u.email,c.name AS category_name,r.status
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories c ON c.id=r.category_id
            WHERE r.conference_id=? AND r.status<>'cancelled' AND (u.full_name LIKE ? OR u.email LIKE ? OR r.registration_number LIKE ?)
            ORDER BY u.full_name LIMIT 20",[$conferenceId,$like,$like,$like])];
    }

    public static function lookupByCode(string $userId,string $conferenceId,string $code): array
    {
        $row=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.registration_number,r.ticket_revoked_at,r.ticket_revoked_reason,u.full_name,u.email,c.name AS category_name
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories c ON c.id=r.category_id
            WHERE r.registration_number=? AND r.conference_id=? LIMIT 1',[mb_strtoupper(trim($code)),$conferenceId]);
        // The column's collation (utf8mb4_0900_ai_ci) already compares case-insensitively, so this matches exactly what
        // UPPER(r.registration_number)=? matched, but through registrations_number_uq (one row) instead of reading every
        // registration of the conference (final database engineering review, DBE-2).
        if($row===null)throw new NotFoundError('No registration found with this ticket code in this conference.');
        return self::lookup($userId,$conferenceId,$row);
    }

    public static function lookupByQr(string $userId,string $conferenceId,string $token): array
    {
        $found=AttendanceTickets::registrationForToken(Db::pool(),$token,'This QR code is not registered for this conference.');
        if($found['conference_id']!==$conferenceId)throw new NotFoundError('This QR code is not registered for this conference.');
        $row=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.registration_number,r.ticket_revoked_at,r.ticket_revoked_reason,u.full_name,u.email,c.name AS category_name
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories c ON c.id=r.category_id WHERE r.id=? LIMIT 1',[$found['id']]);
        AttendanceTickets::assertNotRevoked($row);
        return self::lookup($userId,$conferenceId,$row);
    }

    public static function checkinByQr(string $actor,string $conferenceId,string $token,?string $date,array $ctx,?string $requestId=null): array
    {
        $row=AttendanceTickets::registrationForToken(Db::pool(),$token,'This QR code is not registered for any conference.');
        return self::performCheckin($actor,$conferenceId,$row,'qr',$date,$ctx,$requestId);
    }

    /** Daily conference check-in shared by the QR scan and the manual desk check-in. */
    public static function performCheckin(string $actor,string $conferenceId,array $registration,string $method,?string $date,array $ctx,?string $requestId=null): array
    {
        return Db::txRetry($actor,static function(Connection $conn)use($actor,$conferenceId,$registration,$method,$date,$ctx,$requestId):array{
            if($registration['conference_id']!==$conferenceId)throw new BadRequestError('This registration is for a different conference.');
            if($registration['status']==='cancelled')throw new BadRequestError('This registration has been cancelled.');
            if($registration['status']!=='confirmed')throw new BadRequestError('This registration is not confirmed yet.');
            AttendanceTickets::assertNotRevoked($registration);
            // Serialize scans before the first consistent read. Otherwise REPEATABLE READ
            // can hide the winning transaction's audit entry after a duplicate insert.
            $conn->first('SELECT id FROM registrations WHERE id=? AND conference_id=? FOR UPDATE', [$registration['id'], $conferenceId]);
            $timezone=$conn->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??null;
            if(!$timezone)throw new NotFoundError('This conference does not exist.');
            $attendanceDate=$date??Timezone::localDateKey($timezone);
            $revived=false;
            try{$conn->run('INSERT INTO conference_attendance (conference_id,registration_id,user_id,attendance_date,method,checked_in_by) VALUES (?,?,?,?,?,?)',[$conferenceId,$registration['id'],$registration['user_id'],$attendanceDate,$method,$actor]);}
            catch(DbError $e){
                if($e->errno!==1062)throw $e;
                $existing=$conn->first('SELECT id,voided_at FROM conference_attendance WHERE registration_id=? AND attendance_date=? LIMIT 1 FOR UPDATE',[$registration['id'],$attendanceDate]);
                if($existing!==null&&$existing['voided_at']!==null){
                    $conn->run('UPDATE conference_attendance SET voided_at=NULL,checked_in_at=NOW(3),checked_out_at=NULL,method=?,checked_in_by=? WHERE id=?',[$method,$actor,$existing['id']]);
                    $revived=true;
                }elseif(self::isReplay($conn,$actor,'attendance.check_in',$requestId,$registration['id'],$attendanceDate)){
                    return ['full_name'=>$registration['full_name'],'registration_number'=>$registration['registration_number']];
                }else throw new ConflictError('Already checked in today.');
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'attendance.check_in','entityType'=>'conference_attendance','entityId'=>$registration['id'],'newValues'=>array_filter(['attendance_date'=>$attendanceDate,'method'=>$method,'revived'=>$revived?:null,'request_id'=>$requestId]),...$ctx]);
            return ['full_name'=>$registration['full_name'],'registration_number'=>$registration['registration_number']];
        });
    }

    private static function lookup(string $userId,string $conferenceId,array $row): array
    {
        $timezone=Db::pool()->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??'UTC';
        $today=Timezone::localDateKey($timezone);
        $attendance=Db::pool()->first('SELECT checked_in_at FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=? AND voided_at IS NULL LIMIT 1',[$conferenceId,$row['id'],$today]);
        $canConfirm=$row['status']==='pending'&&(AuthService::isPlatformAdmin($userId)||isset(AuthService::getConferencePermissions($userId,$conferenceId)['registration.manage']));
        return ['id'=>$row['id'],'registration_number'=>$row['registration_number'],'full_name'=>$row['full_name'],'email'=>$row['email'],'category_name'=>$row['category_name'],
            'status'=>$row['status'],'already_checked_in_today'=>$attendance!==null,'checked_in_at'=>$attendance['checked_in_at']??null,'can_confirm'=>$canConfirm];
    }

    public static function checkout(string $actor,string $conferenceId,string $registrationId,array $ctx): void
    {
        Db::txRetry($actor,static function(Connection $conn)use($actor,$conferenceId,$registrationId,$ctx):void{
            $timezone=$conn->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??null;
            if(!$timezone)throw new NotFoundError('This conference does not exist.');
            $today=Timezone::localDateKey($timezone);
            $row=$conn->first('SELECT id FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=? AND checked_out_at IS NULL AND voided_at IS NULL LIMIT 1 FOR UPDATE',[$conferenceId,$registrationId,$today]);
            if($row===null)throw new NotFoundError('No open check-in found for today.');
            $conn->run('UPDATE conference_attendance SET checked_out_at=NOW(3) WHERE id=?',[$row['id']]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'attendance.check_out','entityType'=>'conference_attendance','entityId'=>$row['id'],...$ctx]);
        });
    }

    public static function dashboard(string $conferenceId): array
    {
        $timezone=Db::pool()->first('SELECT timezone FROM conferences WHERE id=? LIMIT 1',[$conferenceId])['timezone']??'UTC';
        $today=Timezone::localDateKey($timezone);
        $registered=Db::pool()->first("SELECT COUNT(*) n FROM registrations WHERE conference_id=? AND status='confirmed'",[$conferenceId])['n']??0;
        $checked=Db::pool()->first('SELECT COUNT(*) n FROM conference_attendance WHERE conference_id=? AND attendance_date=? AND voided_at IS NULL',[$conferenceId,$today])['n']??0;
        $sessions=Db::pool()->query('SELECT s.id session_id,s.title,COUNT(sa.id) n FROM conference_sessions s LEFT JOIN session_attendance sa ON sa.session_id=s.id AND sa.voided_at IS NULL WHERE s.conference_id=? GROUP BY s.id,s.title ORDER BY s.starts_at',[$conferenceId]);
        return ['registered'=>(int)$registered,'checked_in_today'=>(int)$checked,'per_session'=>array_map(static fn(array $r):array=>['session_id'=>$r['session_id'],'title'=>$r['title'],'count'=>(int)$r['n']],$sessions)];
    }

    public static function recent(string $conferenceId): array
    {
        return ['checkins'=>Db::query('SELECT ca.id,u.full_name,r.registration_number,ca.method,ca.checked_in_at FROM conference_attendance ca JOIN registrations r ON r.id=ca.registration_id JOIN users u ON u.id=ca.user_id WHERE ca.conference_id=? AND ca.voided_at IS NULL ORDER BY ca.checked_in_at DESC LIMIT 20',[$conferenceId])];
    }
}
