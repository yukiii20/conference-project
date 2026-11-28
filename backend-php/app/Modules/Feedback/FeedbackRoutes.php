<?php

declare(strict_types=1);

namespace App\Modules\Feedback;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class FeedbackRoutes
{
    public static function router(): Router
    {
        return new Router();
    }

    public static function meRouter(): Router
    {
        $router=new Router();
        $router->get('/me/feedback',Guards::auth(),static fn(Req $req)=>Res::json(['surveys'=>FeedbackService::mine($req->user->id)]));
        return $router;
    }
}
