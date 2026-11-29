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
        return $r;
    }
}
