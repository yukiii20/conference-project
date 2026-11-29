<?php

declare(strict_types=1);

namespace App\Modules\BulkEmail;

use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class BulkEmailRoutes
{
    private const GROUPS=['all_authors','authors_accepted','authors_rejected','reviewers','reviewers_pending','attendees_registered','attendees_confirmed','attendees_checked_in','committee_members','session_chairs','speakers','staff'];

    private static function groups(): \App\Validation\Schema
    {
        return Z::array(Z::enum(self::GROUPS))->min(1,'Choose at least one recipient group.');
    }

    private static function saveSchema(): \App\Validation\Schema
    {
        return Z::object(['subject'=>Z::string()->trim()->min(1,'Write a subject.')->max(300,'Subject must be 300 characters or fewer.'),'body_html'=>Z::string()->trim()->min(1,'Write the email body.')->max(20000,'Body must be 20,000 characters or fewer.'),'recipient_groups'=>self::groups()]);
    }

    public static function router(): Router
    {
        $r=new Router();$permission=Guards::permission('communication.bulk_email');
        $r->get('/:id/bulk-email',$permission,static fn(Req $q)=>Res::json(['bulk_emails'=>BulkEmailService::list($q->params['id'])]));
        $r->get('/:id/bulk-email/:bulkEmailId',$permission,static fn(Req $q)=>Res::json(BulkEmailService::detail($q->params['id'],$q->params['bulkEmailId'])));
        $r->post('/:id/bulk-email/recipients-preview',$permission,Validate::body(Z::object(['groups'=>self::groups()])),static fn(Req $q)=>Res::json(BulkEmailService::previewRecipients($q->params['id'],$q->bodyArray()['groups'])));
        $r->post('/:id/bulk-email/content-preview',$permission,Validate::body(Z::object(['subject'=>Z::string()->trim()->min(1,'Write a subject.')->max(300,'Subject must be 300 characters or fewer.'),'body_html'=>Z::string()->trim()->min(1,'Write the email body.')->max(20000,'Body must be 20,000 characters or fewer.')])),static fn(Req $q)=>Res::json(BulkEmailService::previewContent($q->params['id'],$q->bodyArray())));
        $r->post('/:id/bulk-email',$permission,Validate::body(self::saveSchema()),static function(Req $q){return Res::json(BulkEmailService::createDraft($q->user->id,$q->params['id'],$q->bodyArray()),201);});
        $r->patch('/:id/bulk-email/:bulkEmailId',$permission,Validate::body(self::saveSchema()),static function(Req $q){BulkEmailService::updateDraft($q->user->id,$q->params['id'],$q->params['bulkEmailId'],$q->bodyArray());return Res::json(['message'=>'Draft saved.']);});
        $r->delete('/:id/bulk-email/:bulkEmailId',$permission,static function(Req $q){BulkEmailService::deleteDraft($q->user->id,$q->params['id'],$q->params['bulkEmailId']);return Res::json(['message'=>'Draft deleted.']);});
        $r->post('/:id/bulk-email/:bulkEmailId/test',$permission,RateLimit::emailTrigger(),static function(Req $q){BulkEmailService::sendTest($q->user->id,$q->params['id'],$q->params['bulkEmailId']);return Res::json(['message'=>'Test email queued — check your inbox shortly.']);});
        $r->post('/:id/bulk-email/:bulkEmailId/send',$permission,RateLimit::emailTrigger(),static fn(Req $q)=>Res::json(BulkEmailService::send($q->user->id,$q->params['id'],$q->params['bulkEmailId'])));
        return $r;
    }
}
