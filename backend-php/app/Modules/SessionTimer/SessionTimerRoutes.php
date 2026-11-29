<?php

declare(strict_types=1);

namespace App\Modules\SessionTimer;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;
use App\Validation\Z;

final class SessionTimerRoutes
{
    public static function router():Router
    {
        $r=new Router();$permission=Guards::permission('schedule.manage');$auth=Guards::auth();
        $talk=Z::coerceNumber()->int('Talk time must be a whole number of minutes.')->min(1,'Talk time must be at least 1 minute.')->max(240,'Talk time must be 240 minutes or fewer.');
        $qa=Z::coerceNumber()->int('Q&A time must be a whole number of minutes.')->min(0,'Q&A time cannot be negative.')->max(120,'Q&A time must be 120 minutes or fewer.');
        $defaults=Z::object(['talk_minutes'=>$talk,'qa_minutes'=>$qa]);$overrides=Z::object(['talk_minutes'=>$talk->nullable(),'qa_minutes'=>$qa->nullable()]);
        $r->get('/:id/sessions/:sessionId/timer',$auth,static function(Req $q){\App\Modules\Schedule\ScheduleService::assertCanManageAttendance($q->user->id,$q->params['id'],$q->params['sessionId']);return Res::json(SessionTimerService::data($q->params['id'],$q->params['sessionId']));});
        $r->get('/:id/timer-defaults',$permission,static fn(Req $q)=>Res::json(SessionTimerService::defaults($q->params['id'])));
        $r->put('/:id/timer-defaults',$permission,Validate::body($defaults),static fn(Req $q)=>Res::json(SessionTimerService::updateDefaults($q->user->id,$q->params['id'],$q->bodyArray(),Audit::context($q))));
        $r->put('/:id/sessions/:sessionId/timer-settings',$permission,Validate::body($overrides),static function(Req $q){SessionTimerService::updateSession($q->user->id,$q->params['id'],$q->params['sessionId'],$q->bodyArray(),Audit::context($q));return Res::json(['message'=>'Saved.']);});
        return $r;
    }
}
