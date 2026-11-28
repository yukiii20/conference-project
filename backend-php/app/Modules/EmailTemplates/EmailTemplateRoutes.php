<?php

declare(strict_types=1);

namespace App\Modules\EmailTemplates;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class EmailTemplateRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $permission = Guards::permission('conference.manage');
        $save = Z::object([
            'subject'=>Z::string()->trim()->min(3, 'Subject must be at least 3 characters.')->max(300, 'Subject must be 300 characters or fewer.'),
            'body_html'=>Z::string()->trim()->min(1, 'Write the email body.')->max(20000, 'Body must be 20,000 characters or fewer.'),
        ]);
        $router->get('/:id/email-templates', $permission, static fn (Req $req) => Res::json(['templates'=>EmailTemplateService::list($req->params['id'])]));
        $router->get('/:id/email-templates/:templateKey/preview', $permission, static fn (Req $req) => Res::json(EmailTemplateService::preview($req->params['id'], $req->params['templateKey'])));
        $router->post('/:id/email-templates/:templateKey', $permission, Validate::body($save), static function (Req $req) {
            EmailTemplateService::save($req->user->id, $req->params['id'], $req->params['templateKey'], $req->bodyArray());
            return Res::json(['message'=>'Template saved.']);
        });
        $router->post('/:id/email-templates/:templateKey/reset', $permission, static function (Req $req) {
            EmailTemplateService::reset($req->user->id, $req->params['id'], $req->params['templateKey']);
            return Res::json(['message'=>'Reset to the platform default.']);
        });
        return $router;
    }
}
