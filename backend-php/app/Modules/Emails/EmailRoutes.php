<?php

declare(strict_types=1);

namespace App\Modules\Emails;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class EmailRoutes
{
    public static function adminRouter(): Router
    {
        $router = new Router();
        $router->get('/email-log', Guards::admin(), self::validateQuery(),
            static fn (Req $req) => Res::json(EmailLogService::list($req->query)));
        return $router;
    }

    public static function conferenceRouter(): Router
    {
        $router = new Router();
        $router->get('/:id/email-log', Guards::auth(), self::validateQuery(),
            static function (Req $req) {
                $conferenceId = $req->params['id'];
                Guards::assertConferencePermission($req->user->id, $conferenceId, 'email.read');
                return Res::json(EmailLogService::list($req->query, $conferenceId));
            });
        return $router;
    }

    private static function validateQuery(): \Closure
    {
        return Validate::query(Z::object([
            'status' => Z::enum(['queued', 'sending', 'sent', 'delivered', 'bounced', 'failed'])->optional(),
            'page' => Z::coerceNumber()->int()->min(1)->default(1),
        ]));
    }
}
