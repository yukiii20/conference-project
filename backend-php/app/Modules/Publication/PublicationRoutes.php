<?php

declare(strict_types=1);

namespace App\Modules\Publication;

use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class PublicationRoutes
{
    private static function optionalText(int $max,string $label): \App\Validation\Schema
    {
        $plain=Z::string()->nullable()->optional()->transform(static fn($v)=>is_string($v)?PublicationService::plainText($v)?:null:null)
            ->pipe(Z::string()->max($max,"{$label} must be {$max} characters or fewer.")->nullable());
        return $plain;
    }

    private static function optionalDate(): \App\Validation\Schema
    {
        return Z::string()->nullable()->optional()->transform(static fn($v)=>is_string($v)&&trim($v)!==''?trim($v):null)
            ->pipe(Z::string()->nullable()->refine(static fn($v)=>$v===null||preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)===1,['message'=>'Use a date like 2026-12-31.']));
    }

    private static function infoSchema(): \App\Validation\Schema
    {
        $doi=self::optionalText(500,'The DOI or link')->refine(static fn($v)=>$v===null||preg_match('~^(https?://\S+|10\.\d{4,9}(/\S*)?)$~i',$v)===1,['message'=>'Enter a DOI (for example 10.1234/abc) or a link starting with https://.']);
        $isbn=self::optionalText(40,'The ISBN or ISSN')->refine(static fn($v)=>$v===null||preg_match('/^[0-9Xx][0-9Xx\- ]{3,39}$/',$v)===1,['message'=>'Use digits, X and hyphens only (for example 978-3-16-148410-0 or 1234-5678).']);
        return Z::object(['title'=>self::optionalText(300,'The publication title'),'publisher'=>self::optionalText(300,'The publisher'),'isbn_issn'=>$isbn,'link'=>$doi,'date'=>self::optionalDate(),'note'=>self::optionalText(2000,'The note')]);
    }

    private static function paperSchema(): \App\Validation\Schema
    {
        return Z::object(['is_published'=>Z::boolean(),'published_in'=>self::optionalText(300,'"Published in"'),
            'doi_or_link'=>self::optionalText(500,'The DOI or link')->refine(static fn($v)=>$v===null||preg_match('~^(https?://\S+|10\.\d{4,9}(/\S*)?)$~i',$v)===1,['message'=>'Enter a DOI (for example 10.1234/abc) or a link starting with https://.']),
            'publication_date'=>self::optionalDate()]);
    }

    public static function router(): Router
    {
        $router=new Router();$manage=Guards::permission('conference.manage');
        $read=Guards::permission('submission.read_all');$write=Guards::permission('submission.manage');
        $router->get('/:id/publication-info/public',static fn(Req $req)=>Res::json(['publication'=>PublicationService::getPublic($req->params['id'])]));
        $router->get('/:id/publication-info',$manage,static fn(Req $req)=>Res::json(['publication'=>PublicationService::getInfo($req->params['id'])]));
        $router->put('/:id/publication-info',$manage,Validate::body(self::infoSchema()),static function(Req $req){PublicationService::updateInfo($req->user->id,$req->params['id'],$req->bodyArray(),\App\Support\Audit::context($req));return Res::json(['message'=>'Publication information saved.']);});
        $router->get('/:id/paper-publications',$read,static fn(Req $req)=>Res::json(['papers'=>PublicationService::listPapers($req->params['id'])]));
        $router->get('/:id/submissions/:sid/publication',$read,static fn(Req $req)=>Res::json(['publication'=>PublicationService::getPaper($req->params['id'],$req->params['sid'])]));
        $router->put('/:id/submissions/:sid/publication',$write,Validate::body(self::paperSchema()),static function(Req $req){PublicationService::setPaper($req->user->id,$req->params['id'],$req->params['sid'],$req->bodyArray(),\App\Support\Audit::context($req));return Res::json(['message'=>'Publication saved.']);});
        $bulk=Z::object(['published_in'=>self::optionalText(300,'"Published in"'),'publication_date'=>self::optionalDate()]);
        $router->post('/:id/paper-publications/publish-all',$write,Validate::body($bulk),static function(Req $req){$published=PublicationService::publishAll($req->user->id,$req->params['id'],$req->bodyArray(),\App\Support\Audit::context($req));return Res::json(['published'=>$published,'message'=>$published===1?'1 paper marked as published.':$published.' papers marked as published.']);});
        return $router;
    }
}
