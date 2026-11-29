<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\ConferenceEnded;
use App\Support\Audit;

final class RegistrationLifecycleRoutes
{
    public static function router(): Router
    {
        $r=new Router();
        $r->get('/:id/my-registration/qr.png', Guards::auth(), static function (Req $req) {
            return Res::send(
                RegistrationLifecycleService::ownerQr($req->params['id'], $req->user->id),
                200,
                ['Content-Type' => 'image/png', 'Cache-Control' => 'no-store'],
            );
        });
        $r->delete('/:id/my-registration',Guards::auth(),static function(Req $q,callable $next){ConferenceEnded::assertNotEnded(\App\Db\Db::pool(),$q->params['id']);return $next($q);},static function(Req $q){RegistrationLifecycleService::cancelSelf($q->params['id'],$q->user->id,Audit::context($q));return Res::json(['message'=>'Registration cancelled.']);});
        $r->patch('/:id/registrations/:registrationId/confirm',Guards::permission('registration.manage'),static function(Req $q){RegistrationLifecycleService::confirm($q->user->id,$q->params['id'],$q->params['registrationId'],Audit::context($q));return Res::json(['message'=>'Registration confirmed.']);});
        $r->delete('/:id/registrations/:registrationId',Guards::permission('registration.manage'),static function(Req $q){RegistrationLifecycleService::cancelByAdmin($q->user->id,$q->params['id'],$q->params['registrationId'],Audit::context($q));return Res::json(['message'=>'Registration cancelled.']);});
        $r->get('/:id/registrations/:registrationId/ticket-qr.png',static function(Req $q){
            $png=RegistrationLifecycleService::signedQr($q->params['id'],$q->params['registrationId'],$q->query['expires']??null,$q->query['sig']??null);
            return Res::send($png,200,['Content-Type'=>'image/png','Cache-Control'=>'private, no-store']);
        });
        return $r;
    }
}
