<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\BadRequestError;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Http\Middleware\RateLimit;
use App\Storage\RasterImage;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Support\Audit;
use App\Validation\Z;

final class CertificateRoutes
{
    private const TYPES=['participation','presentation','speaker','reviewer','session_chair','staff','best_paper'];

    private static function templateSchema(): \App\Validation\Schema
    {
        $hex=Z::string()->trim()->regex('/^#[0-9A-Fa-f]{6}$/');
        $nameLayout=Z::object([
            'y'=>Z::coerceNumber()->min(0)->max(1000)->default(260),
            'font_size'=>Z::coerceNumber()->min(8)->max(200)->default(48),
            'color'=>Z::string()->trim()->regex('/^#[0-9A-Fa-f]{6}$/','Enter a 6-digit hex colour.')->default('#1A1A1A'),
        ])->default(['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']);
        $texts=[];foreach(['header'=>150,'title'=>60,'subtitle'=>80,'intro'=>120,'wording'=>150,'event'=>200,'seal'=>6] as $key=>$max)$texts[$key]=Z::string()->trim()->max($max)->optional();
        $colors=[];foreach(['frame','accent','title','text','background'] as $key)$colors[$key]=$hex->optional();
        $show=[];foreach(['logo','frame','header','subtitle','intro','seal','number','issued','qr','verification'] as $key)$show[$key]=Z::boolean()->optional();
        $layout=Z::object([
            'name'=>$nameLayout,
            'texts'=>Z::object($texts)->optional(),
            'colors'=>Z::object($colors)->optional(),
            'show'=>Z::object($show)->optional(),
            'font'=>Z::enum(['serif','sans'])->optional(),
        ])->default(['name'=>['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']]);
        $signatory=Z::object([
            'name'=>Z::string()->trim()->min(1)->max(150),
            'title'=>Z::string()->trim()->min(1)->max(150),
            'signature_path'=>Z::string()->trim()->nullable()->optional(),
        ]);
        return Z::object([
            'certificate_type'=>Z::enum(self::TYPES),
            'name'=>Z::string()->trim()->min(1,'Name is required.')->max(200),
            'layout'=>$layout,
            'signatories'=>Z::array($signatory)->max(2)->default([]),
            'is_active'=>Z::boolean()->default(true),
        ]);
    }

