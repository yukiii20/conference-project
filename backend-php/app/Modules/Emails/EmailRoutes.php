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
        $router->get('/email-log/summary', Guards::admin(),
            static fn (Req $req) => Res::json(EmailLogService::summary()));
        $router->get('/email-log/:id/preview', Guards::admin(),
            static fn (Req $req) => Res::json(EmailLogService::preview(self::numericId($req->params['id']), null)));
        $router->post('/email-log/:id/retry', Guards::admin(), static function (Req $req) {
            EmailLogService::retry($req->user->id, self::numericId($req->params['id']), null, \App\Support\Audit::context($req));
            return Res::json(['message'=>'Email queued for another attempt.']);
        });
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
        $router->get('/:id/email-log/summary', Guards::auth(), static function (Req $req) {
            Guards::assertConferencePermission($req->user->id, $req->params['id'], 'email.read');
            return Res::json(EmailLogService::summary($req->params['id']));
        });
        $router->get('/:id/email-log/:logId/preview', Guards::auth(), static function (Req $req) {
            Guards::assertConferencePermission($req->user->id, $req->params['id'], 'email.read');
            return Res::json(EmailLogService::preview(self::numericId($req->params['logId']), $req->params['id']));
        });
        $router->post('/:id/email-log/:logId/retry', Guards::auth(), static function (Req $req) {
            $conferenceId = $req->params['id'];
            Guards::assertConferencePermission($req->user->id, $conferenceId, 'email.read');
            EmailLogService::retry($req->user->id, self::numericId($req->params['logId']), $conferenceId, \App\Support\Audit::context($req));
            return Res::json(['message'=>'Email queued for another attempt.']);
        });
        return $router;
    }

    private static function numericId(string $value): float
    {
        return is_numeric($value) ? (float)$value : NAN;
    }

    private static function validateQuery(): \Closure
    {
        return Validate::query(Z::object([
            'status' => Z::enum(['queued', 'sending', 'sent', 'delivered', 'bounced', 'failed', 'retrying', 'failed_final', 'waiting'])->optional(),
            'q' => Z::string()->max(200)->optional(),
            'template' => Z::string()->max(60)->optional(),
            'page' => Z::coerceNumber()->int()->min(1)->default(1),
        ]));
    }
}
