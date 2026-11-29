<?php

declare(strict_types=1);

namespace App\Modules\Badges;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class BadgeRoutes
{
    public static function router(): Router
    {
        $r = new Router();
        $permission = Guards::permission('attendance.record');
        $filter = Validate::query(Z::object([
            'category_id' => Z::string()->uuid()->optional(),
            'role' => Z::enum(['speaker','author','reviewer','staff','attendee'])->optional(),
            'checked_in_today' => Z::enum(['1'])->optional(),
            'not_printed_only' => Z::enum(['1'])->optional(),
            'ids' => Z::string()->optional(),
        ]));
        $r->get('/:id/registrations/badges', $permission, $filter,
            static fn (Req $q) => Res::json(['candidates' => BadgeService::candidates($q->params['id'], $q->query)]));
        $r->get('/:id/registrations/badges.pdf', $permission, $filter, static function (Req $q) {
            $pdf = BadgeService::sheet($q->user->id, $q->params['id'], $q->query, $q);
            return Res::send($pdf, 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="badges.pdf"']);
        });
        $r->get('/:id/registrations/:registrationId/badge.pdf', $permission, static function (Req $q) {
            $pdf = BadgeService::single($q->user->id, $q->params['id'], $q->params['registrationId'], $q);
            return Res::send($pdf, 200, ['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="badge.pdf"']);
        });
        return $r;
    }
}
