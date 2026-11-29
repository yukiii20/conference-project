<?php

declare(strict_types=1);

namespace App\Modules\PostConference;

use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\BulkEmail\BulkEmailRoutes;

final class PostConferenceRoutes
{
    public static function router(): Router
    {
        $router=new Router();
        $router->get('/:id/post-conference-email',Guards::permission('communication.bulk_email'),static fn(Req $req)=>Res::json(PostConferenceService::state($req->params['id'])));
        $router->post('/:id/post-conference-email/send',Guards::permission('communication.bulk_email'),RateLimit::emailTrigger(),Validate::body(BulkEmailRoutes::saveSchema()),static fn(Req $req)=>Res::json(PostConferenceService::send($req->user->id,$req->params['id'],$req->bodyArray()),201));
        return $router;
    }
}
