<?php

declare(strict_types=1);

namespace App\Modules\Committees;

use App\Core\JsString;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class CommitteeRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('committee.manage');
        $types = Z::enum(['organizing', 'program', 'technical', 'review', 'registration', 'advisory', 'other']);
        $roles = Z::enum(['chair', 'co_chair', 'secretary', 'member']);
        $text = static fn (int $max) => Z::string()->trim()->max($max)
            ->transform(static fn (string $value) => $value === '' ? null : $value)->nullable()->optional();
        $create = Z::object([
            'name' => Z::string()->trim()->min(2, 'Name must be at least 2 characters.')->max(200, 'Name must be 200 characters or fewer.'),
            'committee_type' => $types->default('other'),
            'description' => $text(5000),
            'is_public' => Z::boolean()->default(true),
        ]);
        $update = Z::object([
            'name' => Z::string()->trim()->min(2)->max(200)->optional(),
            'committee_type' => $types->optional(),
            'description' => $text(5000),
            'is_public' => Z::boolean()->optional(),
        ]);
        $country = Z::string()->trim()->length(2)->toUpperCase()->nullable()->optional();
        $seat = Z::object([
            'user_id' => Z::string()->uuid()->nullable()->optional(),
            'display_name' => Z::string()->trim()->min(1)->max(200)->nullable()->optional(),
            'affiliation' => $text(300),
            'country' => $country,
            'member_role' => $roles->default('member'),
        ])->refine(static fn (array $value): bool => isset($value['user_id']) || isset($value['display_name']),
            ['message' => 'Pick an existing user or type a name.', 'path' => ['display_name']]);
        $editSeat = Z::object([
            'display_name' => Z::string()->trim()->min(1)->max(200)->optional(),
            'affiliation' => $text(300),
            'country' => $country,
            'member_role' => $roles->optional(),
        ]);
        $committeeOrder = Z::object(['committee_ids' => Z::array(Z::string()->uuid())->min(1)]);
        $memberOrder = Z::object(['member_ids' => Z::array(Z::string()->uuid())->min(1)]);

        $router->get('/:id/committees/user-lookup', $permission, static function (Req $req) {
            $value = $req->query['email'] ?? null;
            $email = is_string($value) ? JsString::lower(JsString::trim($value)) : '';
            return Res::json(['user' => $email === '' ? null : CommitteeService::lookup($email)]);
        });
        $router->get('/:id/committees', $permission, static fn (Req $req) => Res::json([
            'committees' => CommitteeService::list($req->params['id']),
        ]));
        $router->post('/:id/committees', $permission, Validate::body($create), static fn (Req $req) => Res::json([
            'id' => CommitteeService::create($req->user->id, $req->params['id'], $req->bodyArray()),
        ], 201));
        $router->post('/:id/committees/reorder', $permission, Validate::body($committeeOrder), static function (Req $req) {
            CommitteeService::reorder($req->user->id, $req->params['id'], null, $req->bodyArray()['committee_ids']);
            return Res::json(['message' => 'Committees reordered.']);
        });
        $router->patch('/:id/committees/:committeeId', $permission, Validate::body($update), static function (Req $req) {
            CommitteeService::update($req->user->id, $req->params['id'], $req->params['committeeId'], null, $req->bodyArray());
            return Res::json(['message' => 'Committee updated.']);
        });
        $router->delete('/:id/committees/:committeeId', $permission, static function (Req $req) {
            CommitteeService::remove($req->user->id, $req->params['id'], $req->params['committeeId'], null);
            return Res::json(['message' => 'Committee deleted.']);
        });
        $router->post('/:id/committees/:committeeId/members', $permission, Validate::body($seat), static fn (Req $req) => Res::json([
            'id' => CommitteeService::addMember($req->user->id, $req->params['id'], $req->params['committeeId'], $req->bodyArray()),
        ], 201));
        $router->post('/:id/committees/:committeeId/members/reorder', $permission, Validate::body($memberOrder), static function (Req $req) {
            CommitteeService::reorder($req->user->id, $req->params['id'], $req->params['committeeId'], $req->bodyArray()['member_ids']);
            return Res::json(['message' => 'Members reordered.']);
        });
        $router->patch('/:id/committees/:committeeId/members/:memberId', $permission, Validate::body($editSeat), static function (Req $req) {
            CommitteeService::update($req->user->id, $req->params['id'], $req->params['committeeId'], $req->params['memberId'], $req->bodyArray());
            return Res::json(['message' => 'Member updated.']);
        });
        $router->delete('/:id/committees/:committeeId/members/:memberId', $permission, static function (Req $req) {
            CommitteeService::remove($req->user->id, $req->params['id'], $req->params['committeeId'], $req->params['memberId']);
            return Res::json(['message' => 'Member removed.']);
        });
        return $router;
    }
}
