<?php

declare(strict_types=1);

namespace App\Modules\Agenda;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;

final class AgendaRoutes
{
    public static function router():Router
    {
        $r=new Router();$auth=Guards::auth();
        $r->get('/me/agenda-conferences',$auth,static function(Req $q){$rows=AgendaService::listConferences($q->user->id);return Res::json(['conferences'=>\App\Auth\SessionScope::keepBoundConferenceRows($rows,static fn($c)=>$c['id'])]);});
        $r->get('/conferences/:id/my-agenda',$auth,static fn(Req $q)=>Res::json(AgendaService::getMine($q->params['id'],$q->user->id)));
        $r->get('/conferences/:id/my-agenda.ics',$auth,static fn(Req $q)=>Res::send(AgendaService::myIcs($q->params['id'],$q->user->id),200,['Content-Type'=>'text/calendar; charset=utf-8','Content-Disposition'=>'attachment; filename="my-agenda.ics"']));
        $r->put('/conferences/:id/my-agenda/:sessionId',$auth,static function(Req $q){AgendaService::star($q->params['id'],$q->user->id,$q->params['sessionId']);return Res::json(['message'=>'Added to your agenda.']);});
        $r->delete('/conferences/:id/my-agenda/:sessionId',$auth,static function(Req $q){AgendaService::unstar($q->params['id'],$q->user->id,$q->params['sessionId']);return Res::json(['message'=>'Removed from your agenda.']);});
        $r->get('/conferences/:id/my-agenda-feed',$auth,static fn(Req $q)=>Res::json(AgendaService::feedUrlFor($q->params['id'],$q->user->id)));
        $r->post('/conferences/:id/my-agenda-feed/reset',$auth,static fn(Req $q)=>Res::json(AgendaService::resetFeed($q->params['id'],$q->user->id,Audit::context($q))));
        return $r;
    }

    public static function feedRouter():Router
    {
        $r=new Router();$r->get('/calendar/:token.ics',static fn(Req $q)=>Res::send(AgendaService::feedIcs($q->params['token']),200,['Content-Type'=>'text/calendar; charset=utf-8','Cache-Control'=>'private, max-age=300']));return $r;
    }
}
