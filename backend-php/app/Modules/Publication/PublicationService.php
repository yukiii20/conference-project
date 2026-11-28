<?php

declare(strict_types=1);

namespace App\Modules\Publication;

use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

/** Port of server/src/modules/publication/service.ts. */
final class PublicationService
{
    private const PUBLISHABLE="'final_approved','scheduled','presented','completed'";
    private const EMPTY=['title'=>null,'publisher'=>null,'isbn_issn'=>null,'link'=>null,'date'=>null,'note'=>null];

    public static function plainText(string $value): string
    {
        $value=preg_replace('/\r\n?/',"\n",$value)??$value;
        $value=preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u','',$value)??$value;
        $value=preg_replace('/<!--[\s\S]*?-->/u','',$value)??$value;
        $value=preg_replace('/<\/?[a-zA-Z][^>]*>/u','',$value)??$value;
        $value=preg_replace('/\n{3,}/u',"\n\n",$value)??$value;
        return trim($value);
    }

    public static function getInfo(string $conferenceId): array
    {
        $row=Db::pool()->first('SELECT publication_title AS title,publication_publisher AS publisher,publication_isbn_issn AS isbn_issn,publication_link AS link,publication_date AS date,publication_note AS note FROM conference_settings WHERE conference_id=? LIMIT 1',[$conferenceId]);
        return $row??self::EMPTY;
    }

    public static function getPublic(string $conferenceId): ?array
    {
        if(Db::pool()->first("SELECT 1 FROM conferences WHERE id=? AND deleted_at IS NULL AND status<>'draft' LIMIT 1",[$conferenceId])===null)throw new NotFoundError('Conference not found.');
        $info=self::getInfo($conferenceId);
        return array_filter($info,static fn($v)=>$v!==null&&$v!=='')===[]?null:$info;
    }

    public static function updateInfo(string $actor,string $conferenceId,array $input,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$input,$ctx):void{
            $old=self::getInfo($conferenceId);
            $conn->run('INSERT INTO conference_settings (conference_id,publication_title,publication_publisher,publication_isbn_issn,publication_link,publication_date,publication_note) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE publication_title=VALUES(publication_title),publication_publisher=VALUES(publication_publisher),publication_isbn_issn=VALUES(publication_isbn_issn),publication_link=VALUES(publication_link),publication_date=VALUES(publication_date),publication_note=VALUES(publication_note)',[$conferenceId,$input['title'],$input['publisher'],$input['isbn_issn'],$input['link'],$input['date'],$input['note']]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'publication_info.update','entityType'=>'conference_settings','entityId'=>$conferenceId,'oldValues'=>$old,'newValues'=>$input,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    private static function dto(array $row): array
    {
        return ['is_published'=>(bool)($row['is_published']??false),'published_in'=>$row['published_in']??null,'doi_or_link'=>$row['doi_or_link']??null,'publication_date'=>$row['publication_date']??null];
    }

    public static function listPapers(string $conferenceId): array
    {
        $rows=Db::query('SELECT s.id AS submission_id,s.submission_code,s.title,s.status,t.name AS track_name,sp.is_published,sp.published_in,sp.doi_or_link,sp.publication_date FROM submissions s LEFT JOIN conference_tracks t ON t.id=s.track_id LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status IN ('.self::PUBLISHABLE.') ORDER BY s.submission_code,s.title',[$conferenceId]);
        return array_map(static fn($r)=>['submission_id'=>$r['submission_id'],'submission_code'=>$r['submission_code']??null,'title'=>$r['title'],'status'=>$r['status'],'track_name'=>$r['track_name']??null,...self::dto($r)],$rows);
    }

    public static function getPaper(string $conferenceId,string $submissionId): array
    {
        $row=Db::pool()->first('SELECT s.status,sp.is_published,sp.published_in,sp.doi_or_link,sp.publication_date FROM submissions s LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.id=? AND s.conference_id=? AND s.deleted_at IS NULL LIMIT 1',[$submissionId,$conferenceId]);
        if($row===null)throw new NotFoundError('This paper does not exist.');
        return [...self::dto($row),'publishable'=>in_array($row['status'],['final_approved','scheduled','presented','completed'],true)];
    }

    public static function setPaper(string $actor,string $conferenceId,string $submissionId,array $input,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$submissionId,$input,$ctx):void{
            $current=$conn->first('SELECT s.status,sp.is_published,sp.published_in,sp.doi_or_link,sp.publication_date FROM submissions s LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.id=? AND s.conference_id=? AND s.deleted_at IS NULL LIMIT 1 FOR UPDATE',[$submissionId,$conferenceId]);
            if($current===null)throw new NotFoundError('This paper does not exist.');
            if($input['is_published']&&!in_array($current['status'],['final_approved','scheduled','presented','completed'],true))throw new ConflictError('Only final-approved, scheduled, presented or completed papers can be marked as published.');
            $conn->run('INSERT INTO submission_publications (submission_id,conference_id,is_published,published_in,doi_or_link,publication_date,updated_by) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE is_published=VALUES(is_published),published_in=VALUES(published_in),doi_or_link=VALUES(doi_or_link),publication_date=VALUES(publication_date),updated_by=VALUES(updated_by)',[$submissionId,$conferenceId,$input['is_published'],$input['published_in'],$input['doi_or_link'],$input['publication_date'],$actor]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'paper_publication.update','entityType'=>'submissions','entityId'=>$submissionId,'oldValues'=>self::dto($current),'newValues'=>$input,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    public static function publishAll(string $actor,string $conferenceId,array $input,array $ctx): int
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$input,$ctx):int{
            $info=self::getInfo($conferenceId);$defaultIn=$input['published_in']??$info['title']??null;$defaultDate=$input['publication_date']??$info['date']??null;
            $rows=$conn->query('SELECT s.id,sp.is_published,sp.published_in,sp.doi_or_link,sp.publication_date FROM submissions s LEFT JOIN submission_publications sp ON sp.submission_id=s.id WHERE s.conference_id=? AND s.deleted_at IS NULL AND s.status IN ('.self::PUBLISHABLE.') FOR UPDATE',[$conferenceId]);
            $published=0;
            foreach($rows as $row){if($row['is_published'])continue;$next=['is_published'=>true,'published_in'=>$row['published_in']??$defaultIn,'doi_or_link'=>$row['doi_or_link']??null,'publication_date'=>$row['publication_date']??$defaultDate];
                $conn->run('INSERT INTO submission_publications (submission_id,conference_id,is_published,published_in,doi_or_link,publication_date,updated_by) VALUES (?,?,TRUE,?,?,?,?) ON DUPLICATE KEY UPDATE is_published=TRUE,published_in=VALUES(published_in),publication_date=VALUES(publication_date),updated_by=VALUES(updated_by)',[$row['id'],$conferenceId,$next['published_in'],$next['doi_or_link'],$next['publication_date'],$actor]);
                Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'paper_publication.bulk_publish','entityType'=>'submissions','entityId'=>$row['id'],'oldValues'=>self::dto($row),'newValues'=>$next,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);$published++;
            }
            return $published;
        });
    }
}
