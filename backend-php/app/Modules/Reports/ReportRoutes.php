<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\BadRequestError;
use App\Core\ForbiddenError;
use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;

final class ReportRoutes
{
    private const KINDS = ['submissions','reviews','members','committees','registrations','attendance'];

    public static function router(): Router
    {
        $r = new Router();
        $r->get('/:id/reports/:kind/csv', Guards::permission('report.view'), static function (Req $q) {
            $kind = self::kind($q->params['kind']); self::authorize($kind, $q->user->id, $q->params['id']);
            $confidential = $kind === 'reviews' && self::hasPermission($q->user->id, $q->params['id'], 'review.read_all');
            $csv = ReportService::csv($kind, $q->params['id'], $confidential);
            return Res::send($csv, 200, ['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="'.$kind.'.csv"']);
        });
        $r->get('/:id/reports/:kind/xlsx', Guards::permission('report.view'), static function (Req $q) {
            $kind = self::kind($q->params['kind']); self::authorize($kind, $q->user->id, $q->params['id']);
            $confidential = $kind === 'reviews' && self::hasPermission($q->user->id, $q->params['id'], 'review.read_all');
            $xlsx = ReportService::xlsx($kind, $q->params['id'], $confidential);
            return Res::send($xlsx, 200, ['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="'.$kind.'.xlsx"']);
        });
        return $r;
    }

    private static function kind(string $value): string
    {
        if (!in_array($value, self::KINDS, true)) throw new BadRequestError('Unknown report.');
        return $value;
    }

    private static function hasPermission(string $user, string $conference, string $permission): bool
    {
        if (AuthService::isPlatformAdmin($user)) return true;
        return isset(AuthService::getConferencePermissions($user, $conference)[$permission]);
    }

    private static function authorize(string $kind, string $user, string $conference): void
    {
        if (in_array($kind, ['registrations','attendance'], true) && !self::hasPermission($user, $conference, 'registration.read_all')) {
            throw new ForbiddenError('You do not have access to registration records for this conference.');
        }
    }
}
