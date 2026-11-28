<?php

declare(strict_types=1);

namespace App\Modules\PostConference;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class PostConferenceRoutes
{
    public static function router(): Router
    {
        $router=new Router();
        $router->get('/:id/post-conference-email',Guards::permission('communication.bulk_email'),static fn(Req $req)=>Res::json(PostConferenceService::state($req->params['id'])));
        return $router;
    }
}
