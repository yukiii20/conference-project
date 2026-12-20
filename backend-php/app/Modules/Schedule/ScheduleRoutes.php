<?php

declare(strict_types=1);

namespace App\Modules\Schedule;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\DateInput;
use App\Validation\Payload;
use App\Validation\Z;

final class ScheduleRoutes
{
    public static function router(): Router
    {
        $router=new Router();$permission=Guards::permission('schedule.manage');
        $optionalText=static fn(int $max,string $label)=>Z::string()->trim()->max($max,"$label must be $max characters or fewer.")->nullable()->optional()->transform(static fn($v)=>!is_string($v)||$v===''?null:$v);
        $capacity=Z::preprocess(static function($v){if($v===''||$v===null)return null;if(is_string($v)&&is_numeric($v))return (float)$v;return $v;},
            Z::any()->nullable()->optional()->refine(static fn($v)=>$v===null||(is_numeric($v)&&(float)$v>0&&floor((float)$v)===(float)$v),'Capacity must be a positive whole number.'));
        $room=Z::object(['name'=>Z::string()->trim()->min(1,'Room name is required.')->max(150),
            'room_number'=>$optionalText(40,'Room number'),'building'=>$optionalText(150,'Building'),'floor'=>$optionalText(40,'Floor'),
            'capacity'=>$capacity,'equipment'=>Z::array(Z::enum(['projector','microphone','video_conference','whiteboard','recording']))->max(5)->default([]),
            'description'=>$optionalText(500,'Description')]);
        $status=Z::object(['status'=>Z::enum(['active','inactive'])]);
        $chair=Z::object(['user_id'=>Z::string()->uuid('Choose a person.'),'chair_role'=>Z::enum(['chair','co_chair'])->default('chair')]);
        $speakerPresentation=Z::object(['speaker_id'=>Z::string()->uuid('Choose a speaker.'),'title'=>Z::string()->trim()->min(1,'Title is required.')->max(300),
            'duration_minutes'=>Z::coerceNumber()->int()->min(1)->max(240)->default(15)]);
        $paperPresentation=Z::object(['submission_id'=>Z::string()->uuid('Choose a paper.'),'duration_minutes'=>Z::coerceNumber()->int()->min(1)->max(240)->default(15)]);
        $reorder=Z::object(['presentation_ids'=>Z::array(Z::string()->uuid())->min(1)]);
        $mark=Z::object(['status'=>Z::enum(['presented','absent'])]);
        $slot=Z::object(['label'=>Z::string()->trim()->min(1,'Label is required.')->max(100),
            'starts_at'=>Z::string()->trim()->min(1,'Enter a valid start time.'),'ends_at'=>Z::string()->trim()->min(1,'Enter a valid end time.')]);
        $copyDay=Z::object(['from_date'=>Z::string()->trim()->regex('/^\d{4}-\d{2}-\d{2}$/','Choose a date to copy from.'),
            'to_date'=>Z::string()->trim()->regex('/^\d{4}-\d{2}-\d{2}$/','Choose a date to copy to.')]);
        $optionalSessionText=static fn(int $max,string $label)=>Z::string()->trim()->max($max,"$label must be $max characters or fewer.")->nullable()->optional()->transform(static fn($v)=>!is_string($v)||$v===''?null:$v);
        $session=Z::object(['title'=>Z::string()->trim()->min(3,'Title must be at least 3 characters.')->max(300),
            'session_type'=>Z::enum(['paper','keynote','panel','workshop','poster','opening','closing','break']),
            'track_id'=>Z::string()->uuid()->nullable(),'room_id'=>Z::string()->uuid('Choose a room.'),
            'slot_id'=>Z::string()->uuid()->nullable()->optional(),'description'=>$optionalSessionText(2000,'Description'),
            'starts_at'=>Z::string()->trim()->refine(static fn($v)=>DateInput::parse($v)!==null,'Enter a valid start time.'),
            'ends_at'=>Z::string()->trim()->refine(static fn($v)=>DateInput::parse($v)!==null,'Enter a valid end time.'),
            'status'=>Z::enum(['draft','published','cancelled']),'delivery_mode'=>Z::enum(['in_person','online','hybrid'])->default('in_person'),
            'online_url'=>Z::string()->trim()->max(1000,'The link must be 1000 characters or fewer.')->nullable()
                ->transform(static fn($v)=>$v===''?null:$v)->refine(static fn($v)=>$v===null||(is_string($v)&&preg_match('/^https:\/\/\S+$/i',$v)===1),'The link must start with https://')->optional(),
            'online_instructions'=>$optionalSessionText(1000,'Joining instructions')])->superRefine(static function(array $v,Payload $ctx):void{
                $start=DateInput::parse($v['starts_at']);$end=DateInput::parse($v['ends_at']);
                if($start!==null&&$end!==null&&$end<=$start)$ctx->addIssue(['code'=>'custom','path'=>['ends_at'],'message'=>'End time must be after the start time.']);
                if($v['delivery_mode']!=='in_person'&&!$v['online_url'])$ctx->addIssue(['code'=>'custom','path'=>['online_url'],'message'=>'Add the online meeting link for an online or hybrid session.']);
            });
        $router->get('/:id/rooms',$permission,static fn(Req $r)=>Res::json(['rooms'=>ScheduleService::listRooms($r->params['id'])]));
        $router->post('/:id/rooms',$permission,Validate::body($room),static fn(Req $r)=>Res::json(ScheduleService::createRoom($r->user->id,$r->params['id'],$r->bodyArray()),201));
        $router->patch('/:id/rooms/:roomId',$permission,Validate::body($room),static function(Req $r){ScheduleService::updateRoom($r->user->id,$r->params['id'],$r->params['roomId'],$r->bodyArray());return Res::json(['message'=>'Room updated.']);});
        $router->patch('/:id/rooms/:roomId/status',$permission,Validate::body($status),static function(Req $r){ScheduleService::setRoomStatus($r->user->id,$r->params['id'],$r->params['roomId'],$r->bodyArray()['status']);return Res::json(['message'=>'Room updated.']);});
        $router->get('/:id/schedule-slots',$permission,static fn(Req $r)=>Res::json(['slots'=>ScheduleService::listSlots($r->params['id'])]));
        $router->post('/:id/schedule-slots',$permission,Validate::body($slot),static fn(Req $r)=>Res::json(ScheduleService::createSlot($r->user->id,$r->params['id'],$r->bodyArray()),201));
        $router->patch('/:id/schedule-slots/:slotId',$permission,Validate::body($slot),static function(Req $r){ScheduleService::updateSlot($r->user->id,$r->params['id'],$r->params['slotId'],$r->bodyArray());return Res::json(['message'=>'Slot updated.']);});
        $router->delete('/:id/schedule-slots/:slotId',$permission,static function(Req $r){ScheduleService::deleteSlot($r->user->id,$r->params['id'],$r->params['slotId']);return Res::json(['message'=>'Slot deleted.']);});
        $router->post('/:id/schedule-slots/copy-day',$permission,Validate::body($copyDay),static fn(Req $r)=>Res::json(ScheduleService::copyDay($r->user->id,$r->params['id'],$r->bodyArray())));
        $auth=Guards::auth();
        $router->get('/:id/sessions/public',static fn(Req $r)=>Res::json(['schedule'=>ScheduleService::getPublicSchedule($r->params['id'])],200,['Cache-Control'=>'public, max-age=60, stale-while-revalidate=300']));
        $router->get('/:id/sessions/public/:sessionId/ics',static fn(Req $r)=>Res::send(\App\Modules\Agenda\AgendaService::sessionIcs($r->params['id'],$r->params['sessionId']),200,['Content-Type'=>'text/calendar; charset=utf-8','Content-Disposition'=>'attachment; filename="session.ics"']));
        $router->get('/:id/sessions/public/programme.pdf',static function(Req $r){$pdf=ProgrammePdf::generate($r->params['id']);return Res::stream(static function()use($pdf){echo $pdf;},200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="programme.pdf"']);});
        $router->get('/:id/sessions',$permission,static fn(Req $r)=>Res::json(['sessions'=>ScheduleService::listSessions($r->params['id'])]));
        $router->get('/:id/sessions/detailed',$permission,static fn(Req $r)=>Res::json(['sessions'=>ScheduleService::getConvenorSchedule($r->params['id'])]));
        $router->get('/:id/sessions/warnings',$permission,static fn(Req $r)=>Res::json(ScheduleService::scheduleWarnings($r->params['id'])));
        $router->get('/:id/sessions/schedulable-submissions',$permission,static function(Req $r){$track=$r->query['track']??null;return Res::json(['submissions'=>ScheduleService::listSchedulable($r->params['id'],is_string($track)?$track:null)]);});
        $router->get('/:id/sessions/chair-candidates',$permission,static fn(Req $r)=>Res::json(['candidates'=>ScheduleService::listChairCandidates($r->params['id'])]));
        $router->post('/:id/sessions',$permission,Validate::body($session),static fn(Req $r)=>Res::json(ScheduleService::createSession($r->user->id,$r->params['id'],$r->bodyArray()),201));
        $router->patch('/:id/sessions/:sessionId',$permission,Validate::body($session),static function(Req $r){ScheduleService::updateSession($r->user->id,$r->params['id'],$r->params['sessionId'],$r->bodyArray());return Res::json(['message'=>'Session updated.']);});
        $router->delete('/:id/sessions/:sessionId',$permission,static function(Req $r){ScheduleService::deleteSession($r->user->id,$r->params['id'],$r->params['sessionId']);return Res::json(['message'=>'Session deleted.']);});
        $router->post('/:id/sessions/:sessionId/chairs',$permission,Validate::body($chair),static function(Req $r){ScheduleService::assignSessionChair($r->user->id,$r->params['id'],$r->params['sessionId'],$r->bodyArray());return Res::json(['message'=>'Chair assigned.'],201);});
        $router->delete('/:id/sessions/:sessionId/chairs/:userId',$permission,static function(Req $r){ScheduleService::removeSessionChair($r->user->id,$r->params['id'],$r->params['sessionId'],$r->params['userId']);return Res::json(['message'=>'Chair removed.']);});
        $router->post('/:id/sessions/:sessionId/presentations/speakers',$permission,Validate::body($speakerPresentation),static fn(Req $r)=>Res::json(ScheduleService::addSpeakerPresentation($r->user->id,$r->params['id'],$r->params['sessionId'],$r->bodyArray()),201));
        $router->post('/:id/sessions/:sessionId/presentations/papers',$permission,Validate::body($paperPresentation),static fn(Req $r)=>Res::json(ScheduleService::addPaperPresentation($r->user->id,$r->params['id'],$r->params['sessionId'],$r->bodyArray()),201));
        $router->post('/:id/sessions/:sessionId/presentations/reorder',$permission,Validate::body($reorder),static function(Req $r){ScheduleService::reorderPresentations($r->user->id,$r->params['id'],$r->params['sessionId'],$r->bodyArray()['presentation_ids']);return Res::json(['message'=>'Reordered.']);});
        $router->delete('/:id/sessions/:sessionId/presentations/:presentationId',$permission,static function(Req $r){ScheduleService::removePresentation($r->user->id,$r->params['id'],$r->params['sessionId'],$r->params['presentationId']);return Res::json(['message'=>'Removed from the programme.']);});
        $router->patch('/:id/sessions/:sessionId/presentations/:presentationId/mark',$auth,Validate::body($mark),static function(Req $r){ScheduleService::assertCanManageAttendance($r->user->id,$r->params['id'],$r->params['sessionId']);ScheduleService::markPresentation($r->user->id,$r->params['id'],$r->params['sessionId'],$r->params['presentationId'],$r->bodyArray()['status']);return Res::json(['message'=>'Updated.']);});
        $router->get('/:id/sessions/:sessionId/chair-view',$auth,static function(Req $r){ScheduleService::assertCanManageAttendance($r->user->id,$r->params['id'],$r->params['sessionId']);$session=ScheduleService::getSessionDetail($r->params['id'],$r->params['sessionId']);if(!$session)throw new \App\Core\NotFoundError('This session does not exist.');return Res::json(['session'=>$session]);});
        $router->get('/:id/sessions/:sessionId',$permission,static function(Req $r){$session=ScheduleService::getSessionDetail($r->params['id'],$r->params['sessionId']);if(!$session)throw new \App\Core\NotFoundError('This session does not exist.');return Res::json(['session'=>$session]);});
        $router->get('/:id/my-presentations',$auth,static fn(Req $r)=>Res::json(['presentations'=>ScheduleService::getMyPresentations($r->params['id'],$r->user->id)]));
        return $router;
    }
}
