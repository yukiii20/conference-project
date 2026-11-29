<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class AnalyticsRoutes
{
    private static function dateQuery(): object
    {
        return Z::object(['from'=>Z::string()->regex('/^\d{4}-\d{2}-\d{2}$/','from must be YYYY-MM-DD')->optional(),
            'to'=>Z::string()->regex('/^\d{4}-\d{2}-\d{2}$/','to must be YYYY-MM-DD')->optional()]);
    }

    public static function router(): Router
    {
        $router=new Router();
        $router->get('/:id/analytics',Guards::permission('report.view'),Validate::query(self::dateQuery()),static fn(Req $req)=>Res::json(AnalyticsService::conference($req->params['id'],$req->query)));
        return $router;
    }

    public static function platformRouter(): Router
    {
        $router=new Router();
        $router->get('/analytics',Guards::admin(),Validate::query(self::dateQuery()),static fn(Req $req)=>Res::json(AnalyticsService::platform($req->query)));
        return $router;
    }
}
