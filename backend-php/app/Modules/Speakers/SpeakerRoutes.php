<?php

declare(strict_types=1);

namespace App\Modules\Speakers;

use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Storage\PublicImage;
use App\Validation\Z;

final class SpeakerRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('conference.manage');
        $types = Z::enum(['keynote', 'invited', 'panelist', 'guest']);
        $text = static fn (int $max) => Z::string()->trim()->max($max)
            ->transform(static fn (string $value) => $value === '' ? null : $value)->nullable()->optional();
        $textFields = ['designation' => $text(200), 'affiliation' => $text(300), 'bio' => $text(5000), 'research_topics' => $text(500)];
        $create = Z::object([
            'full_name' => Z::string()->trim()->min(2, 'Name must be at least 2 characters.')->max(200, 'Name must be 200 characters or fewer.'),
            ...$textFields, 'speaker_type' => $types->default('invited'), 'is_public' => Z::boolean()->default(true),
        ]);
        $update = Z::object([
            'full_name' => Z::string()->trim()->min(2)->max(200)->optional(), ...$textFields,
            'speaker_type' => $types->optional(), 'is_public' => Z::boolean()->optional(),
        ]);
        $reorder = Z::object(['speaker_ids' => Z::array(Z::string()->uuid())->min(1)]);
        $router->get('/:id/speakers', $permission, static fn (Req $req) => Res::json([
            'speakers' => SpeakerService::list($req->params['id']),
        ]));
        $router->post('/:id/speakers', $permission, Validate::body($create), static fn (Req $req) => Res::json([
            'id' => SpeakerService::create($req->user->id, $req->params['id'], $req->bodyArray()),
        ], 201));
        $router->post('/:id/speakers/reorder', $permission, Validate::body($reorder), static function (Req $req) {
            SpeakerService::reorder($req->user->id, $req->params['id'], $req->bodyArray()['speaker_ids']);
            return Res::json(['message' => 'Speakers reordered.']);
        });
        $router->patch('/:id/speakers/:speakerId', $permission, Validate::body($update), static function (Req $req) {
            SpeakerService::update($req->user->id, $req->params['id'], $req->params['speakerId'], $req->bodyArray());
            return Res::json(['message' => 'Speaker updated.']);
        });
        $router->delete('/:id/speakers/:speakerId', $permission, static function (Req $req) {
            PublicImage::delete(SpeakerService::remove($req->user->id, $req->params['id'], $req->params['speakerId']));
            return Res::json(['message' => 'Speaker deleted.']);
        });
        $router->post('/:id/speakers/:speakerId/photo', $permission, RateLimit::upload(), static function (Req $req) {
            $path = PublicImage::replace($req->files, 'conferences/' . $req->params['id'] . '/speakers', 2 * 1024 * 1024,
                static fn (string $key) => SpeakerService::setPhoto($req->user->id, $req->params['id'], $req->params['speakerId'], $key), 400);
            return Res::json(['path' => $path]);
        });
        $router->delete('/:id/speakers/:speakerId/photo', $permission, static function (Req $req) {
            PublicImage::delete(SpeakerService::setPhoto($req->user->id, $req->params['id'], $req->params['speakerId'], null));
            return Res::json(['message' => 'Removed.']);
        });
        return $router;
    }
}
