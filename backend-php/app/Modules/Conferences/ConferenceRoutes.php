<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Core\NotFoundError;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\SharedCache;

final class ConferenceRoutes
{
    public const CACHE = ['Cache-Control' => 'public, max-age=60, stale-while-revalidate=300'];

    public static function router(): Router
    {
        $router = new Router();
        $router->get('/public', static fn () => Res::json(
            ['conferences' => SharedCache::remember('conferences-public', PublicConferenceService::list(...))],
            200,
            self::CACHE,
        ));
        $router->get('/:slug', static function (Req $request) {
            $slug = $request->params['slug'];
            $result = SharedCache::remember('conference:' . md5($slug), static fn () => PublicConferenceService::find($slug));
            if ($result === null) {
                throw new NotFoundError("This conference doesn't exist or hasn't been published yet.");
            }
            return Res::json($result, 200, self::CACHE);
        });
        return $router;
    }
}
