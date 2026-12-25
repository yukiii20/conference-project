<?php

declare(strict_types=1);

namespace App\Modules\Supporters;

use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Storage\PublicImage;
use App\Storage\RasterImage;
use App\Validation\Z;

final class SupporterRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('conference.manage');
        $name = Z::string()->trim()->min(2, 'Name must be at least 2 characters.')->max(200);
        $tier = Z::enum(['organizer', 'co_organizer', 'sponsor', 'partner', 'knowledge_partner', 'media']);
        $website = Z::string()->trim()
            ->refine(static fn (string $value): bool => $value === '' || preg_match('~^https?://~i', $value) === 1,
                'Website must start with http:// or https://.')
            ->transform(static fn (string $value) => $value === '' ? null : $value)->nullable()->optional();
        $create = Z::object(['name' => $name, 'tier' => $tier, 'website_url' => $website]);
        $edit = Z::object(['name' => $name->optional(), 'tier' => $tier->optional(), 'website_url' => $website]);
        $reorder = Z::object(['tier' => $tier, 'supporter_ids' => Z::array(Z::string()->uuid())->min(1)]);
        $active = Z::object(['is_active' => Z::boolean()]);
        $router->get('/:id/supporters', $permission, static fn (Req $req) => Res::json([
            'supporters' => SupporterService::list($req->params['id']),
        ]));
        $router->post('/:id/supporters', $permission, Validate::body($create), static fn (Req $req) => Res::json([
            'id' => SupporterService::create($req->user->id, $req->params['id'], $req->bodyArray()),
        ], 201));
        $router->post('/:id/supporters/reorder', $permission, Validate::body($reorder), static function (Req $req) {
            $body = $req->bodyArray();
            SupporterService::reorder($req->user->id, $req->params['id'], $body['tier'], $body['supporter_ids']);
            return Res::json(['message' => 'Supporters reordered.']);
        });
        $router->patch('/:id/supporters/:supporterId', $permission, Validate::body($edit), static function (Req $req) {
            SupporterService::update($req->user->id, $req->params['id'], $req->params['supporterId'], $req->bodyArray());
            return Res::json(['message' => 'Supporter updated.']);
        });
        $router->patch('/:id/supporters/:supporterId/active', $permission, Validate::body($active), static function (Req $req) {
            SupporterService::setActive($req->user->id, $req->params['id'], $req->params['supporterId'], $req->bodyArray()['is_active']);
            return Res::json(['message' => 'Supporter updated.']);
        });
        $router->delete('/:id/supporters/:supporterId', $permission, static function (Req $req) {
            PublicImage::delete(SupporterService::remove($req->user->id, $req->params['id'], $req->params['supporterId']));
            return Res::json(['message' => 'Supporter deleted.']);
        });
        $router->post('/:id/supporters/:supporterId/logo', $permission, RateLimit::upload(), static function (Req $req) {
            $key = PublicImage::replace($req->files, 'conferences/' . $req->params['id'] . '/supporters', 2 * 1024 * 1024,
                static fn (string $path) => SupporterService::setLogo($req->user->id, $req->params['id'], $req->params['supporterId'], $path), null, RasterImage::PHOTO_MAX_SIDE);
            return Res::json(['path' => $key]);
        });
        $router->delete('/:id/supporters/:supporterId/logo', $permission, static function (Req $req) {
            PublicImage::delete(SupporterService::setLogo($req->user->id, $req->params['id'], $req->params['supporterId'], null));
            return Res::json(['message' => 'Removed.']);
        });
        return $router;
    }
}
