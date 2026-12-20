<?php

declare(strict_types=1);

namespace App\Modules\Schedule;

use App\Core\BadRequestError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\Notifications;
use App\Support\Timezone;
use App\Support\Crypto;
use DateTimeImmutable;
use DateTimeZone;

/** Schedule module port. */
final class ScheduleService
{
    private static function equipment(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private static function roomRow(array $row): array
    {
        $row['capacity'] = $row['capacity'] === null ? null : (int) $row['capacity'];
        $row['equipment'] = self::equipment($row['equipment']);
        return $row;
    }

    public static function listRooms(string $conference): array
    {
        $rows = Db::query('SELECT id,name,room_number,building,floor,capacity,equipment,description,status FROM rooms WHERE conference_id=? ORDER BY name', [$conference]);
        return array_map(self::roomRow(...), $rows);
    }

    public static function createRoom(string $actor, string $conference, array $input): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $input): array {
            $conn->run('INSERT INTO rooms (conference_id,name,room_number,building,floor,capacity,equipment,description) VALUES (?,?,?,?,?,?,?,?)',
                [$conference,$input['name'],$input['room_number'] ?? null,$input['building'] ?? null,$input['floor'] ?? null,
                    $input['capacity'] ?? null,json_encode($input['equipment'] ?? [], JSON_THROW_ON_ERROR),$input['description'] ?? null]);
            $row = $conn->first('SELECT id FROM rooms WHERE conference_id=? AND name=? ORDER BY created_at DESC LIMIT 1', [$conference,$input['name']]);
            if (!$row) throw new \RuntimeException('Could not create the room.');
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'room.create','entityType'=>'rooms','entityId'=>$row['id'],'newValues'=>$input]);
            return ['id'=>$row['id']];
        });
    }

    private static function loadRoom(Connection $conn, string $conference, string $id): array
    {
        $row = $conn->first('SELECT id,name,room_number,building,floor,capacity,equipment,description,status FROM rooms WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
        if (!$row) throw new NotFoundError('This room does not exist.');
        return self::roomRow($row);
    }

    public static function updateRoom(string $actor, string $conference, string $id, array $input): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor,$conference,$id,$input): void {
            $old=self::loadRoom($conn,$conference,$id);
            $conn->run('UPDATE rooms SET name=?,room_number=?,building=?,floor=?,capacity=?,equipment=?,description=? WHERE id=?',
                [$input['name'],$input['room_number'] ?? null,$input['building'] ?? null,$input['floor'] ?? null,$input['capacity'] ?? null,
                    json_encode($input['equipment'] ?? [],JSON_THROW_ON_ERROR),$input['description'] ?? null,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'room.update','entityType'=>'rooms','entityId'=>$id,'oldValues'=>$old,'newValues'=>$input]);
        });
    }

    public static function setRoomStatus(string $actor, string $conference, string $id, string $status): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor,$conference,$id,$status): void {
            $current=self::loadRoom($conn,$conference,$id);
            if ($current['status']===$status) return;
            if ($status==='inactive') {
                $future=$conn->query("SELECT title,starts_at FROM conference_sessions WHERE room_id=? AND status='published' AND starts_at>NOW(3) ORDER BY starts_at",[$id]);
                if ($future!==[]) {
                    $list=implode(', ',array_map(static fn($s)=>'"'.$s['title'].'" ('.self::iso($s['starts_at']).')',$future));
                    throw new BadRequestError('This room has published future sessions and cannot be deactivated: '.$list.'.');
                }
            }
            $conn->run('UPDATE rooms SET status=? WHERE id=?',[$status,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'room.set_status','entityType'=>'rooms','entityId'=>$id,
                'oldValues'=>['status'=>$current['status']],'newValues'=>['status'=>$status]]);
        });
    }

    private static function iso(mixed $value): string
    {
        $date=$value instanceof \DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : new DateTimeImmutable((string)$value,new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function listSlots(string $conference): array
    {
        $rows=Db::query('SELECT id,label,starts_at,ends_at FROM schedule_slots WHERE conference_id=? ORDER BY starts_at',[$conference]);
        foreach($rows as &$row){$row['starts_at']=self::iso($row['starts_at']);$row['ends_at']=self::iso($row['ends_at']);} unset($row);
        return $rows;
    }

    private static function slotInput(array $input): array
    {
        try{$start=new DateTimeImmutable($input['starts_at']);$end=new DateTimeImmutable($input['ends_at']);}
        catch(\Throwable){throw new BadRequestError('Please fix the highlighted fields.',['starts_at'=>'Enter a valid start time.']);}
        if($end <= $start) throw new BadRequestError('Please fix the highlighted fields.',['ends_at'=>'End time must be after the start time.']);
        return [$start->setTimezone(new DateTimeZone('UTC')),$end->setTimezone(new DateTimeZone('UTC'))];
    }

    public static function createSlot(string $actor,string $conference,array $input): array
    {
        [$start,$end]=self::slotInput($input);
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$input,$start,$end):array{
            $conn->run('INSERT INTO schedule_slots (conference_id,label,starts_at,ends_at) VALUES (?,?,?,?)',[$conference,$input['label'],$start,$end]);
            $row=$conn->first('SELECT id FROM schedule_slots WHERE conference_id=? ORDER BY created_at DESC LIMIT 1',[$conference]);
            if(!$row)throw new \RuntimeException('Could not create the slot.');
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'schedule_slot.create','entityType'=>'schedule_slots','entityId'=>$row['id'],'newValues'=>$input]);
            return ['id'=>$row['id']];
        });
    }

    private static function loadSlot(Connection $conn,string $conference,string $id):array
    {
        $row=$conn->first('SELECT id,label,starts_at,ends_at FROM schedule_slots WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
        if(!$row)throw new NotFoundError('This time slot does not exist.');
        $row['starts_at']=self::iso($row['starts_at']);$row['ends_at']=self::iso($row['ends_at']);return $row;
    }

    public static function updateSlot(string $actor,string $conference,string $id,array $input):void
    {
        [$start,$end]=self::slotInput($input);
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$id,$input,$start,$end):void{
            $old=self::loadSlot($conn,$conference,$id);
            $conn->run('UPDATE schedule_slots SET label=?,starts_at=?,ends_at=? WHERE id=?',[$input['label'],$start,$end,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'schedule_slot.update','entityType'=>'schedule_slots','entityId'=>$id,'oldValues'=>$old,'newValues'=>$input]);
        });
    }

    public static function deleteSlot(string $actor,string $conference,string $id):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$id):void{
            $old=self::loadSlot($conn,$conference,$id);$conn->run('DELETE FROM schedule_slots WHERE id=?',[$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'schedule_slot.delete','entityType'=>'schedule_slots','entityId'=>$id,'oldValues'=>$old]);
        });
    }

    public static function copyDay(string $actor,string $conference,array $input):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$input):array{
            $conf=$conn->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference]);
            if(!$conf)throw new NotFoundError('This conference does not exist.');
            $range=Timezone::localDateRangeToUtc($input['from_date'],$input['from_date'],$conf['timezone']);
            $slots=$conn->query('SELECT label,starts_at,ends_at FROM schedule_slots WHERE conference_id=? AND starts_at>=? AND starts_at<=? ORDER BY starts_at',[$conference,$range['startUtc'],$range['endUtc']]);
            if($slots===[])return ['created'=>0];
            $from=new DateTimeImmutable($input['from_date'].'T00:00:00Z');$to=new DateTimeImmutable($input['to_date'].'T00:00:00Z');
            $offset=($to->getTimestamp()-$from->getTimestamp())*1000;
            foreach($slots as $slot){
                $start=Crypto::fromMs(Crypto::toMs($slot['starts_at'])+$offset);$end=Crypto::fromMs(Crypto::toMs($slot['ends_at'])+$offset);
                $conn->run('INSERT INTO schedule_slots (conference_id,label,starts_at,ends_at) VALUES (?,?,?,?)',[$conference,$slot['label'],$start,$end]);
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'schedule_slot.copy_day','entityType'=>'schedule_slots',
                'newValues'=>['from_date'=>$input['from_date'],'to_date'=>$input['to_date'],'count'=>count($slots)]]);
            return ['created'=>count($slots)];
        });
    }

    public static function listSessions(string $conference):array
    {
        return Db::query('SELECT id,title,session_type,description,track_id,room_id,slot_id,starts_at,ends_at,status,delivery_mode,online_url,online_instructions FROM conference_sessions WHERE conference_id=? ORDER BY starts_at',[$conference]);
    }

    public static function listChairCandidates(string $conference):array
    {
        return Db::query("SELECT DISTINCT u.id AS user_id,u.full_name FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.status='active' AND cm.role_code='session_chair' ORDER BY u.full_name",[$conference]);
    }

    public static function listSchedulable(string $conference,?string $track=null):array
    {
        $statuses=['accepted','full_paper_pending','full_paper_submitted','final_approved'];
        $sql="SELECT s.id,s.submission_code,s.title,s.status,s.track_id FROM submissions s WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status IN (?) AND NOT EXISTS (SELECT 1 FROM presentations p WHERE p.submission_id=s.id AND p.status<>'cancelled')";
        $params=[$conference,$statuses];if($track!==null){$sql.=' AND s.track_id=?';$params[]=$track;}
        $sql.=' ORDER BY s.title';return Db::query($sql,$params);
    }

    private static function sessionChairs(array $sessionIds):array
    {
        if($sessionIds===[])return [];$marks=implode(',',array_fill(0,count($sessionIds),'?'));
        $rows=Db::query("SELECT c.session_id,c.user_id,c.chair_role,u.full_name FROM session_chairs c JOIN users u ON u.id=c.user_id WHERE c.session_id IN ($marks)",$sessionIds);
        $out=[];foreach($rows as $row)$out[$row['session_id']][]=['user_id'=>$row['user_id'],'full_name'=>$row['full_name'],'chair_role'=>$row['chair_role']];return $out;
    }

    private static function sessionPresentations(array $sessionIds):array
    {
        if($sessionIds===[])return [];$marks=implode(',',array_fill(0,count($sessionIds),'?'));
        $rows=Db::query("SELECT id,session_id,submission_id,speaker_id,title,presenter_user_id,starts_at,ends_at,presentation_order,status FROM presentations WHERE session_id IN ($marks) AND status<>'cancelled' ORDER BY session_id,presentation_order",$sessionIds);
        $submissionIds=array_values(array_unique(array_filter(array_column($rows,'submission_id'))));$authors=[];$titles=[];
        if($submissionIds!==[]){$ids=implode(',',array_fill(0,count($submissionIds),'?'));
            foreach(Db::query("SELECT submission_id,full_name FROM submission_authors WHERE submission_id IN ($ids) ORDER BY submission_id,author_order",$submissionIds) as $a)$authors[$a['submission_id']][]=$a['full_name'];
            foreach(Db::query("SELECT id,title,submission_code FROM submissions WHERE id IN ($ids)",$submissionIds) as $s)$titles[$s['id']]=$s;
        }
        $speakerIds=array_values(array_unique(array_filter(array_column($rows,'speaker_id'))));$speakers=[];
        if($speakerIds!==[]){$ids=implode(',',array_fill(0,count($speakerIds),'?'));foreach(Db::query("SELECT id,full_name FROM conference_speakers WHERE id IN ($ids)",$speakerIds) as $s)$speakers[$s['id']]=$s['full_name'];}
        $out=[];foreach($rows as $p){$sid=$p['submission_id'];$spid=$p['speaker_id'];$out[$p['session_id']][]=[
            'id'=>$p['id'],'title'=>$sid!==null?($titles[$sid]['title']??''):($p['title']??''),'starts_at'=>$p['starts_at'],'ends_at'=>$p['ends_at'],
            'presentation_order'=>(int)$p['presentation_order'],'submission_code'=>$sid!==null?($titles[$sid]['submission_code']??null):null,
            'authors'=>$sid!==null?($authors[$sid]??[]):null,'speaker_name'=>$spid!==null?($speakers[$spid]??null):null];}
        return $out;
    }

    private static function assembleSessions(string $filter,array $params,bool $online=false):array
    {
        $sessions=Db::query("SELECT s.id,s.title,s.session_type,s.description,s.starts_at,s.ends_at,s.status,s.delivery_mode,s.online_url,s.online_instructions,
            r.id AS room_id,r.name AS room_name,r.room_number,r.building,t.id AS track_id,t.name AS track_name FROM conference_sessions s
            JOIN rooms r ON r.id=s.room_id LEFT JOIN conference_tracks t ON t.id=s.track_id WHERE $filter ORDER BY s.starts_at",$params);
        if($sessions===[])return [];$ids=array_column($sessions,'id');$chairs=self::sessionChairs($ids);$presentations=self::sessionPresentations($ids);$out=[];
        foreach($sessions as $s){$row=['id'=>$s['id'],'title'=>$s['title'],'session_type'=>$s['session_type'],'description'=>$s['description'],
            'starts_at'=>$s['starts_at'],'ends_at'=>$s['ends_at'],'status'=>$s['status'],'delivery_mode'=>$s['delivery_mode'],
            ...($online?['online_url'=>$s['online_url'],'online_instructions'=>$s['online_instructions']]:[]),
            'room'=>['id'=>$s['room_id'],'name'=>$s['room_name'],'room_number'=>$s['room_number'],'building'=>$s['building']],
            'track'=>$s['track_id']?['id'=>$s['track_id'],'name'=>$s['track_name']]:null,'chairs'=>$chairs[$s['id']]??[],
            'presentations'=>$presentations[$s['id']]??[]];
            $out[]=$row;
        }return $out;
    }

    public static function getPublicSchedule(string $conference):array{return self::assembleSessions("s.conference_id=? AND s.status='published'",[$conference]);}
    public static function getAudienceSchedule(string $conference):array{return self::assembleSessions("s.conference_id=? AND s.status IN ('published','cancelled')",[$conference]);}
    public static function getConvenorSchedule(string $conference):array{return self::assembleSessions("s.conference_id=? AND s.status<>'cancelled'",[$conference],true);}
    public static function getSessionDetail(string $conference,string $session):?array
    {
        $rows=self::assembleSessions('s.id=? AND s.conference_id=?',[$session,$conference],true);return $rows[0]??null;
    }

    private static function recordAudienceScheduleChange(Connection $conn,string $conference,string $session,string $actor,array $before,array $after):void
    {
        $kinds=[];
        if($before['status']!=='published'&&!($before['status']==='cancelled'&&$after['status']==='published'))return;
        if($before['status']==='published'&&in_array($after['status'],['cancelled','draft'],true))$kinds=['cancelled'];
        else {
            if($before['status']==='cancelled'&&$after['status']==='published')$kinds[]='reinstated';
            $beforeStart=$before['starts_at'] instanceof \DateTimeInterface?$before['starts_at']->getTimestamp():strtotime((string)$before['starts_at']);
            $afterStart=$after['starts_at'] instanceof \DateTimeInterface?$after['starts_at']->getTimestamp():strtotime((string)$after['starts_at']);
            $beforeEnd=$before['ends_at'] instanceof \DateTimeInterface?$before['ends_at']->getTimestamp():strtotime((string)$before['ends_at']);
            $afterEnd=$after['ends_at'] instanceof \DateTimeInterface?$after['ends_at']->getTimestamp():strtotime((string)$after['ends_at']);
            if($beforeStart!==$afterStart||$beforeEnd!==$afterEnd)$kinds[]='time';
            if(($before['room_id']??null)!==($after['room_id']??null))$kinds[]='room';
            if($before['title']!==$after['title'])$kinds[]='title';
            if($before['delivery_mode']!==$after['delivery_mode'])$kinds[]='mode';
        }
        if($kinds===[])return;
        $conf=$conn->first('SELECT timezone FROM conferences WHERE id=? LIMIT 1',[$conference]);$zone=$conf['timezone']??'Asia/Kathmandu';
        $parts=[];$roomName=null;
        if(in_array('room',$kinds,true)&&$after['room_id'])$roomName=$conn->first('SELECT name FROM rooms WHERE id=? LIMIT 1',[$after['room_id']])['name']??null;
        foreach($kinds as $kind){
            if($kind==='cancelled')$parts[]='cancelled';
            if($kind==='reinstated')$parts[]='back on the programme';
            if($kind==='time'){
                $start=$after['starts_at'] instanceof \DateTimeInterface?$after['starts_at']:new DateTimeImmutable((string)$after['starts_at'],new DateTimeZone('UTC'));
                $end=$after['ends_at'] instanceof \DateTimeInterface?$after['ends_at']:new DateTimeImmutable((string)$after['ends_at'],new DateTimeZone('UTC'));
                $format=static function(DateTimeImmutable|\DateTimeInterface $date,string $tz,string $pattern):string{$f=new \IntlDateFormatter('en-GB',\IntlDateFormatter::NONE,\IntlDateFormatter::NONE,$tz,\IntlDateFormatter::GREGORIAN,$pattern);return $f->format($date)?:$date->format('Y-m-d H:i');};
                $parts[]='moved to '.$format(DateTimeImmutable::createFromInterface($start),$zone,'EEE d MMM, HH:mm').'-'.$format(DateTimeImmutable::createFromInterface($end),$zone,'HH:mm');
            }
            if($kind==='room')$parts[]=$roomName?'now in '.$roomName:'room changed';
            if($kind==='title')$parts[]='renamed from "'.$before['title'].'"';
            if($kind==='mode')$parts[]='now '.(['in_person'=>'in person','online'=>'online','hybrid'=>'in person and online'][$after['delivery_mode']]??$after['delivery_mode']);
        }
        $summary=substr($after['title'].': '.implode('; ',$parts).'.',0,500);
        $conn->run('INSERT INTO schedule_changes (conference_id,session_id,change_kinds,summary,changed_by) VALUES (?,?,?,?,?)',[$conference,$session,json_encode($kinds),$summary,$actor]);
        $title=in_array('cancelled',$kinds,true)?'Session cancelled':'Schedule changed';
        $conn->run("INSERT INTO notifications (user_id,conference_id,type,title,body,link_path,entity_type,entity_id)
            SELECT u.id,?,'schedule',?,?,'/portal/programme','conference_sessions',? FROM registrations r
            JOIN users u ON u.id=r.user_id JOIN conference_members cm ON cm.conference_id=r.conference_id AND cm.user_id=r.user_id
                AND cm.role_code='attendee' AND cm.status='active' WHERE r.conference_id=? AND r.status='confirmed'",
            [$conference,$title,$summary,$session,$conference]);
    }

    private static function notifyAudienceSessionRemoved(Connection $conn,string $conference,string $session,array $before):void
    {
        if($before['status']!=='published')return;$summary=substr($before['title'].': removed from the programme.',0,500);
        $conn->run("INSERT INTO notifications (user_id,conference_id,type,title,body,link_path,entity_type,entity_id)
            SELECT u.id,?,'schedule','Session cancelled',?,'/portal/programme','conference_sessions',? FROM registrations r
            JOIN users u ON u.id=r.user_id JOIN conference_members cm ON cm.conference_id=r.conference_id AND cm.user_id=r.user_id
                AND cm.role_code='attendee' AND cm.status='active' WHERE r.conference_id=? AND r.status='confirmed'",
            [$conference,$summary,$session,$conference]);
    }

    private static function notifyScheduleChange(Connection $conn,string $conference,string $title,string $room,DateTimeImmutable|string $startsAt,array $recipient):void
    {
        $conf=$conn->first('SELECT code FROM conferences WHERE id=? LIMIT 1',[$conference]);
        $start=$startsAt instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($startsAt):self::parseSessionDate($startsAt,'starts_at');
        $data=['full_name'=>$recipient['full_name'],'title'=>$title,'starts_at'=>$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z'),
            'room_name'=>$room,'conference_code'=>$conf['code']??''];
        $tpl=$conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='schedule_changed' LIMIT 1");
        EmailQueue::queue($conn,['userId'=>$recipient['user_id'],'conferenceId'=>$conference,'recipientEmail'=>$recipient['email'],
            'templateKey'=>'schedule_changed','subject'=>$tpl?EmailQueue::render($tpl['subject'],$data):'Schedule change: '.$title,
            'templateData'=>$data,'entityType'=>'conference_sessions']);
        Notifications::notifyUser($conn,['userId'=>$recipient['user_id'],'conferenceId'=>$conference,'type'=>'schedule','title'=>'Schedule change',
            'body'=>'"'.$title.'" has moved to '.$data['starts_at'].' in '.$room.'.']);
    }

    public static function assignSessionChair(string $actor,string $conference,string $session,array $input):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$input):void{
            $current=$conn->first('SELECT id,title,room_id,starts_at FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]);
            if(!$current)throw new NotFoundError('This session does not exist.');
            if(!$conn->first("SELECT 1 FROM conference_members WHERE conference_id=? AND user_id=? AND status='active' AND role_code='session_chair' LIMIT 1",[$conference,$input['user_id']]))
                throw new BadRequestError('This person does not hold the session chair role for this conference yet.');
            $conn->run('INSERT INTO session_chairs (session_id,user_id,chair_role) VALUES (?,?,?)',[$session,$input['user_id'],$input['chair_role']]);
            $recipient=$conn->first('SELECT id AS user_id,full_name,email FROM users WHERE id=? LIMIT 1',[$input['user_id']]);
            $room=$conn->first('SELECT name FROM rooms WHERE id=? LIMIT 1',[$current['room_id']]);
            if($recipient)self::notifyScheduleChange($conn,$conference,$current['title'],$room['name']??'',$current['starts_at'],$recipient);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'session.assign_chair','entityType'=>'session_chairs','entityId'=>$session,'newValues'=>$input]);
        });
    }

    public static function removeSessionChair(string $actor,string $conference,string $session,string $user):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$user):void{
            if(!$conn->first('SELECT id FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]))throw new NotFoundError('This session does not exist.');
            $result=$conn->run('DELETE FROM session_chairs WHERE session_id=? AND user_id=?',[$session,$user]);
            if($result->affectedRows===0)throw new NotFoundError('This person is not a chair of this session.');
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'session.remove_chair','entityType'=>'session_chairs','entityId'=>$session,'oldValues'=>['user_id'=>$user]]);
        });
    }

    public static function scheduleWarnings(string $conference):array
    {
        $statuses=['accepted','full_paper_pending','full_paper_submitted','final_approved'];
        $unscheduled=Db::query("SELECT id,title,submission_code FROM submissions WHERE conference_id=? AND deleted_at IS NULL AND status IN (?) AND NOT EXISTS (SELECT 1 FROM presentations p WHERE p.submission_id=submissions.id AND p.status<>'cancelled') ORDER BY title",[$conference,$statuses]);
        $noChair=Db::query("SELECT s.id,s.title,s.starts_at FROM conference_sessions s WHERE s.conference_id=? AND s.status='published' AND s.session_type<>'break' AND NOT EXISTS (SELECT 1 FROM session_chairs c WHERE c.session_id=s.id) ORDER BY s.starts_at",[$conference]);
        return ['unscheduled_papers'=>$unscheduled,'sessions_without_chair'=>$noChair];
    }

    public static function getMyChairSessions(string $user):array
    {
        return Db::query("SELECT s.conference_id,co.name AS conference_name,s.id AS session_id,s.title,r.name AS room_name,s.starts_at,s.ends_at
            FROM session_chairs c JOIN conference_sessions s ON s.id=c.session_id JOIN conferences co ON co.id=s.conference_id JOIN rooms r ON r.id=s.room_id
            WHERE c.user_id=? AND s.status<>'cancelled' ORDER BY s.starts_at",[$user]);
    }

    public static function getMyPresentations(string $conference,string $user):array
    {
        return Db::query("SELECT s.title AS session_title,r.name AS room_name,p.starts_at,p.ends_at,COALESCE(sub.title,p.title) AS title FROM presentations p
            JOIN conference_sessions s ON s.id=p.session_id JOIN rooms r ON r.id=s.room_id LEFT JOIN submissions sub ON sub.id=p.submission_id
            WHERE p.conference_id=? AND p.presenter_user_id=? AND p.status<>'cancelled' AND s.status='published' ORDER BY p.starts_at",[$conference,$user]);
    }

    private static function parseSessionDate(string $value,string $field):DateTimeImmutable
    {
        try{$date=new DateTimeImmutable($value,new DateTimeZone('UTC'));}
        catch(\Throwable){throw new BadRequestError('Please fix the highlighted fields.',[$field=>'Enter a valid '.($field==='starts_at'?'start':'end').' time.']);}
        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    private static function validateSessionInput(array $input):array
    {
        $start=self::parseSessionDate($input['starts_at'],'starts_at');$end=self::parseSessionDate($input['ends_at'],'ends_at');
        if($end<=$start)throw new BadRequestError('Please fix the highlighted fields.',['ends_at'=>'End time must be after the start time.']);
        $mode=$input['delivery_mode']??'in_person';$url=$input['online_url']??null;
        if($mode!=='in_person'&&!$url)throw new BadRequestError('Please fix the highlighted fields.',['online_url'=>'Add the online meeting link for an online or hybrid session.']);
        if($url!==null&&preg_match('/^https:\/\/\S+$/i',$url)!==1)throw new BadRequestError('Please fix the highlighted fields.',['online_url'=>'The link must start with https://']);
        return [$start,$end,$mode,$mode==='in_person'?null:$url];
    }

    /** slot_id's foreign key is not scoped by conference (rooms and tracks are), so another conference's slot was accepted
     *  (code review audit, CR-16). */
    private static function assertSlotInConference(Connection $conn,string $conference,?string $slot):void
    {
        if($slot!==null&&!$conn->first('SELECT 1 FROM schedule_slots WHERE id=? AND conference_id=? LIMIT 1',[$slot,$conference]))
            throw new BadRequestError('Please fix the highlighted fields.',['slot_id'=>'Choose a time slot of this conference.']);
    }
    private static function assertSessionWithinDates(Connection $conn,string $conference,DateTimeImmutable $start,DateTimeImmutable $end):void
    {
        $row=$conn->first('SELECT start_date,end_date,timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference]);
        if(!$row)throw new NotFoundError('This conference does not exist.');
        $startDate=$row['start_date'] instanceof \DateTimeInterface?$row['start_date']->format('Y-m-d'):(string)$row['start_date'];
        $endDate=$row['end_date'] instanceof \DateTimeInterface?$row['end_date']->format('Y-m-d'):(string)$row['end_date'];
        $range=Timezone::localDateRangeToUtc($startDate,$endDate,$row['timezone']);
        if(Crypto::toMs($start)<Crypto::toMs($range['startUtc'])||Crypto::toMs($end)>Crypto::toMs($range['endUtc']))
            throw new BadRequestError('This session must fall within the conference dates.',['starts_at'=>'This session must fall within the conference dates.']);
    }

    private static function maskSessionUrl(array $input,bool $preserveNullInstructions=false):array
    {
        $input['online_url']=!empty($input['online_url'])?'(set)':null;
        // Zod omits optional undefined values when JSON-serializing the audit payload.
        if(!$preserveNullInstructions&&($input['online_instructions']??null)===null)unset($input['online_instructions']);
        return $input;
    }

    public static function createSession(string $actor,string $conference,array $input):array
    {
        [$start,$end,$mode,$url]=self::validateSessionInput($input);
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$input,$start,$end,$mode,$url):array{
            self::assertSessionWithinDates($conn,$conference,$start,$end);self::assertSlotInConference($conn,$conference,$input['slot_id']??null);
            $conn->run('INSERT INTO conference_sessions (conference_id,room_id,track_id,slot_id,title,session_type,description,starts_at,ends_at,status,delivery_mode,online_url,online_instructions) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$conference,$input['room_id'],$input['track_id'],$input['slot_id']??null,$input['title'],$input['session_type'],$input['description']??null,$start,$end,$input['status'],$mode,$url,$input['online_instructions']??null]);
            $row=$conn->first('SELECT id FROM conference_sessions WHERE conference_id=? ORDER BY created_at DESC LIMIT 1',[$conference]);
            if(!$row)throw new \RuntimeException('Could not create the session.');
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'session.create','entityType'=>'conference_sessions','entityId'=>$row['id'],'newValues'=>self::maskSessionUrl($input)]);
            return ['id'=>$row['id']];
        });
    }

    public static function updateSession(string $actor,string $conference,string $session,array $input):void
    {
        [$start,$end,$mode,$url]=self::validateSessionInput($input);
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$input,$start,$end,$mode,$url):void{
            $current=$conn->first('SELECT id,title,session_type,description,track_id,room_id,slot_id,starts_at,ends_at,status,delivery_mode,online_url,online_instructions FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]);
            if(!$current)throw new NotFoundError('This session does not exist.');
            self::assertSessionWithinDates($conn,$conference,$start,$end);self::assertSlotInConference($conn,$conference,$input['slot_id']??null);
            $after=$input;$after['starts_at']=$start;$after['ends_at']=$end;$after['delivery_mode']=$mode;$after['online_url']=$url;
            self::recordAudienceScheduleChange($conn,$conference,$session,$actor,$current,$after);
            $changed=$current['room_id']!==$input['room_id']||Crypto::toMs($current['starts_at'])!==Crypto::toMs($start)||Crypto::toMs($current['ends_at'])!==Crypto::toMs($end);
            if($current['status']==='published'&&$changed){
                $room=$conn->first('SELECT name FROM rooms WHERE id=? LIMIT 1',[$input['room_id']]);
                $recipients=$conn->query("SELECT DISTINCT u.id AS user_id,u.full_name,u.email FROM session_chairs sc JOIN users u ON u.id=sc.user_id WHERE sc.session_id=?
                    UNION SELECT DISTINCT u.id AS user_id,u.full_name,u.email FROM presentations p JOIN users u ON u.id=p.presenter_user_id WHERE p.session_id=? AND p.status<>'cancelled'",[$session,$session]);
                foreach($recipients as $recipient)self::notifyScheduleChange($conn,$conference,$input['title'],$room['name']??'', $start,$recipient);
            }
            $conn->run('UPDATE conference_sessions SET room_id=?,track_id=?,slot_id=?,title=?,session_type=?,description=?,starts_at=?,ends_at=?,status=?,delivery_mode=?,online_url=?,online_instructions=? WHERE id=?',
                [$input['room_id'],$input['track_id'],$input['slot_id']??null,$input['title'],$input['session_type'],$input['description']??null,$start,$end,$input['status'],$mode,$url,$input['online_instructions']??null,$session]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'session.update','entityType'=>'conference_sessions','entityId'=>$session,
                'oldValues'=>self::maskSessionUrl($current,true),'newValues'=>self::maskSessionUrl($input)]);
        });
    }

    public static function deleteSession(string $actor,string $conference,string $session):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session):void{
            $current=$conn->first('SELECT id,title,session_type,description,track_id,room_id,slot_id,starts_at,ends_at,status,delivery_mode,online_url,online_instructions FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]);
            if(!$current)throw new NotFoundError('This session does not exist.');
            self::notifyAudienceSessionRemoved($conn,$conference,$session,$current);
            $conn->run('DELETE FROM conference_sessions WHERE id=?',[$session]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'session.delete','entityType'=>'conference_sessions','entityId'=>$session,'oldValues'=>$current]);
        });
    }

    public static function addSpeakerPresentation(string $actor,string $conference,string $session,array $input):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$input):array{
            if(!$conn->first('SELECT id FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]))throw new NotFoundError('This session does not exist.');
            $speaker=$conn->first('SELECT id,user_id FROM conference_speakers WHERE id=? AND conference_id=? LIMIT 1',[$input['speaker_id'],$conference]);
            if(!$speaker)throw new NotFoundError('This speaker does not exist.');
            $last=$conn->first("SELECT presentation_order,ends_at FROM presentations WHERE session_id=? AND status<>'cancelled' ORDER BY presentation_order DESC LIMIT 1",[$session]);
            $base=$last['ends_at']??$conn->first('SELECT starts_at FROM conference_sessions WHERE id=? LIMIT 1',[$session])['starts_at'];
            $start=$base instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($base):new DateTimeImmutable((string)$base,new DateTimeZone('UTC'));
            $end=$start->modify('+'.(int)$input['duration_minutes'].' minutes');$order=(int)($last['presentation_order']??0)+1;
            $conn->run('INSERT INTO presentations (conference_id,session_id,speaker_id,title,presenter_user_id,starts_at,ends_at,presentation_order) VALUES (?,?,?,?,?,?,?,?)',
                [$conference,$session,$speaker['id'],$input['title'],$speaker['user_id'],$start,$end,$order]);
            $row=$conn->first('SELECT id FROM presentations WHERE session_id=? AND speaker_id=? ORDER BY created_at DESC LIMIT 1',[$session,$speaker['id']]);
            if(!$row)throw new \RuntimeException('Could not schedule this talk.');
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'presentation.add_speaker','entityType'=>'presentations','entityId'=>$row['id'],'newValues'=>$input]);
            return ['id'=>$row['id']];
        });
    }

    public static function addPaperPresentation(string $actor,string $conference,string $session,array $input):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$input):array{
            $current=$conn->first('SELECT id,title,room_id,starts_at FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]);
            if(!$current)throw new NotFoundError('This session does not exist.');
            $submission=$conn->first('SELECT id,title,status FROM submissions WHERE id=? AND conference_id=? AND deleted_at IS NULL LIMIT 1 FOR UPDATE',[$input['submission_id'],$conference]);
            if(!$submission)throw new NotFoundError('This paper does not exist.');
            if(!in_array($submission['status'],['accepted','full_paper_pending','full_paper_submitted','final_approved'],true))throw new BadRequestError('This paper is not accepted yet, or has already been scheduled.');
            if($submission['status']==='full_paper_pending')throw new BadRequestError('This paper is waiting for its full paper. Schedule it once the full paper is submitted and approved.');
            if($submission['status']==='full_paper_submitted')throw new BadRequestError("This paper's full paper still needs a decision. Approve it on the Submissions tab, then schedule it.");
            $author=$conn->first('SELECT user_id,full_name,email FROM submission_authors WHERE submission_id=? AND is_corresponding=TRUE LIMIT 1',[$submission['id']]);
            $last=$conn->first("SELECT presentation_order,ends_at FROM presentations WHERE session_id=? AND status<>'cancelled' ORDER BY presentation_order DESC LIMIT 1",[$session]);
            $base=$last['ends_at']??$current['starts_at'];$start=$base instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($base):new DateTimeImmutable((string)$base,new DateTimeZone('UTC'));
            $end=$start->modify('+'.(int)$input['duration_minutes'].' minutes');$order=(int)($last['presentation_order']??0)+1;
            $conn->run('INSERT INTO presentations (conference_id,session_id,submission_id,presenter_user_id,starts_at,ends_at,presentation_order) VALUES (?,?,?,?,?,?,?)',
                [$conference,$session,$submission['id'],$author['user_id']??null,$start,$end,$order]);
            $row=$conn->first('SELECT id FROM presentations WHERE session_id=? AND submission_id=? ORDER BY created_at DESC LIMIT 1',[$session,$submission['id']]);
            if(!$row)throw new \RuntimeException('Could not schedule this paper.');
            $conn->run('SET @app_reason=?',['Scheduled into session: '.$current['title']]);
            try{$conn->run("UPDATE submissions SET status='scheduled' WHERE id=?",[$submission['id']]);}catch(\Throwable $e){\App\Core\Errors::mapDatabaseError($e);}
            if($author){$conf=$conn->first('SELECT code FROM conferences WHERE id=? LIMIT 1',[$conference]);$room=$conn->first('SELECT name FROM rooms WHERE id=? LIMIT 1',[$current['room_id']]);
                $data=['full_name'=>$author['full_name'],'title'=>$submission['title'],'starts_at'=>$start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z'),'room_name'=>$room['name']??'','conference_code'=>$conf['code']??''];
                $tpl=$conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='presentation_scheduled' LIMIT 1");
                EmailQueue::queue($conn,['userId'=>$author['user_id'],'conferenceId'=>$conference,'recipientEmail'=>$author['email'],'templateKey'=>'presentation_scheduled',
                    'subject'=>$tpl?EmailQueue::render($tpl['subject'],$data):'Your presentation schedule: '.$submission['title'],'templateData'=>$data]);
                if($author['user_id'])Notifications::notifyUser($conn,['userId'=>$author['user_id'],'conferenceId'=>$conference,'type'=>'schedule','title'=>'Your presentation is scheduled',
                    'body'=>'"'.$submission['title'].'" is scheduled for '.$data['starts_at'].' in '.$data['room_name'].'.']);
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'presentation.add_paper','entityType'=>'presentations','entityId'=>$row['id'],'newValues'=>['submission_id'=>$submission['id'],'session_id'=>$session]]);
            return ['id'=>$row['id']];
        });
    }

    public static function removePresentation(string $actor,string $conference,string $session,string $presentation):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$presentation):void{
            $current=$conn->first('SELECT id,session_id,submission_id,speaker_id,title,presenter_user_id,starts_at,ends_at,presentation_order,status FROM presentations WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$presentation,$conference]);
            if(!$current||$current['session_id']!==$session)throw new NotFoundError('This presentation does not exist.');
            $conn->run("UPDATE presentations SET status='cancelled' WHERE id=?",[$presentation]);
            if($current['submission_id']){
                $submission=$conn->first('SELECT status FROM submissions WHERE id=? LIMIT 1',[$current['submission_id']]);
                if(($submission['status']??null)==='scheduled'){$history=$conn->first("SELECT from_status FROM submission_status_history WHERE submission_id=? AND to_status='scheduled' ORDER BY changed_at DESC LIMIT 1",[$current['submission_id']]);
                    $revert=($history['from_status']??null)==='final_approved'?'final_approved':'accepted';$conn->run('SET @app_reason=?',['Removed from the programme']);
                    try{$conn->run('UPDATE submissions SET status=? WHERE id=?',[$revert,$current['submission_id']]);}catch(\Throwable $e){\App\Core\Errors::mapDatabaseError($e);}}
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'presentation.remove','entityType'=>'presentations','entityId'=>$presentation,'oldValues'=>$current]);
        });
    }

    public static function reorderPresentations(string $actor,string $conference,string $session,array $presentationIds):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$presentationIds):void{
            $sessionRow=$conn->first('SELECT starts_at FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$session,$conference]);
            if(!$sessionRow)throw new NotFoundError('This session does not exist.');
            $rows=$conn->query("SELECT id,starts_at,ends_at,status FROM presentations WHERE session_id=? AND status<>'cancelled' FOR UPDATE",[$session]);$byId=[];
            foreach($rows as $row)$byId[$row['id']]=$row;
            if(count($presentationIds)!==count($rows)||array_diff($presentationIds,array_keys($byId))!==[])throw new BadRequestError('The list of presentations does not match this session.');
            foreach($presentationIds as $id)$conn->run("UPDATE presentations SET status='cancelled' WHERE id=?",[$id]);
            $cursor=$sessionRow['starts_at'] instanceof \DateTimeInterface?DateTimeImmutable::createFromInterface($sessionRow['starts_at']):new DateTimeImmutable((string)$sessionRow['starts_at'],new DateTimeZone('UTC'));
            foreach($presentationIds as $i=>$id){$old=$byId[$id];$duration=Crypto::toMs($old['ends_at'])-Crypto::toMs($old['starts_at']);$end=Crypto::fromMs(Crypto::toMs($cursor)+$duration);
                $conn->run('UPDATE presentations SET presentation_order=?,starts_at=?,ends_at=?,status=? WHERE id=?',[$i+1,$cursor,$end,$old['status'],$id]);$cursor=$end;}
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'presentation.reorder','entityType'=>'conference_sessions','entityId'=>$session,'newValues'=>['presentation_ids'=>$presentationIds]]);
        });
    }

    /** The presentation must belong to the session the caller was authorised for: a chair is allowed only their own
     *  session, and checking the session in the path but not the presentation let them mark any session's talks
     *  (code review audit, CR-17). */
    public static function markPresentation(string $actor,string $conference,string $session,string $presentation,string $status):void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$presentation,$status):void{
            $current=$conn->first('SELECT id,submission_id,status FROM presentations WHERE id=? AND conference_id=? AND session_id=? LIMIT 1 FOR UPDATE',[$presentation,$conference,$session]);
            if(!$current)throw new NotFoundError('This presentation does not exist.');
            $conn->run('UPDATE presentations SET status=?,marked_by=?,marked_at=NOW(3) WHERE id=?',[$status,$actor,$presentation]);
            if($status==='presented'&&$current['submission_id']){
                $sub=$conn->first('SELECT status FROM submissions WHERE id=? LIMIT 1',[$current['submission_id']]);
                if(($sub['status']??null)==='scheduled'){$conn->run('SET @app_reason=?',['Marked presented']);try{$conn->run("UPDATE submissions SET status='presented' WHERE id=?",[$current['submission_id']]);}catch(\Throwable $e){\App\Core\Errors::mapDatabaseError($e);}}
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'presentation.mark','entityType'=>'presentations','entityId'=>$presentation,'oldValues'=>['status'=>$current['status']],'newValues'=>['status'=>$status]]);
        });
    }

    public static function assertCanManageAttendance(string $user,string $conference,string $session):void
    {
        if(AuthService::isPlatformAdmin($user))return;
        if(isset(AuthService::getConferencePermissions($user,$conference)['schedule.manage']))return;
        if(Db::pool()->first('SELECT 1 FROM session_chairs WHERE session_id=? AND user_id=? LIMIT 1',[$session,$user]))return;
        throw new ForbiddenError('You do not have permission to do this.');
    }
}

