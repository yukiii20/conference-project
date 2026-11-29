<?php

declare(strict_types=1);

namespace App\Modules\Feedback;

use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Http\Middleware\Validate;
use App\Support\Audit;
use App\Validation\Payload;
use App\Validation\Z;

final class FeedbackRoutes
{
    public static function router(): Router
    {
        $r=new Router();$permission=Guards::permission('conference.manage');$auth=Guards::auth();
        $iso=Z::string()->trim()->refine(static function(string $v):bool{try{new \DateTimeImmutable($v);return true;}catch(\Throwable){return false;}},'Enter a valid date/time.');
        $question=Z::object([
            'kind'=>Z::enum(['rating','text','choice']),
            'prompt'=>Z::string()->trim()->min(2,'Each question needs at least 2 characters.')->max(300,'Questions must be 300 characters or fewer.'),
            'options'=>Z::array(Z::string()->trim()->min(1,'Options cannot be empty.')->max(200,'Options must be 200 characters or fewer.'))->max(10)->default([]),
            'is_required'=>Z::boolean()->default(false),
        ])->superRefine(static function(array $q,Payload $ctx):void{
            if(($q['kind']??null)==='choice'&&count($q['options']??[])<2)$ctx->issues[]=['code'=>'custom','message'=>'A choice question needs at least 2 options.','path'=>['options'],'continue'=>true];
            if(($q['kind']??null)==='choice'&&count(array_unique($q['options']??[]))!==count($q['options']??[]))$ctx->issues[]=['code'=>'custom','message'=>'Options must all be different.','path'=>['options'],'continue'=>true];
        })->transform(static function(array $q):array{if($q['kind']!=='choice')$q['options']=[];return $q;});
        $save=Z::object([
            'title'=>Z::string()->trim()->min(2,'Title needs at least 2 characters.')->max(200,'Title must be 200 characters or fewer.'),
            'intro'=>Z::string()->trim()->max(2000,'The introduction must be 2000 characters or fewer.')->nullable()->optional()->transform(static fn($v)=>$v?:null),
            'opens_at'=>$iso->nullable(),
            'closes_at'=>$iso->nullable(),
            'allow_anonymous'=>Z::boolean(),
            'custom_questions'=>Z::array($question)->max(10,'At most 10 custom questions.')->default([]),
        ])->superRefine(static function(array $v,Payload $ctx):void{
            if(($v['opens_at']??null)!==null&&($v['closes_at']??null)!==null&&new \DateTimeImmutable($v['closes_at'])<=new \DateTimeImmutable($v['opens_at']))$ctx->issues[]=['code'=>'custom','message'=>'The survey must close after it opens.','path'=>['closes_at'],'continue'=>true];
        });
        $submit=Z::object(['is_anonymous'=>Z::boolean()->default(false),'answers'=>Z::array(Z::object([
            'question_id'=>Z::string()->uuid(),
            'rating'=>Z::number()->int()->min(1)->max(5)->nullable()->optional(),
            'text'=>Z::string()->trim()->max(5000,'Answers must be 5000 characters or fewer.')->nullable()->optional(),
            'choice'=>Z::string()->trim()->max(200)->nullable()->optional(),
            'session_id'=>Z::string()->uuid()->nullable()->optional(),
        ]))->max(50)]);
        $r->get('/:id/feedback-survey',$permission,static fn(Req $q)=>Res::json(FeedbackService::admin($q->params['id'])));
        $r->put('/:id/feedback-survey',$permission,Validate::body($save),static fn(Req $q)=>Res::json(FeedbackService::save($q->user->id,$q->params['id'],$q->bodyArray(),Audit::context($q))));
        $r->patch('/:id/feedback-survey/open',$permission,Validate::body(Z::object(['is_open'=>Z::boolean()])),static fn(Req $q)=>Res::json(FeedbackService::setOpen($q->user->id,$q->params['id'],$q->bodyArray()['is_open'],Audit::context($q))));
        $r->post('/:id/feedback-survey/invite',$permission,static fn(Req $q)=>Res::json(FeedbackService::invite($q->user->id,$q->params['id'],Audit::context($q))));
        $r->get('/:id/feedback-survey/results',$permission,static fn(Req $q)=>Res::json(FeedbackService::results($q->params['id'])));
        $r->get('/:id/feedback-survey/results.xlsx',$permission,static fn(Req $q)=>Res::send(FeedbackService::xlsx($q->params['id']),200,['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="feedback-results.xlsx"']));
        $r->get('/:id/feedback-survey/form',$auth,static fn(Req $q)=>Res::json(FeedbackService::form($q->params['id'],$q->user->id)));
        $r->post('/:id/feedback-survey/responses',$auth,Validate::body($submit),static fn(Req $q)=>Res::json(FeedbackService::submit($q->params['id'],$q->user->id,$q->bodyArray()),201));
        return $r;
    }

    public static function meRouter(): Router
    {
        $router=new Router();
        $router->get('/me/feedback',Guards::auth(),static function(Req $req){
            $surveys=\App\Auth\SessionScope::keepBoundConferenceRows(FeedbackService::mine($req->user->id),static fn(array $s)=>$s['conference_id']);
            return Res::json(['surveys'=>$surveys]);
        });
        return $router;
    }
}
