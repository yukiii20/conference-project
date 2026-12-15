<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Http\Middleware\Validate;
use App\Core\NotFoundError;
use App\Support\ConferenceEnded;
use App\Support\Audit;
use App\Validation\Z;

final class RegistrationRoutes
{
    public static function router(): Router
    {
        $router=new Router();
        $readAll = Guards::permission('registration.read_all');
        $router->get('/:id/registrations', $readAll, static fn (Req $req) =>
            Res::json(RegistrationDirectory::list($req->params['id'], $req->query)));
        $router->get('/:id/registrations/export.csv', $readAll, static fn (Req $req) =>
            Res::send(RegistrationDirectory::export($req->params['id']), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="registrations.csv"',
            ]));
        $router->get('/:id/registration-categories/public',static function(Req $req){
            $options=RegistrationCore::publicOptions($req->params['id']);
            if($options===null)throw new NotFoundError('Conference not found.');
            return Res::json($options);
        });
        $category = Z::object([
            'code' => Z::string()->trim()->toLowerCase()->regex('/^[a-z0-9_]{2,40}$/', 'Code must be 2-40 lowercase letters, digits or underscores.'),
            'name' => Z::string()->trim()->min(1, 'Name is required.')->max(100, 'Name must be 100 characters or fewer.'),
            'description' => Z::string()->trim()->max(500, 'Description must be 500 characters or fewer.')
                ->transform(static fn (string $v) => $v === '' ? null : $v)->nullable()->optional(),
            'is_active' => Z::boolean()->default(true),
            'display_order' => Z::coerceNumber()->int()->default(0),
        ]);
        $router->get('/:id/registration-categories',Guards::auth(),static fn(Req $req)=>Res::json(RegistrationCore::listCategories($req->params['id'])));
        $router->post('/:id/registration-categories',Guards::permission('registration.manage'),Validate::body($category),static fn(Req $req)=>Res::json(RegistrationCore::createCategory($req->user->id,$req->params['id'],$req->body,Audit::context($req)),201));
        $router->patch('/:id/registration-categories/:categoryId',Guards::permission('registration.manage'),Validate::body($category),static function(Req $req){RegistrationCore::updateCategory($req->user->id,$req->params['id'],$req->params['categoryId'],$req->body,Audit::context($req));return Res::json(['message'=>'Category updated.']);});
        $manualCheckin=Z::object(['registration_id'=>Z::string()->uuid(),'date'=>Z::string()->trim()->regex('/^\d{4}-\d{2}-\d{2}$/','Enter a valid date.')->optional(),'request_id'=>Z::string()->trim()->regex('/^[A-Za-z0-9-]{8,64}$/','Invalid request id.')->optional()]);
        $router->post('/:id/checkin/manual',Guards::permission('attendance.record'),\App\Http\Middleware\ConferenceEndedGuard::conference(),Validate::body($manualCheckin),static function(Req $req){return Res::json(RegistrationCore::manualCheckin($req->user->id,$req->params['id'],$req->body['registration_id'],$req->body['date']??null,Audit::context($req),$req->body['request_id']??null));});
        $router->post('/:id/register',Guards::auth(),static function(Req $req,callable $next){ConferenceEnded::assertNotEnded(Db::pool(),$req->params['id']);return $next($req);},Validate::body(Z::object(['category_id'=>Z::string()->uuid('Choose a category.')])),static fn(Req $req)=>Res::json(RegistrationCore::register($req->params['id'],$req->user->id,$req->bodyArray()['category_id'],Audit::context($req)),201));
        $router->get('/:id/my-registration',Guards::auth(),static function(Req $req){
            $paid=Fees::AMOUNT_PAID_SQL;
            $registration=Db::query("SELECT r.id,r.registration_number,r.status,r.amount_due,$paid AS amount_paid,r.currency,r.registered_at,
                    c.name AS category_name,r.receipt_path IS NOT NULL AS has_receipt,r.receipt_original_name,r.receipt_mime_type,r.receipt_amount,
                    r.receipt_paid_on,r.receipt_reference,r.receipt_uploaded_at,r.rejection_reason,r.rejected_at
                FROM registrations r JOIN registration_categories c ON c.id=r.category_id
                WHERE r.conference_id=? AND r.user_id=? AND r.status<>'cancelled' ORDER BY r.registered_at DESC LIMIT 1",
                [$req->params['id'],$req->user->id])[0]??null;
            if($registration)$registration['has_receipt']=(int)$registration['has_receipt'];
            // Only present while the ticket is revoked, so every other answer keeps its previous shape.
            if($registration){$revoked=Db::pool()->first('SELECT ticket_revoked_reason FROM registrations WHERE id=? AND ticket_revoked_at IS NOT NULL',[$registration['id']]);if($revoked!==null){$registration['ticket_revoked']=true;$registration['ticket_revoked_reason']=$revoked['ticket_revoked_reason'];}}
            return Res::json(['registration'=>$registration]);
        });
        return $router;
    }
}
