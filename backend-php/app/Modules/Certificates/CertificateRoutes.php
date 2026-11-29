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
        $show=[];foreach(['logo','frame','header','subtitle','intro','seal','number','issued','qr'] as $key)$show[$key]=Z::boolean()->optional();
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
        $automatic=['participation','presentation','reviewer','session_chair','staff'];
        $r->get('/:id/certificates/preview',$permission,static function(Req $q)use($automatic){$type=$q->query['type']??null;if(!is_string($type)||!in_array($type,$automatic,true))throw new BadRequestError('Choose a valid certificate type.');return Res::json(CertificateService::previewEligibleCount($q->params['id'],$type));});
        $r->post('/:id/certificates/release-now',$permission,static function(Req $q){$result=CertificateService::releaseNow($q->user->id,$q->params['id'],Audit::context($q));return Res::json(['message'=>'Certificates released.','released'=>$result['released']]);});
        $r->get('/:id/certificates',$permission,static fn(Req $q)=>Res::json(['certificates'=>CertificateService::listCertificates($q->params['id'])]));
        $r->patch('/:id/certificates/:certificateId/revoke',$permission,Validate::body(Z::object(['reason'=>Z::string()->trim()->min(1,'Give a reason.')->max(500)])),static function(Req $q){CertificateService::revoke($q->user->id,$q->params['id'],$q->params['certificateId'],$q->body['reason'],Audit::context($q));return Res::json(['message'=>'Certificate revoked.']);});
        $r->get('/:id/my-certificates',Guards::auth(),static fn(Req $q)=>Res::json(['certificates'=>CertificateService::listMyCertificates($q->params['id'],$q->user->id)]));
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
        $r->get('/verify/:token',static fn(Req $q)=>Res::json(['result'=>CertificateService::verify($q->params['token'])]));
        return $r;
    }
}
