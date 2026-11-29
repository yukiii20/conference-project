<?php

declare(strict_types=1);

namespace App\Modules\Archive;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\Env;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\UploadedFile;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\ConferenceEnded;
use App\Support\Crypto;

final class ArchiveService
{
    private const STATUSES = "'final_approved','scheduled','presented','completed'";
    private const MAX_PDF = 20 * 1024 * 1024;

    public static function plainText(string $value): string
    {
        $value=preg_replace('/\r\n?/',"\n",$value)??$value;
        $value=preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u','',$value)??$value;
        $value=preg_replace('/<!--[\s\S]*?-->/u','',$value)??$value;
        $value=preg_replace('/<\/?[a-zA-Z][^>]*>/u','',$value)??$value;
        $value=preg_replace('/\n{3,}/u',"\n\n",$value)??$value;
        return trim($value);
    }

    private static function conference(string $id): array
    {
        $row=Db::pool()->first("SELECT id,end_date,status FROM conferences WHERE id=? AND deleted_at IS NULL AND status<>'draft' LIMIT 1",[$id]);
        if($row===null) throw new NotFoundError('Conference not found.');
        return $row;
    }

    private static function sign(string $sid,int $expires): string
    {
        $secret=(string)Env::get('SESSION_SECRET');
        return rtrim(strtr(base64_encode(hash_hmac('sha256',"archive-paper:$sid:$expires",$secret,true)),'+/','-_'),'=');
    }

    private static function validSignature(string $sid,mixed $expires,mixed $sig): bool
    {
        if(!is_scalar($expires)||!is_string($sig)||!is_numeric((string)$expires)) return false;
        $numeric=(float)$expires;
        if(!is_finite($numeric)||floor($numeric)!==$numeric) return false;
        $exp=(int)$numeric;
        return $exp*1000>=Crypto::nowMs()&&hash_equals(self::sign($sid,$exp),$sig);
    }

    public static function publicArchive(string $conferenceId): array
    {
        $conference=self::conference($conferenceId);
        if(!ConferenceEnded::isEnded($conference['end_date'])) return ['ended'=>false,'tracks'=>[],'papers'=>[],'report'=>null];
        $rows=Db::query("SELECT s.id,s.title,s.abstract,s.track_id,t.name AS track_name,p.presenter_user_id,pu.full_name AS presenter_name,p.starts_at AS presented_at,cs.title AS session_title,sp.is_published,sp.published_in,sp.doi_or_link,sp.publication_date,EXISTS(SELECT 1 FROM submission_files f WHERE f.submission_id=s.id AND f.file_kind IN ('camera_ready','full_paper') AND f.status='active') AS has_file FROM submissions s LEFT JOIN conference_tracks t ON t.id=s.track_id LEFT JOIN presentations p ON p.submission_id=s.id AND p.status<>'cancelled' LEFT JOIN users pu ON pu.id=p.presenter_user_id LEFT JOIN conference_sessions cs ON cs.id=p.session_id LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status IN (".self::STATUSES.") ORDER BY p.starts_at IS NULL,p.starts_at,s.title",[$conferenceId]);
        $authors=[];
        if($rows!==[]){$ids=array_column($rows,'id');foreach(Db::query('SELECT submission_id,full_name FROM submission_authors WHERE submission_id IN (?) ORDER BY submission_id,author_order',[$ids]) as $a)$authors[$a['submission_id']][]=$a['full_name'];}
        $tracks=Db::query('SELECT id,name FROM conference_tracks WHERE conference_id=? AND is_active=TRUE ORDER BY display_order,name',[$conferenceId]);
        $papers=[];
        foreach($rows as $p){$published=(bool)($p['is_published']??false);$sid=(string)$p['id'];$file=$published&&(bool)$p['has_file'];$exp=$file?time()+3600:null;
            $papers[]=['id'=>$sid,'title'=>$p['title'],'abstract'=>$p['abstract'],'track_id'=>$p['track_id']??null,'track_name'=>$p['track_name']??null,'presenters'=>!empty($p['presenter_name'])?[$p['presenter_name']]:($authors[$sid]??[]),'session_title'=>$p['session_title']??null,'presented_at'=>self::iso($p['presented_at']??null),'publication'=>$published?['published_in'=>$p['published_in']??null,'doi_or_link'=>$p['doi_or_link']??null,'publication_date'=>$p['publication_date']??null]:null,'download_url'=>$file?'/api/conferences/'.$conferenceId.'/archive/papers/'.$sid.'/file?expires='.$exp.'&sig='.rawurlencode(self::sign($sid,$exp)):null];
        }
        return ['ended'=>true,'tracks'=>$tracks,'papers'=>$papers,'report'=>self::publishedReport($conferenceId)];
    }

