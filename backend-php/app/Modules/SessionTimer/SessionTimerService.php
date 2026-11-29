<?php

declare(strict_types=1);

namespace App\Modules\SessionTimer;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Schedule\ScheduleService;
use App\Support\Audit;

final class SessionTimerService
{
    public static function defaults(string $conference):array
    {
        $row=Db::pool()->first('SELECT timer_talk_minutes,timer_qa_minutes FROM conference_settings WHERE conference_id=? LIMIT 1',[$conference]);
        return ['talk_minutes'=>(int)($row['timer_talk_minutes']??15),'qa_minutes'=>(int)($row['timer_qa_minutes']??5)];
    }
    public static function updateDefaults(string $actor,string $conference,array $input,array $audit=[]):array
    {
        $before=self::defaults($conference);Db::tx($actor,static function(Connection $conn)use($actor,$conference,$input,$before,$audit):void{
            $conn->run('INSERT INTO conference_settings (conference_id,timer_talk_minutes,timer_qa_minutes) VALUES (?,?,?) ON DUPLICATE KEY UPDATE timer_talk_minutes=VALUES(timer_talk_minutes),timer_qa_minutes=VALUES(timer_qa_minutes)',[$conference,$input['talk_minutes'],$input['qa_minutes']]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'timer.defaults_update','entityType'=>'conference_settings','entityId'=>$conference,'oldValues'=>$before,'newValues'=>$input]+$audit);
        });return $input;
    }
    private static function overrides(string $conference,string $session):array
    {
        $row=Db::pool()->first('SELECT timer_talk_minutes,timer_qa_minutes FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1',[$session,$conference]);
        if(!$row)throw new NotFoundError('This session does not exist.');return ['talk_minutes'=>$row['timer_talk_minutes']===null?null:(int)$row['timer_talk_minutes'],'qa_minutes'=>$row['timer_qa_minutes']===null?null:(int)$row['timer_qa_minutes']];
    }
    public static function updateSession(string $actor,string $conference,string $session,array $input,array $audit=[]):void
    {
        $before=self::overrides($conference,$session);Db::tx($actor,static function(Connection $conn)use($actor,$conference,$session,$input,$before,$audit):void{
            $conn->run('UPDATE conference_sessions SET timer_talk_minutes=?,timer_qa_minutes=? WHERE id=? AND conference_id=?',[$input['talk_minutes'],$input['qa_minutes'],$session,$conference]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'timer.session_update','entityType'=>'conference_sessions','entityId'=>$session,'oldValues'=>$before,'newValues'=>$input]+$audit);
        });
    }
    public static function data(string $conference,string $session):array
    {
        $detail=ScheduleService::getSessionDetail($conference,$session);if(!$detail)throw new NotFoundError('This session does not exist.');
        $conf=Db::pool()->first('SELECT id,name FROM conferences WHERE id=? LIMIT 1',[$conference]);if(!$conf)throw new NotFoundError('This session does not exist.');
        $overrides=self::overrides($conference,$session);$defaults=self::defaults($conference);$talks=[];
        foreach($detail['presentations'] as $p){$row=Db::pool()->first('SELECT status FROM presentations WHERE id=?',[$p['id']]);$authors=$p['authors'];$talks[]=['id'=>$p['id'],'title'=>$p['title'],'speaker'=>$authors&&count($authors)?implode(', ',$authors):($p['speaker_name']??''),'status'=>$row['status']??'scheduled','presentation_order'=>$p['presentation_order']];}
        return ['conference'=>$conf,'session'=>['id'=>$detail['id'],'title'=>$detail['title'],'starts_at'=>$detail['starts_at'],'ends_at'=>$detail['ends_at'],'room_name'=>$detail['room']['name']??null],
            'timing'=>['talk_minutes'=>$overrides['talk_minutes']??$defaults['talk_minutes'],'qa_minutes'=>$overrides['qa_minutes']??$defaults['qa_minutes']],
            'overrides'=>$overrides,'defaults'=>$defaults,'talks'=>$talks];
    }
}
