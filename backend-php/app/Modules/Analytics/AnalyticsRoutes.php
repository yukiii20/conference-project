<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\NotFoundError;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class AnalyticsRoutes
{
    private static function dateQuery(): object
    {
        // Real calendar days only: an impossible date (2026-13-45) used to throw inside the service (500). CR-15.
        $day=static fn(string $label)=>Z::string()->regex('/^\d{4}-\d{2}-\d{2}$/',"$label must be YYYY-MM-DD")
            ->refine(\App\Modules\Conferences\ManageValidation::isCalendarDate(...),"$label must be a real date")->optional();
        return Z::object(['from'=>$day('from'),'to'=>$day('to')]);
    }

    public static function router(): Router
    {
        $router=new Router();
        $router->get('/:id/analytics/report.pdf', Guards::permission('report.view'), Validate::query(self::dateQuery()), static function (Req $req) {
            $id = $req->params['id'];
            $name = Db::pool()->first('SELECT name FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$id])['name'] ?? null;
            if ($name === null) {
                throw new NotFoundError('This conference does not exist.');
            }
            return Res::send(AnalyticsPdf::conference($name, AnalyticsService::conference($id, $req->query)),
                200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="analytics.pdf"']);
        });
        $router->get('/:id/analytics/report.xlsx',Guards::permission('report.view'),Validate::query(self::dateQuery()),static function(Req $req){
            $bytes=AnalyticsExport::conference(AnalyticsService::conference($req->params['id'],$req->query));
            return Res::send($bytes,200,['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="analytics.xlsx"']);
        });
        $router->get('/:id/analytics',Guards::permission('report.view'),Validate::query(self::dateQuery()),static fn(Req $req)=>Res::json(AnalyticsService::conference($req->params['id'],$req->query)));
        return $router;
    }

    public static function platformRouter(): Router
    {
        $router=new Router();
        $router->get('/analytics/report.pdf', Guards::admin(), Validate::query(self::dateQuery()), static fn (Req $req) =>
            Res::send(AnalyticsPdf::platform(AnalyticsService::platform($req->query)),
                200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="platform-analytics.pdf"']));
        $router->get('/analytics/report.xlsx',Guards::admin(),Validate::query(self::dateQuery()),static function(Req $req){
            $bytes=AnalyticsExport::platform(AnalyticsService::platform($req->query));
            return Res::send($bytes,200,['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="platform-analytics.xlsx"']);
        });
        $router->get('/analytics',Guards::admin(),Validate::query(self::dateQuery()),static fn(Req $req)=>Res::json(AnalyticsService::platform($req->query)));
        return $router;
    }
}