    private static function iso(mixed $value): ?string
    {
        if($value===null||$value==='') return null;
        $date=$value instanceof \DateTimeInterface?$value:new \DateTimeImmutable((string)$value,new \DateTimeZone('UTC'));
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function paperFile(string $conferenceId,string $sid,mixed $expires,mixed $sig): array
    {
        if(!self::validSignature($sid,$expires,$sig)) throw new ForbiddenError('This download link has expired. Open the conference archive again to get a new one.');
        $conference=self::conference($conferenceId);
        if(!ConferenceEnded::isEnded($conference['end_date'])) throw new NotFoundError('Not found.');
        if(Db::pool()->first("SELECT 1 FROM submissions s JOIN submission_publications sp ON sp.submission_id=s.id AND sp.is_published=TRUE WHERE s.id=? AND s.conference_id=? AND s.deleted_at IS NULL AND s.status IN (".self::STATUSES.") LIMIT 1",[$sid,$conferenceId])===null) throw new NotFoundError('This paper is not published.');
        $file=Db::pool()->first("SELECT storage_path,original_filename,mime_type FROM submission_files WHERE submission_id=? AND file_kind IN ('camera_ready','full_paper') AND status='active' ORDER BY file_kind='camera_ready' DESC,is_final DESC,version DESC LIMIT 1",[$sid]);
        if($file===null) throw new NotFoundError('This paper has no file.');
        return $file;
    }

    public static function report(string $conferenceId): array
    {
        $r=Db::pool()->first('SELECT r.body_text,r.pdf_original_name,r.pdf_path IS NOT NULL AS has_pdf,r.is_published,r.published_at,u.full_name AS published_by_name,r.updated_at FROM conference_reports r LEFT JOIN users u ON u.id=r.published_by WHERE r.conference_id=? LIMIT 1',[$conferenceId]);
        if($r===null)return ['body_text'=>null,'pdf_original_name'=>null,'has_pdf'=>false,'is_published'=>false,'published_at'=>null,'published_by_name'=>null,'updated_at'=>null];
        return ['body_text'=>$r['body_text']??null,'pdf_original_name'=>$r['pdf_original_name']??null,'has_pdf'=>(bool)$r['has_pdf'],'is_published'=>(bool)$r['is_published'],'published_at'=>self::iso($r['published_at']??null),'published_by_name'=>$r['published_by_name']??null,'updated_at'=>self::iso($r['updated_at']??null)];
    }

    private static function publishedReport(string $conferenceId): ?array
    {
        $r=self::report($conferenceId);
        return !$r['is_published']||!$r['published_at']?null:['body_text'=>$r['body_text'],'has_pdf'=>$r['has_pdf'],'published_at'=>$r['published_at']];
    }

    public static function saveText(string $actor,string $conferenceId,?string $text,array $ctx): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$text,$ctx):void{
            $c->run('INSERT INTO conference_reports(conference_id,body_text,updated_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE body_text=VALUES(body_text),updated_by=VALUES(updated_by)',[$conferenceId,$text,$actor]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'conference_report.save','entityType'=>'conference_reports','entityId'=>$conferenceId,'newValues'=>['body_length'=>mb_strlen($text??'')],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    public static function uploadPdf(string $actor,string $conferenceId,UploadedFile $file,array $ctx): void
    {
        if($file->size()>self::MAX_PDF)throw new BadRequestError('The PDF must be 20 MB or smaller.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($file->buffer);
        if($mime!=='application/pdf')throw new BadRequestError('Only PDF files can be uploaded as the conference report.');
        $key='conferences/'.$conferenceId.'/report/report-v1-'.substr(Crypto::uuid(),0,8).'.pdf';
        Storage::driver()->put('private',$key,$file->buffer);
        $name=preg_replace('/\.[^.]+$/u','',$file->originalname)??$file->originalname;
        $name=preg_replace('/[^\p{L}\p{N} ._-]/u','',$name)??'';
        $name=mb_substr(trim($name),0,120);$name=($name?:'conference-report').'.pdf';
        $old=null;
        try{Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$key,$name,$file,$ctx,&$old):void{
            $rows=$c->query('SELECT pdf_path FROM conference_reports WHERE conference_id=? FOR UPDATE',[$conferenceId]);$old=$rows[0]['pdf_path']??null;
            $c->run('INSERT INTO conference_reports(conference_id,pdf_path,pdf_original_name,updated_by) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE pdf_path=VALUES(pdf_path),pdf_original_name=VALUES(pdf_original_name),updated_by=VALUES(updated_by)',[$conferenceId,$key,$name,$actor]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'conference_report.upload_pdf','entityType'=>'conference_reports','entityId'=>$conferenceId,'newValues'=>['filename'=>$name,'size_bytes'=>$file->size()],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });}catch(\Throwable $e){Storage::driver()->delete('private',$key);throw $e;}
        if($old)Storage::driver()->delete('private',$old);
    }

    public static function removePdf(string $actor,string $conferenceId,array $ctx): void
    {
        $old=null;Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$ctx,&$old):void{
            $rows=$c->query('SELECT pdf_path FROM conference_reports WHERE conference_id=? FOR UPDATE',[$conferenceId]);$old=$rows[0]['pdf_path']??null;
            if(!$old)throw new NotFoundError('There is no PDF to remove.');
            $c->run('UPDATE conference_reports SET pdf_path=NULL,pdf_original_name=NULL,updated_by=? WHERE conference_id=?',[$actor,$conferenceId]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'conference_report.remove_pdf','entityType'=>'conference_reports','entityId'=>$conferenceId,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });if($old)Storage::driver()->delete('private',$old);
    }

    public static function setPublished(string $actor,string $conferenceId,bool $publish,array $ctx): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$publish,$ctx):void{
            $rows=$c->query('SELECT body_text,pdf_path,is_published FROM conference_reports WHERE conference_id=? FOR UPDATE',[$conferenceId]);$row=$rows[0]??null;
            if($publish&&(!$row||(!$row['body_text']&&!$row['pdf_path'])))throw new ConflictError('Write the report or upload a PDF before publishing.');
            if(!$row)throw new NotFoundError('There is no report yet.');
            if($publish)$c->run('UPDATE conference_reports SET is_published=TRUE,published_at=NOW(3),published_by=? WHERE conference_id=?',[$actor,$conferenceId]);
            else $c->run('UPDATE conference_reports SET is_published=FALSE WHERE conference_id=?',[$conferenceId]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>$publish?'conference_report.publish':'conference_report.unpublish','entityType'=>'conference_reports','entityId'=>$conferenceId,'oldValues'=>['is_published'=>(bool)$row['is_published']],'newValues'=>['is_published'=>$publish],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    public static function reportPdf(string $conferenceId,bool $publishedOnly): array
    {
        $row=Db::pool()->first('SELECT pdf_path,pdf_original_name,is_published FROM conference_reports WHERE conference_id=? LIMIT 1',[$conferenceId]);
        if(!$row||!$row['pdf_path']||($publishedOnly&&!$row['is_published']))throw new NotFoundError('There is no published report PDF.');
        if($publishedOnly)self::conference($conferenceId);
        return $row;
    }
}
