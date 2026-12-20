<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;
use App\Storage\Storage;
use App\Email\EmailQueue;
use App\Support\Notifications;

final class CertificateService
{
    private static function map(array $row):array
    {
        foreach(['layout','signatories'] as $field){
            if(is_string($row[$field]??null))$row[$field]=json_decode($row[$field],false)??($field==='layout'?(object)['name'=>(object)['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']]:[]);
        }
        return $row;
    }

    /**
     * signature_path is echoed back by the template editor, but only a path this service stored for this conference is
     * kept. Before, any string was saved, and replacing or removing that signature deleted the named public file, for example
     * another conference's logo or someone's avatar (code review audit, CR-19).
     */
    private static function ownSignaturePath(string $conference,mixed $path):?string
    {
        return is_string($path)&&str_starts_with($path,'certificates/'.$conference.'/signatures/')&&!str_contains($path,'..')?$path:null;
    }
    private static function cleanSignatories(string $conference,array $signatories):array
    {
        return array_map(static function(array $s)use($conference):array{
            if(array_key_exists('signature_path',$s))$s['signature_path']=self::ownSignaturePath($conference,$s['signature_path']);
            return $s;
        },$signatories);
    }
    public static function listTemplates(string $conference):array
    {
        $rows=Db::query('SELECT id,certificate_type,name,background_path,layout,signatories,is_active FROM certificate_templates WHERE conference_id=? ORDER BY certificate_type,created_at DESC',[$conference]);
        return array_map(self::map(...),$rows);
    }

