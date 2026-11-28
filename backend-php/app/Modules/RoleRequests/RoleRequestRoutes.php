<?php

declare(strict_types=1);

namespace App\Modules\RoleRequests;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class RoleRequestRoutes
{
    public static function conferenceRouter(): Router
    {
        $router = new Router();
        $query = Z::object(['status' => Z::enum(['pending', 'approved', 'rejected', 'cancelled'])->optional()]);
        $router->get('/:id/role-requests', Guards::auth(), Validate::query($query), static fn (Req $req) => Res::json([
            'requests' => RoleRequestService::list($req->user->id, $req->params['id'], $req->query['status'] ?? null),
        ]));
        return $router;
    }

    public static function router(): Router
    {
        $router = new Router();
        $router->post('/:id/approve', Guards::auth(), static function (Req $req) {
            RoleRequestService::approve($req->user->id, $req->params['id']);
            return Res::json(['message' => 'Request approved.']);
        });
        return $router;
    }
}
