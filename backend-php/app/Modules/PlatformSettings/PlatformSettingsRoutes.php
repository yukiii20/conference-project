<?php

declare(strict_types=1);

namespace App\Modules\PlatformSettings;

use App\Core\BadRequestError;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Support\Audit;
use App\Validation\Z;

/** Public and administrator platform settings APIs. */
final class PlatformSettingsRoutes
{
    public static function publicRouter(): Router
    {
        $r = new Router();
        $r->get('/platform-settings', static fn () => Res::json(['settings'=>PlatformSettingsService::get()], 200, ['Cache-Control'=>'public, max-age=60, stale-while-revalidate=300']));
        return $r;
    }

    public static function adminRouter(): Router
    {
        $r = new Router();
        $r->get('/platform-settings', Guards::admin(), static fn () => Res::json(['settings'=>PlatformSettingsService::get()]));
        $optionalText = static fn (int $max) => Z::preprocess(static fn ($v) => is_string($v) && trim($v) === '' ? null : $v, Z::string()->trim()->max($max)->nullable());
        $schema = Z::object([
            'platform_name'=>Z::string()->trim()->min(1, 'Platform name is required.')->max(200),
            'support_email'=>Z::preprocess(static fn ($v) => is_string($v) && trim($v) === '' ? null : $v, Z::string()->trim()->email('Enter a valid email.')->max(254)->nullable()),
            'footer_text'=>$optionalText(1000), 'hero_headline'=>$optionalText(300), 'hero_subheadline'=>$optionalText(500),
            'faq_items'=>Z::array(Z::object(['q'=>Z::string()->trim()->min(1,'Question is required.')->max(300),'a'=>Z::string()->trim()->min(1,'Answer is required.')->max(2000)]))->max(30),
            'notify_admins_of_suggestions'=>Z::boolean()->optional()->default(true),
        ]);
        $r->patch('/platform-settings', Guards::superAdmin(), Validate::body($schema), static function (Req $q) {
            return Res::json(['settings'=>PlatformSettingsService::update($q->user->id, $q->bodyArray(), Audit::context($q))]);
        });
        return $r;
    }
}
