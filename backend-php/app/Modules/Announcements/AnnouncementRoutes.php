<?php

declare(strict_types=1);

namespace App\Modules\Announcements;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class AnnouncementRoutes
{
    private const AUDIENCES = ['all', 'authors', 'reviewers', 'session_chairs', 'staff', 'audience'];

    public static function router(): Router
    {
        $router = new Router();
        $router->get('/public', static function (Req $req) {
            $raw = $req->query['limit'] ?? null;
            $number = is_numeric($raw) ? (float) $raw : NAN;
            $limit = is_finite($number) && floor($number) === $number && $number > 0
                ? min((int) $number, 20) : 3;
            return Res::json(['announcements' => AnnouncementService::publicList($limit)]);
        });
        return $router;
    }

    public static function conferenceRouter(): Router
    {
        $router = new Router();
        $audiences = Z::array(Z::enum(self::AUDIENCES))->min(1, 'Choose at least one audience.');
        $create = Z::object([
            'title' => Z::string()->trim()->min(2, 'Title must be at least 2 characters.')
                ->max(200, 'Title must be 200 characters or fewer.'),
            'body' => Z::string()->trim()->min(1, 'Write the announcement.')
                ->max(10000, 'Body must be 10,000 characters or fewer.'),
            'audience' => $audiences,
            'status' => Z::enum(['draft', 'scheduled', 'published'])->default('draft'),
            'publish_at' => Z::string()->datetime()->optional(),
            'send_email' => Z::boolean()->default(false),
        ])->superRefine(static function (array $input, \App\Validation\Payload $payload): void {
            if (($input['status'] ?? null) === 'scheduled' && !isset($input['publish_at'])) {
                $payload->issues[] = ['code' => 'custom', 'message' => 'Set a publish date for a scheduled announcement.',
                    'path' => ['publish_at'], 'continue' => true];
            }
        });
        $update = Z::object([
            'title' => Z::string()->trim()->min(2)->max(200)->optional(),
            'body' => Z::string()->trim()->min(1)->max(10000)->optional(),
            'audience' => Z::array(Z::enum(self::AUDIENCES))->min(1)->optional(),
            'send_email' => Z::boolean()->optional(),
            'status' => Z::enum(['draft', 'scheduled'])->optional(),
            'publish_at' => Z::string()->datetime()->nullable()->optional(),
        ]);
        $permission = Guards::permission('announcement.manage');
        $router->get('/:id/announcements', $permission, static fn (Req $req) => Res::json([
            'announcements' => AnnouncementService::list($req->params['id']),
        ]));
        $router->post('/:id/announcements', $permission, Validate::body($create), static fn (Req $req) => Res::json(
            AnnouncementService::create($req->user->id, $req->params['id'], $req->bodyArray()), 201,
        ));
        $router->patch('/:id/announcements/:announcementId', $permission, Validate::body($update), static function (Req $req) {
            AnnouncementService::update($req->user->id, $req->params['id'], $req->params['announcementId'], $req->bodyArray());
            return Res::json(['message' => 'Announcement updated.']);
        });
        $router->post('/:id/announcements/:announcementId/publish', $permission, static function (Req $req) {
            AnnouncementService::publishNow($req->user->id, $req->params['id'], $req->params['announcementId']);
            return Res::json(['message' => 'Announcement published.']);
        });
        $router->post('/:id/announcements/:announcementId/archive', $permission, static function (Req $req) {
            AnnouncementService::archive($req->user->id, $req->params['id'], $req->params['announcementId']);
            return Res::json(['message' => 'Announcement archived.']);
        });
        $router->delete('/:id/announcements/:announcementId', $permission, static function (Req $req) {
            AnnouncementService::delete($req->user->id, $req->params['id'], $req->params['announcementId']);
            return Res::json(['message' => 'Announcement deleted.']);
        });
        return $router;
    }
}
