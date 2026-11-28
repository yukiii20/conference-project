<?php

declare(strict_types=1);

namespace App\Modules\Suggestions;

use App\Auth\Session;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class SuggestionRoutes
{
    private static function createSchema(): \App\Validation\Schema
    {
        $optional = static function (int $max): \App\Validation\Schema {
            return Z::preprocess(static fn($v) => is_string($v) && trim($v) === '' ? null : $v,
                Z::string()->trim()->max($max)->nullable()->optional());
        };
        return Z::object([
            'name'=>$optional(120),
            'email'=>Z::preprocess(static fn($v) => is_string($v) && trim($v) === '' ? null : $v,
                Z::string()->trim()->toLowerCase()->email('Enter a valid email address.')->max(254)->nullable()->optional()),
            'category'=>Z::enum(['feature','bug','question','other'])->default('other'),
            'message'=>Z::string()->trim()->min(10,'Please write at least 10 characters.')->max(2000,'Message must be 2000 characters or fewer.'),
            'page_url'=>$optional(500),
            'website'=>Z::string()->optional(),
        ]);
    }

    private static function filters(bool $page): \App\Validation\Schema
    {
        $shape=[
            'status'=>Z::enum(['new','read','in_progress','resolved','archived'])->optional(),
            'category'=>Z::enum(['feature','bug','question','other'])->optional(),
            'q'=>Z::string()->trim()->max(200)->optional(),
        ];
        if($page)$shape['page']=Z::coerceNumber()->int()->min(1)->default(1);
        return Z::object($shape);
    }

    public static function publicRouter(): Router
    {
        $router=new Router();
        $router->post('/suggestions', RateLimit::suggestionIp(), RateLimit::suggestionDaily(), Validate::body(self::createSchema()), static function(Req $req) {
            $body=$req->bodyArray();
            if(!empty($body['website']))return Res::json(['ok'=>true]);
            $user=Session::resolve($req);
            SuggestionService::create($body,$user?->id,\App\Support\Audit::context($req));
            return Res::json(['ok'=>true]);
        });
        return $router;
    }

    public static function adminRouter(): Router
    {
        $router=new Router();$admin=Guards::admin();
        $router->get('/suggestions/export.csv',$admin,Validate::query(self::filters(false)),static function(Req $req){
            return Res::send(SuggestionService::export($req->query),200,['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="suggestions.csv"']);
        });
        $router->get('/suggestions',$admin,Validate::query(self::filters(true)),static fn(Req $req)=>Res::json(SuggestionService::list($req->query)));
        $router->get('/suggestions/:id',$admin,static fn(Req $req)=>Res::json(['suggestion'=>SuggestionService::read($req->user->id,$req->params['id'],\App\Support\Audit::context($req))]));
        $update=Z::object([
            'status'=>Z::enum(['new','read','in_progress','resolved','archived'])->optional(),
            'admin_note'=>Z::preprocess(static fn($v) => is_string($v)&&trim($v)===''?null:$v,
                Z::string()->trim()->max(2000)->nullable()->optional()),
        ])->refine(static fn($v)=>array_key_exists('status',$v)||array_key_exists('admin_note',$v),['message'=>'Nothing to update.']);
        $router->patch('/suggestions/:id',$admin,Validate::body($update),static fn(Req $req)=>Res::json(['suggestion'=>SuggestionService::update($req->user->id,$req->params['id'],$req->bodyArray(),\App\Support\Audit::context($req))]));
        $router->delete('/suggestions/:id',$admin,static function(Req $req){SuggestionService::delete($req->user->id,$req->params['id'],\App\Support\Audit::context($req));return Res::json(['message'=>'Suggestion deleted.']);});
        return $router;
    }
}
