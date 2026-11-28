<?php

declare(strict_types=1);

namespace App\Modules\Tracks;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class TrackRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('conference.manage');
        $name = Z::string()->trim()->min(2, 'Name must be at least 2 characters.')->max(200);
        $optionalText = static fn (int $max, string $label) => Z::string()->trim()
            ->max($max, "$label must be $max characters or fewer.")->nullable()->optional()
            ->transform(static fn ($value) => !is_string($value) || $value === '' ? null : $value);
        $text = ['code' => $optionalText(20, 'Code'), 'description' => $optionalText(2000, 'Description')];
        $create = Z::object(['name' => $name] + $text);
        $update = Z::object(['name' => $name->optional()] + $text);
        $reorder = Z::object(['track_ids' => Z::array(Z::string()->uuid())->min(1)]);
        $active = Z::object(['is_active' => Z::boolean()]);

        $router->get('/:id/tracks', $permission, static fn (Req $req) => Res::json([
            'tracks' => TrackService::list($req->params['id']),
        ]));
        $router->post('/:id/tracks', $permission, Validate::body($create), static fn (Req $req) => Res::json([
            'id' => TrackService::create($req->user->id, $req->params['id'], $req->bodyArray()),
        ], 201));
        $router->post('/:id/tracks/reorder', $permission, Validate::body($reorder), static function (Req $req) {
            TrackService::reorder($req->user->id, $req->params['id'], $req->bodyArray()['track_ids']);
            return Res::json(['message' => 'Tracks reordered.']);
        });
        $router->patch('/:id/tracks/:trackId', $permission, Validate::body($update), static function (Req $req) {
            TrackService::update($req->user->id, $req->params['id'], $req->params['trackId'], $req->bodyArray());
            return Res::json(['message' => 'Track updated.']);
        });
        $router->patch('/:id/tracks/:trackId/deactivate', $permission, Validate::body($active), static function (Req $req) {
            TrackService::setActive($req->user->id, $req->params['id'], $req->params['trackId'], $req->bodyArray()['is_active']);
            return Res::json(['message' => 'Track updated.']);
        });
        return $router;
    }
}
