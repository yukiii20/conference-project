<?php

declare(strict_types=1);

namespace App\Modules\Invitations;

use App\Auth\Session;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Validation\Z;

/** Public invitation routes from server/src/modules/invitations/routes.ts. */
final class InvitationRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $acceptSchema = Z::object([
            'password' => Z::string()->min(1)->max(200)->optional(),
        ]);

        $router->get('/:token', RateLimit::auth(), static function (Req $req) {
            return Res::json(['invitation' => InvitationService::getByToken((string) $req->params['token'])]);
        });

        $router->post('/:token/accept', RateLimit::auth(), Validate::body($acceptSchema), static function (Req $req) {
            $session = Session::resolve($req);
            $result = InvitationService::accept(
                (string) $req->params['token'],
                isset($req->body['password']) ? (string) $req->body['password'] : null,
                $session !== null && !$session->isAdminSession ? $session : null,
                Audit::context($req),
            );
            $userId = $result['userId'];
            $conference = $result['conference'];
            Db::tx($userId, static fn (Connection $conn) => Session::create(
                $conn,
                $userId,
                true,
                false,
                (string) $conference['id'],
                $req->header('user-agent'),
                $req->ip !== '' ? $req->ip : null,
            ));
            return Res::json([
                'user' => AuthService::getUserProfile($userId),
                'roles' => AuthService::getMyRoles($userId, (string) $conference['id']),
                'conference' => [
                    'id' => $conference['id'], 'slug' => $conference['slug'], 'name' => $conference['name'],
                    'logo_path' => $conference['logo_path'], 'primary_color' => $conference['primary_color'],
                ],
                'signed_in' => true,
            ]);
        });

        $router->post('/:token/decline', RateLimit::auth(), static function (Req $req) {
            return Res::json(InvitationService::decline((string) $req->params['token'], Audit::context($req)));
        });

        return $router;
    }
}
