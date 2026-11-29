<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\ConferenceEnded;
use App\Support\Audit;
use App\Validation\Z;

final class RegistrationAttendanceRoutes
{
    public static function router(): Router
    {
        $r=new Router();
        $lookup=Z::object(['code'=>Z::string()->trim()->min(1)->max(60)->optional(),'qr_token'=>Z::string()->trim()->min(1)->optional()])
            ->superRefine(static function(array $value,\App\Validation\Payload $ctx):void{
                if((bool)($value['code']??null)===(bool)($value['qr_token']??null))$ctx->issues[]=['code'=>'custom','message'=>'Provide either a ticket code or a qr_token, not both.','path'=>[],'continue'=>true];
            });
        $r->get('/:id/registrations/search',Guards::auth(),static function(Req $q){$term=$q->query['q']??'';return Res::json(RegistrationAttendanceService::search($q->user->id,$q->params['id'],is_string($term)?trim($term):''));});
        $r->get('/:id/registrations/lookup',Guards::permission('attendance.record'),Validate::query($lookup),static function(Req $q){
            $result=isset($q->query['code'])?RegistrationAttendanceService::lookupByCode($q->user->id,$q->params['id'],$q->query['code']):RegistrationAttendanceService::lookupByQr($q->user->id,$q->params['id'],$q->query['qr_token']);
            return Res::json($result);
        });
        $checkin=Z::object(['qr_token'=>Z::string()->trim()->min(1,'Scan or enter a QR token.'),'date'=>Z::string()->trim()->regex('/^\\d{4}-\\d{2}-\\d{2}$/','Enter a valid date.')->optional()]);
        $r->post('/:id/checkin',Guards::permission('attendance.record'),static function(Req $q,callable $next){ConferenceEnded::assertNotEnded(\App\Db\Db::pool(),$q->params['id']);return $next($q);},Validate::body($checkin),static fn(Req $q)=>Res::json(RegistrationAttendanceService::checkinByQr($q->user->id,$q->params['id'],$q->body['qr_token'],$q->body['date']??null,\App\Support\Audit::context($q))));
        $r->post('/:id/checkin/:registrationId/checkout',Guards::permission('attendance.record'),static function(Req $q){RegistrationAttendanceService::checkout($q->user->id,$q->params['id'],$q->params['registrationId'],\App\Support\Audit::context($q));return Res::json(['message'=>'Checked out.']);});
        $r->get('/:id/attendance/dashboard',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(RegistrationAttendanceService::dashboard($q->params['id'])));
        $r->get('/:id/attendance/recent',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(RegistrationAttendanceService::recent($q->params['id'])));
        $r->post(
            '/:id/sessions/:sessionId/checkin',
            Guards::auth(),
            ConferenceEndedGuard::conference(),
            Validate::body(Z::object(['qr_token' => Z::string()->trim()->min(1, 'Scan or enter a QR token.')])),
            static fn (Req $req) => Res::json(RegistrationAttendanceService::sessionCheckin(
                $req->user->id, $req->params['id'], $req->params['sessionId'],
                'qr', $req->body['qr_token'], Audit::context($req),
            )),
        );
        $r->post(
            '/:id/sessions/:sessionId/checkin/manual',
            Guards::auth(),
            ConferenceEndedGuard::conference(),
            Validate::body(Z::object(['registration_id' => Z::string()->uuid()])),
            static fn (Req $req) => Res::json(RegistrationAttendanceService::sessionCheckin(
                $req->user->id, $req->params['id'], $req->params['sessionId'],
                'manual', $req->body['registration_id'], Audit::context($req),
            )),
        );
        return $r;
    }
}
