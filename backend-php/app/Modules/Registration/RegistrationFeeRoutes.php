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

final class RegistrationFeeRoutes
{
    public static function router(): Router
    {
        $r = new Router();
        $iso = static fn(string $label) => Z::string(['error'=>$label.' is required.'])
            ->datetime(['offset'=>true,'message'=>$label.' must be a valid date and time.'])
            ->transform(static fn(string $value) => new \DateTimeImmutable($value));
        $fee = Z::object([
            'fee_type'=>Z::enum(['early_bird','regular','late','on_site'])->default('regular'),
            'amount'=>Z::coerceNumber(['error'=>'Amount must be a number.'])->min(0,'Amount cannot be negative.')
                ->max(9999999999,'Amount is too large.')->transform(static fn(int|float $value) => round($value,2,PHP_ROUND_HALF_UP)),
            'currency'=>Z::string()->trim()->toUpperCase()->regex('/^[A-Z]{3}$/','Currency must be a 3-letter code such as NPR or USD.'),
            'valid_from'=>$iso('Start'),
            'valid_until'=>$iso('End'),
            'is_active'=>Z::boolean()->default(true),
        ])->superRefine(static function(array $v, \App\Validation\Payload $ctx): void {
            if ($v['valid_until'] <= $v['valid_from']) $ctx->issues[]=['code'=>'custom','message'=>'The end must be after the start.','path'=>['valid_until'],'continue'=>true];
        });

        $r->get('/:id/registration-fees',Guards::permission('registration.read_all'),static fn(Req $q)=>Res::json(['fees'=>RegistrationFeeService::list($q->params['id'])]));
        $r->post('/:id/registration-categories/:categoryId/fees',Guards::permission('registration.manage'),Validate::body($fee),
            static fn(Req $q)=>Res::json(RegistrationFeeService::create($q->user->id,$q->params['id'],$q->params['categoryId'],$q->body,Audit::context($q)),201));
        $r->patch('/:id/registration-fees/:feeId',Guards::permission('registration.manage'),Validate::body($fee),static function(Req $q){
            RegistrationFeeService::update($q->user->id,$q->params['id'],$q->params['feeId'],$q->body,Audit::context($q));return Res::json(['message'=>'Price updated.']);
        });
        $r->delete('/:id/registration-fees/:feeId',Guards::permission('registration.manage'),static function(Req $q){
            $result=RegistrationFeeService::delete($q->user->id,$q->params['id'],$q->params['feeId'],Audit::context($q));
            return Res::json(['message'=>$result['deactivated']?'Price switched off (people already registered under it).':'Price deleted.','deactivated'=>$result['deactivated']]);
        });
        return $r;
    }
}
