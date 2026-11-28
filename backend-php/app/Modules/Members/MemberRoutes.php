<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthValidation;
use App\Modules\Invitations\ManageInvitationService;
use App\Support\Audit;
use App\Validation\Z;

final class MemberRoutes
{
    private const ASSIGNABLE = ['author', 'reviewer', 'session_chair', 'staff', 'manager'];

    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('members.manage');
        $query = Z::object([
            'q' => Z::string()->trim()->max(200)->optional(),
            'role' => Z::enum([...self::ASSIGNABLE, 'convenor', 'attendee'])->optional(),
        ]);
        $role = Z::object(['role_code' => Z::enum(self::ASSIGNABLE)]);
        $load = Z::object(['max_review_load' => Z::number()->int()->positive()->nullable()]);
        $tracks = Z::object(['track_ids' => Z::array(Z::string()->uuid())]);
        $invite = Z::object([
            'full_name' => AuthValidation::name(), 'email' => AuthValidation::email(),
            'phone' => AuthValidation::phone(), 'role_code' => Z::enum(self::ASSIGNABLE),
        ]);

        $router->get('/:id/members', $permission, Validate::query($query), static fn (Req $req) => Res::json([
            'members' => MemberService::list($req->params['id'], $req->query),
        ]));
        $router->post('/:id/members/invite', $permission, RateLimit::emailTrigger(), Validate::body($invite),
            static fn (Req $req) => Res::json(ManageInvitationService::create(
                $req->user->id, $req->params['id'], $req->bodyArray(), Audit::context($req),
            ), 201));
        $router->get('/:id/members/invitations', $permission, static fn (Req $req) => Res::json([
            'invitations' => ManageInvitationService::list($req->params['id']),
        ]));
        $router->post('/:id/members/invitations/:invitationId/resend', $permission, RateLimit::emailTrigger(),
            static fn (Req $req) => Res::json(ManageInvitationService::resend(
                $req->user->id, $req->params['id'], $req->params['invitationId'], Audit::context($req),
            )));
        $router->delete('/:id/members/invitations/:invitationId', $permission, static function (Req $req) {
            ManageInvitationService::cancel($req->user->id, $req->params['id'], $req->params['invitationId'], Audit::context($req));
            return Res::json(['message' => 'Invitation cancelled.']);
        });
        $router->patch('/:id/members/:membershipId/role', $permission, Validate::body($role), static function (Req $req) {
            MemberService::changeRole($req->user->id, $req->params['id'], $req->params['membershipId'], $req->bodyArray()['role_code']);
            return Res::json(['message' => 'Role changed.']);
        });
        $router->patch('/:id/members/:membershipId/max-review-load', $permission, Validate::body($load), static function (Req $req) {
            MemberService::setMaxReviewLoad($req->user->id, $req->params['id'], $req->params['membershipId'], $req->bodyArray()['max_review_load']);
            return Res::json(['message' => 'Saved.']);
        });
        $router->delete('/:id/members/:membershipId', $permission, static function (Req $req) {
            MemberService::remove($req->user->id, $req->params['id'], $req->params['membershipId']);
            return Res::json(['message' => 'Member removed.']);
        });
        $router->get('/:id/members/:userId/reviewer-tracks', $permission, static fn (Req $req) => Res::json([
            'track_ids' => MemberService::reviewerTracks($req->params['id'], $req->params['userId']),
        ]));
        $router->put('/:id/members/:userId/reviewer-tracks', $permission, Validate::body($tracks), static function (Req $req) {
            MemberService::setReviewerTracks($req->user->id, $req->params['id'], $req->params['userId'], $req->bodyArray()['track_ids']);
            return Res::json(['message' => 'Saved.']);
        });
        return $router;
    }
}
