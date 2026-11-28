<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class DashboardRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $router->get('/:id/dashboard', Guards::permission('conference.view_internal'), static fn (Req $req) => Res::json(DashboardService::get($req->params['id'])));
        return $router;
    }
}