    public static function createTemplate(string $actor,string $conference,array $input,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $c)use($actor,$conference,$input,$context):array{
            if($input['is_active'])$c->run('UPDATE certificate_templates SET is_active=FALSE WHERE conference_id=? AND certificate_type=? AND is_active=TRUE',[$conference,$input['certificate_type']]);
            $id=Crypto::uuid();
            $c->run('INSERT INTO certificate_templates(id,conference_id,certificate_type,name,layout,signatories,is_active) VALUES(?,?,?,?,?,?,?)',[
                $id,$conference,$input['certificate_type'],$input['name'],json_encode($input['layout'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode(self::cleanSignatories($conference,$input['signatories']),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$input['is_active'],
            ]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.create','entityType'=>'certificate_templates','entityId'=>$id,'newValues'=>['certificate_type'=>$input['certificate_type'],'name'=>$input['name']],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
            return ['id'=>$id];
        });
    }

    public static function updateTemplate(string $actor,string $conference,string $id,array $input,array $context=[]):void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$id,$input,$context):void{
            $current=$c->first('SELECT id FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
            if(!$current)throw new NotFoundError('This certificate template does not exist.');
            if($input['is_active'])$c->run('UPDATE certificate_templates SET is_active=FALSE WHERE conference_id=? AND certificate_type=? AND is_active=TRUE AND id<>?',[$conference,$input['certificate_type'],$id]);
            $c->run('UPDATE certificate_templates SET name=?,layout=?,signatories=?,is_active=? WHERE id=? AND conference_id=?',[
                $input['name'],json_encode($input['layout'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode(self::cleanSignatories($conference,$input['signatories']),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$input['is_active'],$id,$conference,
            ]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.update','entityType'=>'certificate_templates','entityId'=>$id,'newValues'=>['name'=>$input['name'],'is_active'=>$input['is_active']],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }

    public static function previewEligibleCount(string $conference,string $type):array
    {
        $recipients=match($type){
            'participation'=>Db::query("SELECT DISTINCT r.user_id,'-' submission_id,'-' session_id FROM registrations r JOIN users u ON u.id=r.user_id JOIN conference_settings cs ON cs.conference_id=r.conference_id WHERE r.conference_id=? AND ".CertificateEligibility::PARTICIPATION_SQL,[$conference]),
            'presentation'=>Db::query("SELECT DISTINCT p.presenter_user_id user_id,p.submission_id,'-' session_id FROM presentations p JOIN users u ON u.id=p.presenter_user_id WHERE p.conference_id=? AND p.status='presented' AND p.presenter_user_id IS NOT NULL",[$conference]),
            'reviewer'=>Db::query("SELECT DISTINCT ra.reviewer_id user_id,'-' submission_id,'-' session_id FROM review_assignments ra JOIN reviews rv ON rv.assignment_id=ra.id JOIN users u ON u.id=ra.reviewer_id WHERE ra.conference_id=? AND rv.status='submitted'",[$conference]),
            'session_chair'=>Db::query("SELECT DISTINCT sc.user_id, '-' submission_id,sc.session_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id JOIN users u ON u.id=sc.user_id WHERE s.conference_id=? AND s.status='published' AND s.ends_at<NOW(3)",[$conference]),
            'staff'=>Db::query("SELECT DISTINCT cm.user_id,'-' submission_id,'-' session_id FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.role_code='staff' AND cm.status='active'",[$conference]),
            default=>[],
        };
        $issued=Db::query("SELECT submission_id,session_id FROM certificates WHERE conference_id=? AND certificate_type=? AND status='issued'",[$conference,$type]);
        $keys=[];foreach($issued as $row)$keys[($row['submission_id']??'-').'|'.($row['session_id']??'-')]=true;
        $new=0;foreach($recipients as $recipient){$key=($recipient['submission_id']??'-').'|'.($recipient['session_id']??'-');if(!isset($keys[$key]))$new++;}
        return ['eligible'=>count($recipients),'already_issued'=>count($keys),'new'=>$new];
    }

    public static function listCertificates(string $conference): array
    {
        return Db::query('SELECT id, recipient_name, certificate_type, certificate_number, issued_at, status, revoked_reason FROM certificates WHERE conference_id=? ORDER BY issued_at DESC',[$conference]);
    }

    public static function listMyCertificates(string $conference,string $user): array
    {
        return Db::query("SELECT c.id,c.recipient_name,c.certificate_type,c.certificate_number,c.issued_at,c.status,c.revoked_reason,c.verification_token,c.conference_id,co.name AS conference_name,co.slug AS conference_slug
            FROM certificates c JOIN conferences co ON co.id=c.conference_id
            LEFT JOIN conference_deadlines cd ON cd.conference_id=c.conference_id AND cd.deadline_type='certificate_release' AND cd.opens_at<=NOW(3)
            WHERE c.conference_id=? AND c.recipient_user_id=? AND (c.status='revoked' OR cd.id IS NOT NULL) ORDER BY c.issued_at DESC",[$conference,$user]);
    }

    public static function revoke(string $actor,string $conference,string $id,string $reason,array $context=[]): void
    {
        Db::txRetry($actor,static function(Connection $c)use($actor,$conference,$id,$reason,$context):void{
            $row=$c->first('SELECT id,status,recipient_user_id FROM certificates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
            if(!$row)throw new NotFoundError('This certificate does not exist.');
            if($row['status']==='revoked')throw new \App\Core\BadRequestError('This certificate is already revoked.');
            $c->run("UPDATE certificates SET status='revoked',revoked_at=NOW(3),revoked_reason=?,revoked_by=? WHERE id=?",[$reason,$actor,$id]);
            Notifications::notifyUser($c,['userId'=>$row['recipient_user_id'],'conferenceId'=>$conference,'type'=>'certificate','title'=>'A certificate was revoked','body'=>'One of your certificates was revoked by the organisers and no longer verifies. Contact them if you think this is a mistake.','entityType'=>'certificates','entityId'=>$id]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate.revoke','entityType'=>'certificates','entityId'=>$id,'newValues'=>['reason'=>$reason],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }

    public static function verify(string $token): ?array
    {
        $row=Db::pool()->first('SELECT c.status,c.recipient_name,c.certificate_type,c.certificate_number,c.issued_at,c.conference_id,co.name AS conference_name FROM certificates c JOIN conferences co ON co.id=c.conference_id WHERE c.verification_token=? LIMIT 1',[$token]);
        if(!$row)return null;
        $released=Db::pool()->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' AND opens_at<=NOW(3) LIMIT 1",[$row['conference_id']])!==null;
        return ['valid'=>$row['status']==='issued','status'=>$row['status'],'recipient_name'=>$row['recipient_name'],'certificate_type'=>$row['certificate_type'],'certificate_number'=>$row['certificate_number'],'conference_name'=>$row['conference_name'],'issued_at'=>$row['issued_at'],'downloadable'=>$row['status']==='issued'&&$released];
    }

    /** Verification IDs are 32 random URL-safe characters; anything else cannot be one (no database lookup). */
    public static function looksLikeToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token) === 1;
    }

    /**
     * Public verification (the /verify page). Only what a third party needs to check a certificate: no e-mail,
     * no account or payment data, no internal ids or notes, and not the revocation reason (it may name people).
     * The answer depends only on the token, so it is the same for every visitor.
     */
    public static function verifyPublic(string $token): array
    {
        $local = CertificatePdf::isLocalBase((string) \App\Core\Env::get('APP_URL'));
        if (!self::looksLikeToken($token)) {
            return ['status' => 'unrecognized', 'local_demo' => $local];
        }
        $row = Db::pool()->first(
            "SELECT c.status, c.conference_id, c.recipient_name, c.certificate_type, c.certificate_number, c.issued_at, c.revoked_at, c.version,
                    c.content_sha256 IS NOT NULL AS has_hash, co.name AS conference_name, co.short_name, co.start_date, co.end_date,
                    EXISTS (SELECT 1 FROM certificates n WHERE n.replaces_certificate_id = c.id) AS superseded
             FROM certificates c JOIN conferences co ON co.id = c.conference_id WHERE c.verification_token = ? LIMIT 1",
            [$token],
        );
        if ($row === null) {
            return ['status' => 'unrecognized', 'local_demo' => $local];
        }
        $date = static fn (mixed $v): ?string => $v === null ? null : ($v instanceof \DateTimeInterface ? \App\Core\Json::isoDate($v) : \App\Core\Json::isoDate(new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC'))));
        $day = static fn (mixed $v): string => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10);
        $released = Db::pool()->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id = ? AND deadline_type = 'certificate_release' AND opens_at <= NOW(3) LIMIT 1", [$row['conference_id']]) !== null;
        return [
            'status' => $row['status'] === 'issued' ? 'valid' : 'revoked',
            'local_demo' => $local,
            'downloadable' => $row['status'] === 'issued' && $released,
            'certificate' => [
                'certificate_number' => $row['certificate_number'],
                'certificate_type' => $row['certificate_type'],
                'recipient_name' => $row['recipient_name'],
                'conference_name' => $row['conference_name'],
                'issued_by' => 'Organisers of ' . ($row['short_name'] ?: $row['conference_name']),
                'conference_dates' => ['start' => $day($row['start_date']), 'end' => $day($row['end_date'])],
                'issued_at' => $date($row['issued_at']),
                'version' => (int) $row['version'],
                'revoked_at' => $row['status'] === 'revoked' ? $date($row['revoked_at']) : null,
                'superseded' => (bool) $row['superseded'],
                'file_fingerprint_recorded' => (bool) $row['has_hash'],
            ],
        ];
    }

    public static function releaseNow(string $actor,string $conference,array $context=[]): array
    {
        return Db::tx($actor,static function(Connection $c)use($actor,$conference,$context):array{
            $c->run("INSERT INTO conference_deadlines(conference_id,deadline_type,opens_at) VALUES(?,'certificate_release',NOW(3)) ON DUPLICATE KEY UPDATE opens_at=LEAST(opens_at,NOW(3))",[$conference]);
            $certificates=$c->query("SELECT id FROM certificates WHERE conference_id=? AND status='issued'",[$conference]);
            $released=0;
            foreach($certificates as $certificate){
                $row=$c->first("SELECT c.recipient_user_id,c.certificate_type,c.certificate_number,u.email,u.full_name,co.name AS conference_name,co.code AS conference_code
                    FROM certificates c JOIN users u ON u.id=c.recipient_user_id JOIN conferences co ON co.id=c.conference_id
                    WHERE c.id=? AND c.conference_id=? AND c.status='issued' AND NOT EXISTS(SELECT 1 FROM email_logs e WHERE e.template_key='certificate_available' AND e.entity_type='certificates' AND e.entity_id=c.id) LIMIT 1",[$certificate['id'],$conference]);
                if($row===null)continue;
                $template=$c->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='certificate_available' LIMIT 1");
                $data=['full_name'=>$row['full_name'],'certificate_type'=>str_replace('_',' ',(string)$row['certificate_type']),'certificate_number'=>$row['certificate_number'],'conference_name'=>$row['conference_name'],'conference_code'=>$row['conference_code']];
                EmailQueue::queue($c,['userId'=>$row['recipient_user_id'],'conferenceId'=>$conference,'recipientEmail'=>$row['email'],'templateKey'=>'certificate_available','subject'=>$template['subject']??'Your certificate is ready','templateData'=>$data,'entityType'=>'certificates','entityId'=>$certificate['id']]);
                Notifications::notifyUser($c,['userId'=>$row['recipient_user_id'],'conferenceId'=>$conference,'type'=>'certificate','title'=>'Your certificate is ready','body'=>'You can now download your certificate.','entityType'=>'certificates','entityId'=>$certificate['id']]);
                $released++;
            }
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificates.release_now','entityType'=>'certificates','newValues'=>['count'=>$released],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
            return ['released'=>$released];
        });
    }

    public static function setBackground(string $actor,string $conference,string $template,array $image,array $context=[]):string
    {
        $path='certificates/'.$conference.'/'.Crypto::uuid().'.'.$image['ext'];
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$template,$path,$image,$context):void{
            $row=$c->first('SELECT background_path FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$template,$conference]);
            if(!$row)throw new NotFoundError('This certificate template does not exist.');
            Storage::driver()->put('public',$path,$image['bytes']);
            $c->run('UPDATE certificate_templates SET background_path=? WHERE id=? AND conference_id=?',[$path,$template,$conference]);
            if($row['background_path']!==null)Storage::driver()->delete('public',$row['background_path']);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.set_background','entityType'=>'certificate_templates','entityId'=>$template,'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
        return $path;
    }

    public static function removeBackground(string $actor,string $conference,string $template,array $context=[]):void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$template,$context):void{
            $row=$c->first('SELECT background_path FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$template,$conference]);
            if(!$row)throw new NotFoundError('This certificate template does not exist.');
            $c->run('UPDATE certificate_templates SET background_path=NULL WHERE id=? AND conference_id=?',[$template,$conference]);
            if($row['background_path']!==null)Storage::driver()->delete('public',$row['background_path']);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.remove_background','entityType'=>'certificate_templates','entityId'=>$template,'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }

    public static function setSignature(string $actor,string $conference,string $template,int $index,array $image,array $context=[]):void
    {
        $path='certificates/'.$conference.'/signatures/'.Crypto::uuid().'.'.$image['ext'];
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$template,$index,$path,$image,$context):void{
            $row=$c->first('SELECT signatories FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$template,$conference]);
            if(!$row)throw new NotFoundError('This certificate template does not exist.');
            if($index<0||$index>1)throw new \App\Core\BadRequestError('There can only be two signatories.');
            $signatories=$row['signatories'];if(is_string($signatories))$signatories=json_decode($signatories,true)?:[];elseif(!is_array($signatories))$signatories=[];
            while(count($signatories)<=$index)$signatories[]=['name'=>'','title'=>'','signature_path'=>null];
            if($signatories[$index] instanceof \stdClass)$signatories[$index]=get_object_vars($signatories[$index]);
            $previous=$signatories[$index]['signature_path']??null;Storage::driver()->put('public',$path,$image['bytes']);$signatories[$index]['signature_path']=$path;
            $c->run('UPDATE certificate_templates SET signatories=? WHERE id=? AND conference_id=?',[json_encode($signatories,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$template,$conference]);
            if(self::ownSignaturePath($conference,$previous)!==null)Storage::driver()->delete('public',$previous);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.set_signature','entityType'=>'certificate_templates','entityId'=>$template,'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }

    public static function removeSignature(string $actor,string $conference,string $template,int $index,array $context=[]):void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$template,$index,$context):void{
            $row=$c->first('SELECT signatories FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$template,$conference]);
            if(!$row)throw new NotFoundError('This certificate template does not exist.');
            if($index<0||$index>1)throw new \App\Core\BadRequestError('There can only be two signatories.');
            $signatories=$row['signatories'];if(is_string($signatories))$signatories=json_decode($signatories,true)?:[];elseif(!is_array($signatories))$signatories=[];
            if($index>=count($signatories))return;
            if($signatories[$index] instanceof \stdClass)$signatories[$index]=get_object_vars($signatories[$index]);
            $previous=$signatories[$index]['signature_path']??null;$signatories[$index]['signature_path']=null;
            $c->run('UPDATE certificate_templates SET signatories=? WHERE id=? AND conference_id=?',[json_encode($signatories,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$template,$conference]);
            if(self::ownSignaturePath($conference,$previous)!==null)Storage::driver()->delete('public',$previous);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.remove_signature','entityType'=>'certificate_templates','entityId'=>$template,'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }
}
