<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Core\NotFoundError;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;

final class ConferenceRoutes
{
    private const CACHE = ['Cache-Control' => 'public, max-age=60, stale-while-revalidate=300'];

    public static function router(): Router
    {
        $router = new Router();
        $router->get('/public', static fn () => Res::json(
            ['conferences' => PublicConferenceService::list()],
            200,
            self::CACHE,
        ));
        $router->get('/:slug', static function (Req $request) {
            $result = PublicConferenceService::find($request->params['slug']);
            if ($result === null) {
                throw new NotFoundError("This conference doesn't exist or hasn't been published yet.");
            }
            return Res::json($result, 200, self::CACHE);
        });
        return $router;
    }
}
