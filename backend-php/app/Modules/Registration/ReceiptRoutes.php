<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Middleware\RateLimit;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;
use App\Validation\Z;

final class ReceiptRoutes
{
    public static function router(): Router
    {
        $r=new Router();
        $instructions=Z::string()->nullable()->transform(static fn($v)=>is_string($v)?(\App\Modules\Archive\ArchiveService::plainText($v)?:null):null)
            ->pipe(Z::string()->max(5000,'Keep the payment instructions to 5,000 characters or fewer.')->nullable());
        $r->get('/:id/payment-settings',Guards::permission('registration.read_all'),static fn(Req $q)=>Res::json(ReceiptSettingsService::get($q->params['id'])));
        $r->put('/:id/payment-settings',Guards::permission('registration.manage'),Validate::body(Z::object(['payment_instructions'=>$instructions])),static function(Req $q){ReceiptSettingsService::save($q->user->id,$q->params['id'],$q->body['payment_instructions'],Audit::context($q));return Res::json(['message'=>'Payment instructions saved.']);});
        $r->post('/:id/payment-settings/qr',Guards::permission('registration.manage'),RateLimit::upload(),static function(Req $q){ReceiptSettingsService::uploadQr($q->user->id,$q->params['id'],$q->files['file']??null,Audit::context($q));return Res::json(['message'=>'Payment QR uploaded.'],201);});
        $r->delete('/:id/payment-settings/qr',Guards::permission('registration.manage'),static function(Req $q){ReceiptSettingsService::removeQr($q->user->id,$q->params['id'],Audit::context($q));return Res::json(['message'=>'Payment QR removed.']);});
        $r->get('/:id/payment-info/public',static fn(Req $q)=>Res::json(ReceiptSettingsService::publicInfo($q->params['id'])));
        $r->get('/:id/payment-info/qr',static function(Req $q){ReceiptSettingsService::publicInfo($q->params['id']);return ReceiptSettingsService::qr($q->params['id']);});
        $r->post('/:id/my-registration/receipt',Guards::auth(),static function(Req $q,callable $next){\App\Support\ConferenceEnded::assertNotEnded(\App\Db\Db::pool(),$q->params['id']);return $next($q);},RateLimit::upload(),static function(Req $q){RegistrationReceiptService::upload($q->user->id,$q->params['id'],$q->files['file']??null,$q->postFields,Audit::context($q));return Res::json(['message'=>'Receipt uploaded. The organisers will confirm your registration.'],201);});
        $r->get('/:id/my-registration/receipt',Guards::auth(),static fn(Req $q)=>RegistrationReceiptService::mine($q->params['id'],$q->user->id));
        $r->get('/:id/registrations/:registrationId/receipt',Guards::permission('registration.manage'),static fn(Req $q)=>RegistrationReceiptService::organiser($q->params['id'],$q->params['registrationId']));
        $reason=Z::string()->transform(static fn($v)=>is_string($v)?\App\Modules\Archive\ArchiveService::plainText($v):'')
            ->pipe(Z::string()->min(3,'Give a short reason the participant can act on.')->max(500,'Keep the reason to 500 characters or fewer.'));
        $r->post('/:id/registrations/:registrationId/reject',Guards::permission('registration.manage'),Validate::body(Z::object(['reason'=>$reason])),static function(Req $q){RegistrationReceiptService::reject($q->user->id,$q->params['id'],$q->params['registrationId'],$q->body['reason'],Audit::context($q));return Res::json(['message'=>'Receipt rejected. The participant was emailed the reason.']);});
        $bulk=Z::object(['registration_ids'=>Z::array(Z::string()->uuid())->min(1,'Choose at least one registration.')->max(200)]);
        $r->post('/:id/registrations/bulk-confirm',Guards::permission('registration.manage'),Validate::body($bulk),static function(Req $q){
            $confirmed=0;$failed=[];
            foreach(array_values(array_unique($q->body['registration_ids'])) as $id){
                try{RegistrationLifecycleService::confirm($q->user->id,$q->params['id'],$id,Audit::context($q));$confirmed++;}
                catch(\Throwable $error){$failed[]=['id'=>$id,'message'=>$error->getMessage()?:'Could not confirm.'];}
            }
            return Res::json(['confirmed'=>$confirmed,'failed'=>$failed]);
        });
        return $r;
    }
}
