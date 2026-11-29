<?php

declare(strict_types=1);

namespace App\Modules\AbstractBook;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;
use App\Validation\Z;

final class AbstractBookRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $manage = Guards::permission('schedule.manage');
        $generate = Z::object([
            'only_accepted' => Z::boolean()->default(true),
            'order' => Z::enum(['track', 'session', 'title'])->default('track'),
        ]);
        $router->get('/:id/abstract-book', $manage, static fn (Req $req) =>
            Res::json(AbstractBookService::status($req->params['id'])));
        $router->post('/:id/abstract-book/generate', $manage, Validate::body($generate), static fn (Req $req) =>
            Res::json(['book' => AbstractBookService::generate($req->user->id, $req->params['id'], $req->body, Audit::context($req))]));
        $router->patch('/:id/abstract-book/publish', $manage, Validate::body(Z::object(['is_published' => Z::boolean()])),
            static function (Req $req) {
                $published = $req->body['is_published'];
                AbstractBookService::publish($req->user->id, $req->params['id'], $published, Audit::context($req));
                return Res::json(['message' => $published ? 'Published on the conference page.' : 'Removed from the conference page.']);
            });
        $router->get('/:id/abstract-book/download', $manage, static fn (Req $req) =>
            AbstractBookService::download($req->params['id'], false));
        $router->get('/:id/abstract-book/public', static fn (Req $req) => Res::json(AbstractBookService::publicInfo($req->params['id'])));
        $router->get('/:id/abstract-book/public.pdf', static fn (Req $req) => AbstractBookService::download($req->params['id'], true));
        return $router;
    }
}