    public static function router():Router
    {
        $r=new Router();$permission=Guards::permission('certificate.manage');
        $r->get('/:id/certificate-templates',$permission,static fn(Req $q)=>Res::json(['templates'=>CertificateService::listTemplates($q->params['id'])]));
        $r->post('/:id/certificate-templates',$permission,Validate::body(self::templateSchema()),static fn(Req $q)=>Res::json(CertificateService::createTemplate($q->user->id,$q->params['id'],$q->bodyArray(),Audit::context($q)),201));
        $r->patch('/:id/certificate-templates/:templateId',$permission,Validate::body(self::templateSchema()),static function(Req $q){CertificateService::updateTemplate($q->user->id,$q->params['id'],$q->params['templateId'],$q->bodyArray(),Audit::context($q));return Res::json(['message'=>'Template updated.']);});
        $r->post('/:id/certificate-templates/:templateId/background',$permission,RateLimit::upload(),static function(Req $q){$file=self::file($q);$image=RasterImage::process($file,5*1024*1024);return Res::json(['path'=>CertificateService::setBackground($q->user->id,$q->params['id'],$q->params['templateId'],$image,Audit::context($q))]);});
        $r->delete('/:id/certificate-templates/:templateId/background',$permission,static function(Req $q){CertificateService::removeBackground($q->user->id,$q->params['id'],$q->params['templateId'],Audit::context($q));return Res::json(['message'=>'Removed.']);});
        $r->post('/:id/certificate-templates/:templateId/signatories/:index/signature',$permission,RateLimit::upload(),static function(Req $q){$file=self::file($q);$image=RasterImage::process($file,2*1024*1024);CertificateService::setSignature($q->user->id,$q->params['id'],$q->params['templateId'],(int)$q->params['index'],$image,Audit::context($q));return Res::json(['message'=>'Signature uploaded.']);});
        $r->delete('/:id/certificate-templates/:templateId/signatories/:index/signature',$permission,static function(Req $q){CertificateService::removeSignature($q->user->id,$q->params['id'],$q->params['templateId'],(int)$q->params['index'],Audit::context($q));return Res::json(['message'=>'Removed.']);});
        $previewDraft=Z::object([
            'certificate_type'=>Z::enum(self::TYPES),
            'layout'=>self::templateSchema()->shape['layout'] ?? Z::any(),
            'signatories'=>Z::array(Z::object(['name'=>Z::string()->trim()->max(150),'title'=>Z::string()->trim()->max(150)]))->max(2)->default([]),
            'template_id'=>Z::string()->uuid()->nullable()->optional(),
        ]);
        $r->post('/:id/certificate-templates/preview.pdf',$permission,Validate::body($previewDraft),static function(Req $q){$bytes=CertificateIssuanceService::previewDraft($q->params['id'],$q->bodyArray());return Res::send($bytes,200,['Content-Type'=>'application/pdf','Cache-Control'=>'no-store']);});
        $r->get('/:id/certificate-templates/:templateId/preview.pdf',$permission,static function(Req $q){$bytes=CertificateIssuanceService::previewTemplate($q->params['id'],$q->params['templateId']);return Res::send($bytes,200,['Content-Type'=>'application/pdf']);});
        $automatic=['participation','presentation','reviewer','session_chair','staff'];
        $r->get('/:id/certificates/preview',$permission,static function(Req $q)use($automatic){$type=$q->query['type']??null;if(!is_string($type)||!in_array($type,$automatic,true))throw new BadRequestError('Choose a valid certificate type.');return Res::json(CertificateService::previewEligibleCount($q->params['id'],$type));});
        $generate=Z::object(['certificate_type'=>Z::enum($automatic),'template_id'=>Z::string()->uuid()->nullable()->optional()]);
        $bestPaper=Z::object(['submission_id'=>Z::string()->uuid(),'template_id'=>Z::string()->uuid()->nullable()->optional()]);
        $speaker=Z::object(['speaker_id'=>Z::string()->uuid(),'template_id'=>Z::string()->uuid()->nullable()->optional()]);
        $r->post('/:id/certificates/generate',$permission,Validate::body($generate),static fn(Req $q)=>Res::json(CertificateIssuanceService::generate($q->user->id,$q->params['id'],$q->body['certificate_type'],$q->body['template_id']??null,Audit::context($q))));
        $r->post('/:id/certificates/best-paper',$permission,Validate::body($bestPaper),static fn(Req $q)=>Res::json(CertificateIssuanceService::bestPaper($q->user->id,$q->params['id'],$q->body['submission_id'],$q->body['template_id']??null,Audit::context($q))));
        $r->post('/:id/certificates/speaker',$permission,Validate::body($speaker),static fn(Req $q)=>Res::json(CertificateIssuanceService::speaker($q->user->id,$q->params['id'],$q->body['speaker_id'],$q->body['template_id']??null,Audit::context($q))));
        $r->post('/:id/certificates/release-now',$permission,static function(Req $q){$result=CertificateService::releaseNow($q->user->id,$q->params['id'],Audit::context($q));return Res::json(['message'=>'Certificates released.','released'=>$result['released']]);});
        $r->get('/:id/certificates',$permission,static fn(Req $q)=>Res::json(['certificates'=>CertificateService::listCertificates($q->params['id'])]));
        $r->patch('/:id/certificates/:certificateId/revoke',$permission,Validate::body(Z::object(['reason'=>Z::string()->trim()->min(1,'Give a reason.')->max(500)])),static function(Req $q){CertificateService::revoke($q->user->id,$q->params['id'],$q->params['certificateId'],$q->body['reason'],Audit::context($q));return Res::json(['message'=>'Certificate revoked.']);});
        // Lifecycle (2026-12-15): manual issue with a reason, correction by reissue, history, eligibility explanation.
        $reason=Z::string()->trim()->min(3,'Give a reason (at least 3 characters).')->max(500,'Keep the reason to 500 characters.');
        $manual=Z::object(['user_id'=>Z::string()->uuid(),'certificate_type'=>Z::enum(self::TYPES),'reason'=>$reason,'template_id'=>Z::string()->uuid()->nullable()->optional(),'session_id'=>Z::string()->uuid()->nullable()->optional(),'submission_id'=>Z::string()->uuid()->nullable()->optional()]);
        $r->post('/:id/certificates/manual',$permission,Validate::body($manual),static fn(Req $q)=>Res::json(CertificateIssuanceService::manual($q->user->id,$q->params['id'],$q->bodyArray(),Audit::context($q)),201));
        $r->post('/:id/certificates/:certificateId/reissue',$permission,Validate::body(Z::object(['reason'=>$reason,'recipient_name'=>Z::string()->trim()->min(2)->max(200)->optional()])),static fn(Req $q)=>Res::json(CertificateIssuanceService::reissue($q->user->id,$q->params['id'],$q->params['certificateId'],$q->body['reason'],$q->body['recipient_name']??null,Audit::context($q)),201));
        $r->get('/:id/certificates/:certificateId/history',$permission,static fn(Req $q)=>Res::json(CertificateIssuanceService::history($q->params['id'],$q->params['certificateId']),200,['Cache-Control'=>'no-store']));
        $r->get('/:id/certificates/eligibility',$permission,static function(Req $q){
            $user=$q->query['user_id']??null;
            if(!is_string($user)||preg_match('/^[0-9a-f-]{36}$/i',$user)!==1)throw new BadRequestError('Choose a person.');
            return Res::json(CertificateEligibility::participation(\App\Db\Db::pool(),$q->params['id'],$user),200,['Cache-Control'=>'no-store']);
        });
        $r->get('/:id/my-certificate-eligibility',Guards::auth(),static function(Req $q){
            \App\Auth\SessionScope::assertConferenceInSession($q->params['id']);
            $result=CertificateEligibility::participation(\App\Db\Db::pool(),$q->params['id'],$q->user->id);
            unset($result['evidence']);
            return Res::json($result,200,['Cache-Control'=>'no-store']);
        });
        $r->get('/:id/my-certificates',Guards::auth(),static fn(Req $q)=>Res::json(['certificates'=>CertificateService::listMyCertificates($q->params['id'],$q->user->id)]));
        $r->get('/:id/certificates/:certificateId/download',Guards::auth(),static function(Req $q){
            $canManage=false;
            try{(Guards::permission('certificate.manage'))($q,static fn(Req $req)=>Res::json([]));$canManage=true;}catch(\App\Core\ForbiddenError){$canManage=false;}
            $file=CertificateIssuanceService::download($q->params['id'],$q->params['certificateId'],$q->user->id,$canManage);
            $bytes=\App\Storage\Storage::driver()->get('private',$file['storage_path']);
            if($bytes===null)$bytes=CertificateIssuanceService::regenerate((string)$file['certificate_id']);
            return Res::buffer($bytes,$file['filename'],'application/pdf');
        });
        return $r;
    }

