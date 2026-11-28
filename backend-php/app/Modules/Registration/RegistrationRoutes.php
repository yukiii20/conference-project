<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class RegistrationRoutes
{
    public static function router(): Router
    {
        $router=new Router();
        $router->get('/:id/my-registration',Guards::auth(),static function(Req $req){
            $paid=Fees::AMOUNT_PAID_SQL;
            $registration=Db::query("SELECT r.id,r.registration_number,r.status,r.amount_due,$paid AS amount_paid,r.currency,r.registered_at,
                    c.name AS category_name,r.receipt_path IS NOT NULL AS has_receipt,r.receipt_original_name,r.receipt_mime_type,r.receipt_amount,
                    r.receipt_paid_on,r.receipt_reference,r.receipt_uploaded_at,r.rejection_reason,r.rejected_at
                FROM registrations r JOIN registration_categories c ON c.id=r.category_id
                WHERE r.conference_id=? AND r.user_id=? AND r.status<>'cancelled' ORDER BY r.registered_at DESC LIMIT 1",
                [$req->params['id'],$req->user->id])[0]??null;
            if($registration)$registration['has_receipt']=(bool)$registration['has_receipt'];
            return Res::json(['registration'=>$registration]);
        });
        return $router;
    }
}
