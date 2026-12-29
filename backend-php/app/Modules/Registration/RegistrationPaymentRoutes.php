<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;
use App\Validation\Z;

final class RegistrationPaymentRoutes
{
    public static function router(): Router
    {
        $r=new Router();
        $money=Z::coerceNumber(['error'=>'Amount must be a number.'])->min(0,'Amount cannot be negative.')
            ->max(9999999999,'Amount is too large.')
            ->transform(static fn(int|float $v)=>round($v,2,PHP_ROUND_HALF_UP));
        $payment=Z::object([
            'amount'=>$money->refine(static fn(int|float $v)=>$v>0,'Amount must be more than 0.'),
            'method'=>Z::enum(['cash','bank_transfer','esewa','khalti','fonepay','other'],['error'=>'Choose how it was paid.']),
            'reference'=>Z::string()->trim()->max(200,'Reference must be 200 characters or fewer.')->transform(static fn(string $v)=>$v===''?null:$v)->nullable()->optional(),
            'paid_at'=>Z::string(['error'=>'Paid at is required.'])->datetime(['offset'=>true,'message'=>'Paid at must be a valid date and time.'])->transform(static fn(string $v)=>new \DateTimeImmutable($v))->optional(),
            // One per payment entered; a retry of the same request sends the same key and is answered, not recorded again.
            'idempotency_key'=>Z::string()->uuid('Invalid idempotency key.')->transform(static fn(string $v)=>strtolower($v))->optional(),
        ]);
        $reason=Z::object(['reason'=>Z::string()->trim()->min(3,'Give a short reason.')->max(500,'Reason must be 500 characters or fewer.')]);
        $r->get('/:id/registrations/:registrationId/payments',Guards::permission('payment.read_all'),static fn(Req $q)=>Res::json(RegistrationPaymentService::list($q->params['id'],$q->params['registrationId'])));
        $r->post('/:id/registrations/:registrationId/payments',Guards::permission('payment.manage'),Validate::body($payment),static fn(Req $q)=>Res::json(RegistrationPaymentService::record($q->user->id,$q->params['id'],$q->params['registrationId'],$q->body,Audit::context($q)),201));
        $r->post('/:id/registrations/:registrationId/payments/:paymentId/void',Guards::permission('payment.manage'),Validate::body($reason),static function(Req $q){RegistrationPaymentService::void($q->user->id,$q->params['id'],$q->params['registrationId'],$q->params['paymentId'],$q->body['reason'],Audit::context($q));return Res::json(['message'=>'Payment voided.']);});
        $r->post('/:id/registrations/:registrationId/waive',Guards::permission('registration.manage'),Validate::body($reason),static function(Req $q){RegistrationPaymentService::waive($q->user->id,$q->params['id'],$q->params['registrationId'],$q->body['reason'],Audit::context($q));return Res::json(['message'=>'Fee waived.']);});
        return $r;
    }
}