    private static function file(Req $q):UploadedFile
    {
        $file=$q->files['file']??null;
        if(array_diff_key($q->files,['file'=>true])||is_array($file))throw new BadRequestError('Could not read the uploaded file.');
        if(!$file instanceof UploadedFile)throw new BadRequestError('Choose an image to upload.');
        return $file;
    }

    /** Public token verification is available independently of certificate PDF generation. */
    public static function publicRouter():Router
    {
        $r=new Router();
        $r->get('/verify/:token',RateLimit::certificateVerify(),static fn(Req $q)=>Res::json(['result'=>CertificateService::verify($q->params['token'])]));
        // Privacy-minimal answer for the public verification page; never cached, never indexed.
        $r->get('/certificates/verify/:token',RateLimit::certificateVerify(),static fn(Req $q)=>Res::json(CertificateService::verifyPublic($q->params['token']),200,['Cache-Control'=>'no-store','X-Robots-Tag'=>'noindex, nofollow']));
        $r->get('/verify/:token/pdf',RateLimit::publicDownload(),static function(Req $q){$file=CertificateIssuanceService::publicFile($q->params['token']);$bytes=\App\Storage\Storage::driver()->get('private',$file['storage_path']);if($bytes===null)$bytes=CertificateIssuanceService::regenerate((string)$file['certificate_id']);return Res::buffer($bytes,$file['filename'],'application/pdf');});
        return $r;
    }
}
