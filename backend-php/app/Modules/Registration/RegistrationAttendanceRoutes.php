<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Live\SessionLiveSettings;
use App\Support\ConferenceEnded;
use App\Support\Audit;
use App\Validation\Z;

final class RegistrationAttendanceRoutes
{
    public static function router(): Router
    {
        $r=new Router();
        $requestId=Z::string()->trim()->regex('/^[A-Za-z0-9-]{8,64}$/','Invalid request id.')->optional();
        $reason=Z::string()->trim()->min(3,'Give a reason (at least 3 characters).')->max(500,'Keep the reason to 500 characters.');
        $lookup=Z::object(['code'=>Z::string()->trim()->min(1)->max(60)->optional(),'qr_token'=>Z::string()->trim()->min(1)->optional()])
            ->superRefine(static function(array $value,\App\Validation\Payload $ctx):void{
                if((bool)($value['code']??null)===(bool)($value['qr_token']??null))$ctx->issues[]=['code'=>'custom','message'=>'Provide either a ticket code or a qr_token, not both.','path'=>[],'continue'=>true];
            });
        $r->get('/:id/registrations/search',Guards::auth(),static function(Req $q){$term=$q->query['q']??'';return Res::json(RegistrationAttendanceService::search($q->user->id,$q->params['id'],is_string($term)?trim($term):''));});
        $r->get('/:id/registrations/lookup',Guards::permission('attendance.record'),Validate::query($lookup),static function(Req $q){
            $result=isset($q->query['code'])?RegistrationAttendanceService::lookupByCode($q->user->id,$q->params['id'],$q->query['code']):RegistrationAttendanceService::lookupByQr($q->user->id,$q->params['id'],$q->query['qr_token']);
            return Res::json($result);
        });
        $checkin=Z::object(['qr_token'=>Z::string()->trim()->min(1,'Scan or enter a QR token.'),'date'=>Z::string()->trim()->regex('/^\\d{4}-\\d{2}-\\d{2}$/','Enter a valid date.')->optional(),'request_id'=>$requestId]);
        $r->post('/:id/checkin',Guards::permission('attendance.record'),static function(Req $q,callable $next){ConferenceEnded::assertNotEnded(\App\Db\Db::pool(),$q->params['id']);return $next($q);},Validate::body($checkin),static fn(Req $q)=>Res::json(RegistrationAttendanceService::checkinByQr($q->user->id,$q->params['id'],$q->body['qr_token'],$q->body['date']??null,\App\Support\Audit::context($q),$q->body['request_id']??null)));
        $r->post('/:id/checkin/:registrationId/checkout',Guards::permission('attendance.record'),static function(Req $q){RegistrationAttendanceService::checkout($q->user->id,$q->params['id'],$q->params['registrationId'],\App\Support\Audit::context($q));return Res::json(['message'=>'Checked out.']);});
        $r->get('/:id/attendance/dashboard',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(RegistrationAttendanceService::dashboard($q->params['id'])));
        $r->get('/:id/attendance/recent',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(RegistrationAttendanceService::recent($q->params['id'])));
        $r->post(
            '/:id/sessions/:sessionId/checkin',
            Guards::auth(),
            ConferenceEndedGuard::conference(),
            Validate::body(Z::object(['qr_token' => Z::string()->trim()->min(1, 'Scan or enter a QR token.'), 'request_id' => $requestId])),
            static fn (Req $req) => Res::json(RegistrationAttendanceService::sessionCheckin(
                $req->user->id, $req->params['id'], $req->params['sessionId'],
                'qr', $req->body['qr_token'], Audit::context($req), $req->body['request_id'] ?? null,
            )),
        );
        $r->post(
            '/:id/sessions/:sessionId/checkin/manual',
            Guards::auth(),
            ConferenceEndedGuard::conference(),
            Validate::body(Z::object(['registration_id' => Z::string()->uuid(), 'request_id' => $requestId])),
            static fn (Req $req) => Res::json(RegistrationAttendanceService::sessionCheckin(
                $req->user->id, $req->params['id'], $req->params['sessionId'],
                'manual', $req->body['registration_id'], Audit::context($req), $req->body['request_id'] ?? null,
            )),
        );

        // Dashboard, list and export (2026-12-15). Read-only; exports with e-mail addresses need report.view.
        $noStore=['Cache-Control'=>'no-store'];
        $date=Z::object(['date'=>Z::string()->trim()->regex('/^\\d{4}-\\d{2}-\\d{2}$/','Enter a valid date.')->optional()]);
        $r->get('/:id/attendance/summary',Guards::permission('attendance.record'),Validate::query($date),static fn(Req $q)=>Res::json(AttendanceAdmin::summary($q->params['id'],$q->query['date']??null),200,$noStore));
        $r->get('/:id/attendance/sessions',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(['sessions'=>AttendanceAdmin::sessions($q->params['id'])],200,$noStore));
        $r->get('/:id/attendance/attendees',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(AttendanceAdmin::attendees($q->params['id'],self::listQuery($q)),200,$noStore));
        foreach(['csv','xlsx'] as $format){
            $r->get('/:id/attendance/export.'.$format,Guards::permission('report.view'),static function(Req $q)use($format){
                $file=AttendanceAdmin::export($q->params['id'],self::listQuery($q),$format);
                return Res::send($file['bytes'],200,['Content-Type'=>$file['type'],'Content-Disposition'=>'attachment; filename="'.$file['filename'].'"','Cache-Control'=>'no-store']);
            });
        }
        $r->get('/:id/sessions/:sessionId/attendance',Guards::auth(),static function(Req $q)use($noStore){
            RegistrationAttendanceService::assertCanRecordSession($q->user->id,$q->params['id'],$q->params['sessionId']);
            return Res::json(AttendanceAdmin::sessionAttendance($q->params['id'],$q->params['sessionId'],self::listQuery($q)),200,$noStore);
        });

        // Corrections: convenors and managers only, always with a reason.
        $correction=Z::object([
            'registration_id'=>Z::string()->uuid(),
            'scope'=>Z::enum(['conference','session']),
            'action'=>Z::enum(['add','remove']),
            'date'=>Z::string()->trim()->regex('/^\\d{4}-\\d{2}-\\d{2}$/','Enter a valid date.')->optional(),
            'session_id'=>Z::string()->uuid()->optional(),
            'reason'=>$reason,
        ])->superRefine(static function(array $v,\App\Validation\Payload $ctx):void{
            if($v['scope']==='session'&&empty($v['session_id']))$ctx->issues[]=['code'=>'custom','message'=>'Choose a session.','path'=>['session_id'],'continue'=>true];
            if($v['scope']==='session'&&!empty($v['date']))$ctx->issues[]=['code'=>'custom','message'=>'A session correction has no date.','path'=>['date'],'continue'=>true];
            if($v['scope']==='conference'&&!empty($v['session_id']))$ctx->issues[]=['code'=>'custom','message'=>'A conference correction has no session.','path'=>['session_id'],'continue'=>true];
        });
        $r->post('/:id/attendance/corrections',Guards::permission('registration.manage'),Validate::body($correction),static fn(Req $q)=>Res::json(AttendanceAdmin::correct($q->user->id,$q->params['id'],$q->bodyArray(),Audit::context($q))));
        $r->get('/:id/attendance/corrections',Guards::permission('attendance.record'),static fn(Req $q)=>Res::json(AttendanceAdmin::corrections($q->params['id'],self::listQuery($q)),200,$noStore));

        // Per-session attendance settings: schedule managers (convenor, manager).
        $sessionSettings=Z::object([
            'attendance_enabled'=>Z::boolean()->nullable()->optional(),
            'checkin_window_enforced'=>Z::boolean()->optional(),
            'checkin_opens_minutes_before'=>Z::number()->int()->min(0)->max(1440)->optional(),
            'checkin_closes_minutes_after'=>Z::number()->int()->min(0)->max(1440)->optional(),
            'required_for_certificate'=>Z::boolean()->optional(),
        ]);
        $r->put('/:id/sessions/:sessionId/attendance-settings',Guards::permission('schedule.manage'),Validate::body($sessionSettings),static function(Req $q){$settings=SessionLiveSettings::update($q->user->id,$q->params['id'],$q->params['sessionId'],self::present($q->bodyArray()),'session.attendance_settings',Audit::context($q));AttendanceAdmin::forgetSummary($q->params['id']);return Res::json(['settings'=>$settings]);});

        // Ticket revocation and controlled reissue.
        $manage=Guards::permission('registration.manage');
        $r->get('/:id/registrations/:registrationId/ticket',$manage,static fn(Req $q)=>Res::json(AttendanceTickets::history($q->params['id'],$q->params['registrationId']),200,$noStore));
        $r->post('/:id/registrations/:registrationId/ticket/revoke',$manage,Validate::body(Z::object(['reason'=>$reason])),static fn(Req $q)=>Res::json(AttendanceTickets::revoke($q->user->id,$q->params['id'],$q->params['registrationId'],$q->body['reason'],Audit::context($q))));
        $r->post('/:id/registrations/:registrationId/ticket/reissue',$manage,Validate::body(Z::object(['reason'=>$reason])),static fn(Req $q)=>Res::json(AttendanceTickets::reissue($q->user->id,$q->params['id'],$q->params['registrationId'],$q->body['reason'],Audit::context($q))));
        return $r;
    }

    /** Only the keys the client actually sent (an omitted key keeps its value). */
    private static function present(array $body): array
    {
        return array_filter($body, static fn ($v) => !\App\Core\Json::isUndef($v));
    }

    /** List filters from the query string; anything that is not a short string is ignored. */
    private static function listQuery(Req $q): array
    {
        $out=[];
        foreach(['q','status','category_id','date','session_id','page','page_size'] as $key){
            $value=$q->query[$key]??null;
            if(is_string($value)&&strlen($value)<=200)$out[$key]=trim($value);
        }
        if(isset($out['status'])&&!in_array($out['status'],['all','checked_in','not_checked_in'],true))unset($out['status']);
        foreach(['category_id','session_id'] as $key){
            if(isset($out[$key])&&preg_match('/^[0-9a-f-]{36}$/i',$out[$key])!==1)unset($out[$key]);
        }
        return $out;
    }
}
