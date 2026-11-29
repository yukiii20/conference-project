<?php

declare(strict_types=1);

namespace App\Modules\Agenda;

use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Schedule\ScheduleService;
use App\Support\Audit;
use App\Support\Crypto;
use DateTimeImmutable;
use DateTimeZone;

final class AgendaService
{
    private const REFRESH_MINUTES=60;

    private static function conference(string $id):array
    {
        return Db::pool()->first('SELECT id,name,slug,timezone,venue_name,address,city,location_map_url FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$id])
            ?? throw new NotFoundError('This conference does not exist.');
    }

    public static function listConferences(string $user):array
    {
        return Db::query("SELECT c.id,c.name,c.slug FROM conferences c WHERE c.deleted_at IS NULL AND (
            EXISTS(SELECT 1 FROM registrations r WHERE r.conference_id=c.id AND r.user_id=? AND r.status<>'cancelled')
            OR EXISTS(SELECT 1 FROM conference_members m WHERE m.conference_id=c.id AND m.user_id=? AND m.status='active')
            OR EXISTS(SELECT 1 FROM agenda_items a WHERE a.conference_id=c.id AND a.user_id=?)) ORDER BY c.start_date DESC",[$user,$user,$user]);
    }

    public static function getMine(string $conference,string $user):array
    {
        $conf=self::conference($conference);
        $starred=array_fill_keys(array_column(Db::query('SELECT session_id FROM agenda_items WHERE conference_id=? AND user_id=?',[$conference,$user]),'session_id'),true);
        $chairs=array_fill_keys(array_column(Db::query('SELECT sc.session_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id WHERE sc.user_id=? AND s.conference_id=?',[$user,$conference]),'session_id'),true);
        $presenting=array_fill_keys(array_column(Db::query("SELECT DISTINCT p.session_id FROM presentations p LEFT JOIN submission_authors sa ON sa.submission_id=p.submission_id AND sa.user_id=?
            WHERE p.conference_id=? AND p.status<>'cancelled' AND (p.presenter_user_id=? OR sa.id IS NOT NULL)",[$user,$conference,$user]),'session_id'),true);
        $schedule=ScheduleService::getPublicSchedule($conference);$selected=[];
        foreach($schedule as $s)if(isset($starred[$s['id']])||isset($chairs[$s['id']])||isset($presenting[$s['id']]))$selected[]=$s;
        $clashes=self::clashes($selected);$sessions=[];
        foreach($selected as $s){$reasons=[];if(isset($presenting[$s['id']]))$reasons[]='presenting';if(isset($chairs[$s['id']]))$reasons[]='chair';if(isset($starred[$s['id']]))$reasons[]='starred';
            $s['reasons']=$reasons;$s['clashes_with']=$clashes[$s['id']]??[];$sessions[]=$s;}
        return ['conference'=>$conf,'sessions'=>$sessions,'starred_ids'=>array_keys($starred)];
    }

    private static function clashes(array $sessions):array
    {
        usort($sessions,static fn($a,$b)=>Crypto::toMs($a['starts_at'])<=>Crypto::toMs($b['starts_at']));$out=[];$n=count($sessions);
        for($i=0;$i<$n;$i++)for($j=$i+1;$j<$n;$j++){if(Crypto::toMs($sessions[$j]['starts_at'])>=Crypto::toMs($sessions[$i]['ends_at']))break;
            $out[$sessions[$i]['id']][]=$sessions[$j]['id'];$out[$sessions[$j]['id']][]=$sessions[$i]['id'];}return $out;
    }

    public static function star(string $conference,string $user,string $session):void
    {
        if(!Db::pool()->first("SELECT 1 FROM conference_sessions WHERE id=? AND conference_id=? AND status='published' LIMIT 1",[$session,$conference]))throw new NotFoundError('This session does not exist.');
        Db::run('INSERT IGNORE INTO agenda_items (conference_id,user_id,session_id) VALUES (?,?,?)',[$conference,$user,$session]);
    }
    public static function unstar(string $conference,string $user,string $session):void
    {Db::run('DELETE FROM agenda_items WHERE conference_id=? AND user_id=? AND session_id=?',[$conference,$user,$session]);}

    private static function sessionEvent(array $s,array $conf):array
    {
        $lines=[];if($s['description'])$lines[]=$s['description'];if($s['chairs'])$lines[]='Chair: '.implode(', ',array_column($s['chairs'],'full_name'));
        foreach($s['presentations'] as $p){$who=$p['authors']&&count($p['authors'])?implode(', ',$p['authors']):($p['speaker_name']??'');$lines[]='- '.$p['title'].($who?' ('.$who.')':'');}
        $room=$s['room']?[ $s['room']['name'],!empty($s['room']['room_number'])?'Room '.$s['room']['room_number']:null,$s['room']['building']]:[];
        $room=implode(', ',array_filter($room));$location=implode(' - ',array_filter([$room,$conf['venue_name']]));
        return ['uid'=>$s['id'].'@conference-management-system','starts_at'=>$s['starts_at'],'ends_at'=>$s['ends_at'],'summary'=>$conf['name'].': '.$s['title'],
            'location'=>$location,'description'=>$lines?implode("\n",$lines):null,'url'=>Env::get('APP_URL').'/c/'.$conf['slug'].'#programme'];
    }

    public static function myIcs(string $conference,string $user):string
    {$data=self::getMine($conference,$user);$events=array_map(static fn($s)=>self::sessionEvent($s,$data['conference']),$data['sessions']);return Ics::generate($data['conference']['name'].' - My agenda',$data['conference']['timezone'],$events);}

    public static function sessionIcs(string $conference,string $session):string
    {
        $conf=self::conference($conference);foreach(ScheduleService::getPublicSchedule($conference) as $s)if($s['id']===$session)return Ics::generate($conf['name'],$conf['timezone'],[self::sessionEvent($s,$conf)]);
        throw new NotFoundError('This session does not exist.');
    }

    private static function feedUrl(string $token):string{return Env::get('APP_URL').'/api/calendar/'.$token.'.ics';}
    public static function feedUrlFor(string $conference,string $user):array
    {
        self::conference($conference);Db::run('INSERT IGNORE INTO agenda_feed_tokens (conference_id,user_id,token) VALUES (?,?,?)',[$conference,$user,Crypto::generateToken()]);
        $row=Db::pool()->first('SELECT token FROM agenda_feed_tokens WHERE conference_id=? AND user_id=? LIMIT 1',[$conference,$user]);return ['url'=>self::feedUrl($row['token'])];
    }
    public static function resetFeed(string $conference,string $user,array $audit=[]):array
    {
        self::conference($conference);$token=Crypto::generateToken();Db::tx($user,static function(Connection $conn)use($conference,$user,$token,$audit):void{
            $conn->run('INSERT INTO agenda_feed_tokens (conference_id,user_id,token) VALUES (?,?,?) ON DUPLICATE KEY UPDATE token=VALUES(token)',[$conference,$user,$token]);
            Audit::insert($conn,['actorUserId'=>$user,'conferenceId'=>$conference,'action'=>'agenda.feed_reset','entityType'=>'agenda_feed_tokens','entityId'=>$user]+$audit);});
        return ['url'=>self::feedUrl($token)];
    }
    public static function feedIcs(string $token):string
    {
        if(preg_match('/^[0-9a-f]{64}$/',$token)!==1)throw new NotFoundError('This calendar link is not valid.');
        $row=Db::pool()->first('SELECT conference_id,user_id FROM agenda_feed_tokens WHERE token=? LIMIT 1',[$token]);if(!$row)throw new NotFoundError('This calendar link is not valid.');
        $data=self::getMine($row['conference_id'],$row['user_id']);$events=array_map(static fn($s)=>self::sessionEvent($s,$data['conference']),$data['sessions']);
        return Ics::generate($data['conference']['name'].' - My agenda',$data['conference']['timezone'],$events,self::REFRESH_MINUTES);
    }
}
