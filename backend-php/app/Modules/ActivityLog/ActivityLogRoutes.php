<?php

declare(strict_types=1);

namespace App\Modules\ActivityLog;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class ActivityLogRoutes
{
    public static function router(): Router
    {
        $router=new Router();
        $query=Z::object(['actor'=>Z::string()->trim()->uuid()->optional(),'action'=>Z::string()->trim()->max(80)->optional(),
            'from'=>Z::string()->trim()->optional(),'to'=>Z::string()->trim()->optional(),
            'page'=>Z::coerceNumber()->int()->min(1)->default(1)]);
        $router->get('/:id/activity-log',Guards::permission('audit.read'),Validate::query($query),static fn(Req $req)=>Res::json(ActivityLogService::list($req->params['id'],$req->query)));
        return $router;
    }
}
