<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\Timezone;

/** Read and checkout operations used by the conference attendance desk. */
final class RegistrationAttendanceService
{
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
        $row=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.registration_number,u.full_name,u.email,c.name AS category_name
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories c ON c.id=r.category_id
            WHERE r.conference_id=? AND UPPER(r.registration_number)=? LIMIT 1',[$conferenceId,mb_strtoupper(trim($code))]);
        if($row===null)throw new NotFoundError('No registration found with this ticket code in this conference.');
        return self::lookup($userId,$conferenceId,$row);
    }

    public static function lookupByQr(string $userId,string $conferenceId,string $token): array
    {
        $row=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.registration_number,u.full_name,u.email,c.name AS category_name
            FROM registrations r JOIN users u ON u.id=r.user_id JOIN registration_categories c ON c.id=r.category_id WHERE r.qr_token=? LIMIT 1',[$token]);
        if($row===null||$row['conference_id']!==$conferenceId)throw new NotFoundError('This QR code is not registered for this conference.');
        return self::lookup($userId,$conferenceId,$row);
    }

    public static function checkinByQr(string $actor,string $conferenceId,string $token,?string $date,array $ctx): array
    {
        $row=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.user_id,u.full_name,r.registration_number FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.qr_token=? LIMIT 1',[$token]);
        if($row===null)throw new NotFoundError('This QR code is not registered for any conference.');
        return self::performCheckin($actor,$conferenceId,$row,'qr',$date,$ctx);
    }

    private static function performCheckin(string $actor,string $conferenceId,array $registration,string $method,?string $date,array $ctx): array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$registration,$method,$date,$ctx):array{
            if($registration['conference_id']!==$conferenceId)throw new BadRequestError('This registration is for a different conference.');
            if($registration['status']==='cancelled')throw new BadRequestError('This registration has been cancelled.');
            if($registration['status']!=='confirmed')throw new BadRequestError('This registration is not confirmed yet.');
            $timezone=$conn->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??null;
            if(!$timezone)throw new NotFoundError('This conference does not exist.');
            $attendanceDate=$date??Timezone::localDateKey($timezone);
            try{$conn->run('INSERT INTO conference_attendance (conference_id,registration_id,user_id,attendance_date,method,checked_in_by) VALUES (?,?,?,?,?,?)',[$conferenceId,$registration['id'],$registration['user_id'],$attendanceDate,$method,$actor]);}
            catch(\App\Core\DbError $e){if($e->errno===1062)throw new ConflictError('Already checked in today.');throw $e;}
            \App\Support\Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'attendance.check_in','entityType'=>'conference_attendance','entityId'=>$registration['id'],'newValues'=>['attendance_date'=>$attendanceDate,'method'=>$method],...$ctx]);
            return ['full_name'=>$registration['full_name'],'registration_number'=>$registration['registration_number']];
        });
    }

    private static function lookup(string $userId,string $conferenceId,array $row): array
    {
        $timezone=Db::pool()->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??'UTC';
        $today=Timezone::localDateKey($timezone);
        $attendance=Db::pool()->first('SELECT checked_in_at FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=? LIMIT 1',[$conferenceId,$row['id'],$today]);
        $canConfirm=$row['status']==='pending'&&(AuthService::isPlatformAdmin($userId)||isset(AuthService::getConferencePermissions($userId,$conferenceId)['registration.manage']));
        return ['id'=>$row['id'],'registration_number'=>$row['registration_number'],'full_name'=>$row['full_name'],'email'=>$row['email'],'category_name'=>$row['category_name'],
            'status'=>$row['status'],'already_checked_in_today'=>$attendance!==null,'checked_in_at'=>$attendance['checked_in_at']??null,'can_confirm'=>$canConfirm];
    }

    public static function checkout(string $actor,string $conferenceId,string $registrationId,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$registrationId,$ctx):void{
            $timezone=$conn->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??null;
            if(!$timezone)throw new NotFoundError('This conference does not exist.');
            $today=Timezone::localDateKey($timezone);
            $row=$conn->first('SELECT id FROM conference_attendance WHERE conference_id=? AND registration_id=? AND attendance_date=? AND checked_out_at IS NULL LIMIT 1 FOR UPDATE',[$conferenceId,$registrationId,$today]);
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
        $checked=Db::pool()->first('SELECT COUNT(*) n FROM conference_attendance WHERE conference_id=? AND attendance_date=?',[$conferenceId,$today])['n']??0;
        $sessions=Db::pool()->query('SELECT s.id session_id,s.title,COUNT(sa.id) n FROM conference_sessions s LEFT JOIN session_attendance sa ON sa.session_id=s.id WHERE s.conference_id=? GROUP BY s.id,s.title ORDER BY s.starts_at',[$conferenceId]);
        return ['registered'=>(int)$registered,'checked_in_today'=>(int)$checked,'per_session'=>array_map(static fn(array $r):array=>['session_id'=>$r['session_id'],'title'=>$r['title'],'count'=>(int)$r['n']],$sessions)];
    }

    public static function recent(string $conferenceId): array
    {
        return ['checkins'=>Db::query('SELECT ca.id,u.full_name,r.registration_number,ca.method,ca.checked_in_at FROM conference_attendance ca JOIN registrations r ON r.id=ca.registration_id JOIN users u ON u.id=ca.user_id WHERE ca.conference_id=? ORDER BY ca.checked_in_at DESC LIMIT 20',[$conferenceId])];
    }
}
