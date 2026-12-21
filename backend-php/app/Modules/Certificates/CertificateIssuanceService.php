<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\BadRequestError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Notifications;
use App\Storage\Storage;

/** Certificate eligibility and issuance, with PDF rendering kept in CertificatePdf. */
final class CertificateIssuanceService
{
    private const AUTOMATIC = ['participation','presentation','reviewer','session_chair','staff'];

    /** @return list<array{user_id:string,full_name:string,submission_id?:?string,session_id?:?string}> */
    private static function eligible(Connection $conn,string $conference,string $type):array
    {
        return match($type){
            'participation'=>$conn->query("SELECT DISTINCT r.user_id,u.full_name FROM registrations r JOIN users u ON u.id=r.user_id JOIN conference_settings cs ON cs.conference_id=r.conference_id WHERE r.conference_id=? AND ".CertificateEligibility::PARTICIPATION_SQL,[$conference]),
            'presentation'=>$conn->query("SELECT DISTINCT p.presenter_user_id AS user_id,u.full_name,p.submission_id FROM presentations p JOIN users u ON u.id=p.presenter_user_id WHERE p.conference_id=? AND p.status='presented' AND p.presenter_user_id IS NOT NULL",[$conference]),
            'reviewer'=>$conn->query("SELECT DISTINCT ra.reviewer_id AS user_id,u.full_name FROM review_assignments ra JOIN reviews rv ON rv.assignment_id=ra.id JOIN users u ON u.id=ra.reviewer_id WHERE ra.conference_id=? AND rv.status='submitted'",[$conference]),
            'session_chair'=>$conn->query("SELECT DISTINCT sc.user_id,u.full_name,sc.session_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id JOIN users u ON u.id=sc.user_id WHERE s.conference_id=? AND s.status='published' AND s.ends_at<NOW(3)",[$conference]),
            'staff'=>$conn->query("SELECT DISTINCT cm.user_id,u.full_name FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.role_code='staff' AND cm.status='active'",[$conference]),
            default=>throw new BadRequestError('Choose a valid certificate type.'),
        };
    }

    private static function template(Connection $conn,string $conference,string $type,?string $templateId):?array
    {
        $row=$templateId!==null
            ? $conn->first('SELECT id,certificate_type,background_path,layout,signatories FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1',[$templateId,$conference])
            : $conn->first('SELECT id,certificate_type,background_path,layout,signatories FROM certificate_templates WHERE conference_id=? AND certificate_type=? AND is_active=TRUE ORDER BY created_at DESC LIMIT 1',[$conference,$type]);
        if($templateId!==null&&$row===null)throw new NotFoundError('This certificate template does not exist.');
        if($row===null)return null;
        foreach(['layout','signatories'] as $key){
            if(is_string($row[$key]))$row[$key]=json_decode($row[$key],true)??[];
            else $row[$key]=self::toArray($row[$key]);
        }
        return $row;
    }

    private static function toArray(mixed $value):mixed
    {
        if($value instanceof \stdClass)$value=get_object_vars($value);
        if(is_array($value))foreach($value as $key=>$item)$value[$key]=self::toArray($item);
        return $value;
    }

    private static function preview(Connection $conn,string $conference,string $type,array $layout,array $signatories,?array $assets):string
    {
        $event=$conn->first('SELECT name,primary_color,logo_path FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference]);
        if($event===null)throw new NotFoundError('This conference does not exist.');
        $name=null;
        if(in_array($type,self::AUTOMATIC,true)){
            foreach(self::eligible($conn,$conference,$type) as $recipient){$candidate=trim((string)($recipient['full_name']??''));if($candidate!==''){$name=$candidate;break;}}
        }
        if($name===null){
            $sample=$conn->first("SELECT u.full_name FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.conference_id=? AND r.status<>'cancelled' ORDER BY (r.status='confirmed') DESC,r.registered_at ASC LIMIT 1",[$conference]);
            $name=trim((string)($sample['full_name']??''))?:'Recipient Name';
        }
        $paths=[];
        foreach($signatories as $i=>$sig){
            $paths[]=['name'=>(string)($sig['name']??''),'title'=>(string)($sig['title']??''),'signature_path'=>$assets['signatories'][$i]['signature_path']??null];
        }
        return CertificatePdf::render($name,(string)$event['name'],$type,'SAMPLE-0000',str_repeat('0',32),new \DateTimeImmutable('now',new \DateTimeZone('UTC')),$event['logo_path']===null?null:(string)$event['logo_path'],$assets['background_path']??null,$event['primary_color']===null?'#2747A0':(string)$event['primary_color'],$layout,$paths);
    }

    public static function previewTemplate(string $conference,string $templateId):string
    {
        $conn=Db::pool();
        $assets=self::template($conn,$conference,'',$templateId);
        if($assets===null)throw new NotFoundError('This certificate template does not exist.');
        return self::preview($conn,$conference,(string)$assets['certificate_type'],$assets['layout']??[],is_array($assets['signatories']??null)?$assets['signatories']:[],$assets);
    }

    public static function previewDraft(string $conference,array $input):string
    {
        $assets=isset($input['template_id'])&&$input['template_id']!==null?self::template(Db::pool(),$conference,(string)$input['certificate_type'],(string)$input['template_id']):null;
        $signatories=is_array($input['signatories']??null)?$input['signatories']:[];
        return self::preview(Db::pool(),$conference,(string)$input['certificate_type'],is_array($input['layout']??null)?$input['layout']:['name'=>['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']],$signatories,$assets);
    }

    /**
     * @param array{version?:int,replaces?:?string,basis?:string,evidence?:?array} $meta
     * @return string|false the new certificate id, or false when an issued certificate for this key already exists
     */
    private static function issue(Connection $conn,string $actor,string $conference,string $recipient,string $name,string $type,?array $template,?string $submission,?string $session,array $context,array $meta=[]):string|false
    {
        $event=$conn->first('SELECT id,name,code,primary_color,logo_path FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference]);
        if($event===null)throw new NotFoundError('This conference does not exist.');
        // Before a number is taken or a row written: a name the fonts cannot print is refused, never issued as "?".
        $sigs=$template['signatories']??[];
        CertificatePdf::assertPrintable(['recipient name'=>$name]+CertificatePdf::eventTexts((string)$event['name'],is_array($template['layout']??null)?$template['layout']:[],is_array($sigs)?$sigs:[]));
        $conn->run("INSERT INTO conference_counters(conference_id,counter_key,current_value) VALUES(?,'certificate',0) ON DUPLICATE KEY UPDATE conference_id=conference_id",[$conference]);
        $counter=$conn->first("SELECT current_value FROM conference_counters WHERE conference_id=? AND counter_key='certificate' FOR UPDATE",[$conference]);
        $next=(int)($counter['current_value']??0)+1;
        $conn->run("UPDATE conference_counters SET current_value=? WHERE conference_id=? AND counter_key='certificate'",[$next,$conference]);
        $number=(string)$event['code'].'-C'.str_pad((string)$next,4,'0',STR_PAD_LEFT);
        // Automatic issue never re-creates a certificate the organisers revoked (the behaviour of the old unique key).
        // Checked after taking a number, exactly as the old duplicate-key failure did, so numbering is unchanged.
        // A correction goes through reissue(), an exception through manual().
        if(($meta['basis']??'eligibility')==='eligibility'&&($meta['replaces']??null)===null
            &&$conn->first("SELECT 1 AS present FROM certificates WHERE conference_id=? AND recipient_user_id=? AND certificate_type=? AND dedupe_key=CONCAT(IFNULL(?,'-'),'|',IFNULL(?,'-')) LIMIT 1",[$conference,$recipient,$type,$submission,$session])!==null)return false;
        $id=Crypto::uuid();$token=Crypto::generateUrlSafeToken(32);
        $evidence=$meta['evidence']??($type==='participation'?CertificateEligibility::participation($conn,$conference,$recipient)['evidence']:array_filter(['rule'=>$type,'submission_id'=>$submission,'session_id'=>$session]));
        $evidence['evaluated_at']=gmdate('Y-m-d\TH:i:s\Z');
        try{$conn->run('INSERT INTO certificates(id,conference_id,recipient_user_id,recipient_name,certificate_type,template_id,submission_id,session_id,certificate_number,verification_token,issued_by,version,replaces_certificate_id,issuance_basis,eligibility_evidence) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$id,$conference,$recipient,$name,$type,$template['id']??null,$submission,$session,$number,$token,$actor,(int)($meta['version']??1),$meta['replaces']??null,$meta['basis']??'eligibility',json_encode($evidence,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]);}
        catch(DbError $e){if($e->errno===1062)return false;throw $e;}
        $signatories=$template['signatories']??[];
        $background=$template['background_path']??null;
        $pdf=CertificatePdf::render($name,(string)$event['name'],$type,$number,$token,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),$event['logo_path']===null?null:(string)$event['logo_path'],$background===null?null:(string)$background,$event['primary_color']===null?null:(string)$event['primary_color'],$template['layout']??['name'=>['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']],is_array($signatories)?$signatories:[]);
        $path='certificates/'.$conference.'/'.$id.'.pdf';
        Storage::driver()->put('private',$path,$pdf,'application/pdf');
        $conn->run('UPDATE certificates SET file_path=?,content_sha256=? WHERE id=?',[$path,hash('sha256',$pdf),$id]);

        if($conn->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' AND opens_at<=NOW(3) LIMIT 1",[$conference])!==null){self::notifyReady($conn,$conference,$id);}
        Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate.issue','entityType'=>'certificates','entityId'=>$id,'newValues'=>array_filter(['certificate_type'=>$type,'recipient_user_id'=>$recipient,'basis'=>($meta['basis']??'eligibility')==='eligibility'?null:$meta['basis'],'replaces'=>$meta['replaces']??null,'version'=>($meta['version']??1)>1?$meta['version']:null]),'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        return $id;
    }

    private static function notifyReady(Connection $conn,string $conference,string $id):bool
    {
        $row=$conn->first("SELECT c.recipient_user_id,c.certificate_type,c.certificate_number,u.email,u.full_name,co.name AS conference_name,co.code AS conference_code FROM certificates c JOIN users u ON u.id=c.recipient_user_id JOIN conferences co ON co.id=c.conference_id WHERE c.id=? AND c.conference_id=? AND c.status='issued' AND NOT EXISTS(SELECT 1 FROM email_logs e WHERE e.template_key='certificate_available' AND e.entity_type='certificates' AND e.entity_id=c.id) LIMIT 1",[$id,$conference]);
        if($row===null)return false;
        $template=$conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='certificate_available' LIMIT 1");
        $data=['full_name'=>$row['full_name'],'certificate_type'=>str_replace('_',' ',(string)$row['certificate_type']),'certificate_number'=>$row['certificate_number'],'conference_name'=>$row['conference_name'],'conference_code'=>$row['conference_code']];
        EmailQueue::queue($conn,['userId'=>$row['recipient_user_id'],'conferenceId'=>$conference,'recipientEmail'=>$row['email'],'templateKey'=>'certificate_available','subject'=>$template['subject']??'Your certificate is ready','templateData'=>$data,'entityType'=>'certificates','entityId'=>$id]);
        Notifications::notifyUser($conn,['userId'=>$row['recipient_user_id'],'conferenceId'=>$conference,'type'=>'certificate','title'=>'Your certificate is ready','body'=>'You can now download your certificate.','entityType'=>'certificates','entityId'=>$id]);
        return true;
    }

    /** @return array{issued:int,skipped:int} */
    public static function generate(string $actor,string $conference,string $type,?string $templateId,array $context=[]):array
    {
        if(!in_array($type,self::AUTOMATIC,true))throw new BadRequestError('Choose a valid certificate type.');
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$type,$templateId,$context):array{
            $template=self::template($conn,$conference,$type,$templateId);$recipients=self::eligible($conn,$conference,$type);$issued=0;$skipped=0;
            // Evidence for all recipients in a few grouped queries, not several queries per person.
            $evidence=$type==='participation'?CertificateEligibility::participationEvidenceMap($conn,$conference):[];
            $unprintable=[];
            foreach($recipients as $r){
                try{if(self::issue($conn,$actor,$conference,(string)$r['user_id'],(string)$r['full_name'],$type,$template,$r['submission_id']??null,$r['session_id']??null,$context,isset($evidence[$r['user_id']])?['evidence'=>$evidence[$r['user_id']]]:[])!==false)$issued++;else $skipped++;}
                catch(UnprintableTextError $e){if($e->field!=='recipient name')throw $e;$unprintable[]=['user_id'=>(string)$r['user_id'],'name'=>(string)$r['full_name'],'characters'=>implode(' ',$e->characters)];}
            }
            return self::withUnprintable(['issued'=>$issued,'skipped'=>$skipped],$unprintable);
        });
    }

    /**
     * Recipients left out because their name has characters the certificate fonts cannot print (nothing was stored
     * for them). The key is present only when there are some, so the usual answer keeps its shape.
     * @param array{issued:int,skipped:int} $result
     * @param list<array{user_id:string,name:string,characters:string}> $unprintable
     * @return array<string,mixed>
     */
    private static function withUnprintable(array $result,array $unprintable):array
    {
        if($unprintable!==[])$result['unprintable']=$unprintable;
        return $result;
    }

    /** @return array{issued:int,skipped:int} */
    public static function bestPaper(string $actor,string $conference,string $submissionId,?string $templateId,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$submissionId,$templateId,$context):array{
            if($conn->first('SELECT id FROM submissions WHERE id=? AND conference_id=? LIMIT 1',[$submissionId,$conference])===null)throw new NotFoundError('This submission does not exist.');
            $authors=$conn->query('SELECT user_id,full_name FROM submission_authors WHERE submission_id=? AND user_id IS NOT NULL',[$submissionId]);$template=self::template($conn,$conference,'best_paper',$templateId);$issued=0;$skipped=0;
            $unprintable=[];
            foreach($authors as $author){
                try{if(self::issue($conn,$actor,$conference,(string)$author['user_id'],(string)$author['full_name'],'best_paper',$template,$submissionId,null,$context)!==false)$issued++;else $skipped++;}
                catch(UnprintableTextError $e){if($e->field!=='recipient name')throw $e;$unprintable[]=['user_id'=>(string)$author['user_id'],'name'=>(string)$author['full_name'],'characters'=>implode(' ',$e->characters)];}
            }
            return self::withUnprintable(['issued'=>$issued,'skipped'=>$skipped],$unprintable);
        });
    }

    /** @return array{issued:bool} */
    public static function speaker(string $actor,string $conference,string $speakerId,?string $templateId,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$speakerId,$templateId,$context):array{
            $speaker=$conn->first('SELECT user_id,full_name FROM conference_speakers WHERE id=? AND conference_id=? LIMIT 1',[$speakerId,$conference]);
            if($speaker===null)throw new NotFoundError('This speaker does not exist.');
            if($speaker['user_id']===null)throw new BadRequestError('This speaker has no linked account to issue a certificate to.');
            $template=self::template($conn,$conference,'speaker',$templateId);$issued=self::issue($conn,$actor,$conference,(string)$speaker['user_id'],(string)$speaker['full_name'],'speaker',$template,null,null,$context)!==false;
            return ['issued'=>$issued];
        });
    }

    /**
     * Manual issue by a certificate manager when the automatic rule does not cover the case. The reason is stored
     * with the certificate (issuance_basis = manual_override) and in the audit log. The recipient must belong to the
     * conference; the duplicate guard still applies.
     */
    public static function manual(string $actor,string $conference,array $in,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$in,$context):array{
            $person=CertificateEligibility::assertBelongsToConference($conn,$conference,(string)$in['user_id']);
            if(isset($in['session_id'])&&$in['session_id']!==null&&$conn->first('SELECT id FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1',[$in['session_id'],$conference])===null)throw new NotFoundError('This session does not exist.');
            if(isset($in['submission_id'])&&$in['submission_id']!==null&&$conn->first('SELECT id FROM submissions WHERE id=? AND conference_id=? LIMIT 1',[$in['submission_id'],$conference])===null)throw new NotFoundError('This submission does not exist.');
            $template=self::template($conn,$conference,(string)$in['certificate_type'],$in['template_id']??null);
            $rule=$in['certificate_type']==='participation'?CertificateEligibility::participation($conn,$conference,(string)$in['user_id']):null;
            $id=self::issue($conn,$actor,$conference,(string)$person['id'],(string)$person['full_name'],(string)$in['certificate_type'],$template,$in['submission_id']??null,$in['session_id']??null,$context,[
                'basis'=>'manual_override','evidence'=>array_filter(['rule'=>$in['certificate_type'],'override_reason'=>$in['reason'],'automatic_rule_met'=>$rule['eligible']??null],static fn($v)=>$v!==null),
            ]);
            if($id===false)throw new \App\Core\ConflictError('This person already has a valid certificate of this type. Revoke or reissue it instead.');
            return ['id'=>$id,'message'=>'Certificate issued.'];
        });
    }

    /**
     * Corrects an issued certificate: the old one is revoked (its verification ID then reports "revoked, replaced")
     * and a new one with a new number and a new verification ID is issued for the same person and purpose.
     * Both steps are one transaction: either both happen or neither does.
     */
    public static function reissue(string $actor,string $conference,string $id,string $reason,?string $recipientName,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$id,$reason,$recipientName,$context):array{
            $old=$conn->first('SELECT c.recipient_user_id,c.certificate_type,c.template_id,c.submission_id,c.session_id,c.status,c.version,c.issuance_basis,c.eligibility_evidence,u.full_name AS current_name FROM certificates c JOIN users u ON u.id=c.recipient_user_id WHERE c.id=? AND c.conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
            if($old===null)throw new NotFoundError('This certificate does not exist.');
            if($old['status']!=='issued')throw new BadRequestError('Only a valid certificate can be reissued.');
            $conn->run("UPDATE certificates SET status='revoked',revoked_at=NOW(3),revoked_by=?,revoked_reason=? WHERE id=?",[$actor,'Replaced by a corrected certificate: '.$reason,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate.revoke','entityType'=>'certificates','entityId'=>$id,'newValues'=>['reason'=>$reason,'replaced'=>true],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
            $template=null;
            if($old['template_id']!==null){try{$template=self::template($conn,$conference,(string)$old['certificate_type'],(string)$old['template_id']);}catch(NotFoundError){$template=null;}}
            $template??=self::template($conn,$conference,(string)$old['certificate_type'],null);
            $evidence=is_string($old['eligibility_evidence']??null)?(json_decode($old['eligibility_evidence'],true)?:[]):(is_array($old['eligibility_evidence']??null)?$old['eligibility_evidence']:[]);
            $evidence['reissue_reason']=$reason;
            $name=trim((string)($recipientName??''))!==''?trim((string)$recipientName):(string)$old['current_name'];
            $new=self::issue($conn,$actor,$conference,(string)$old['recipient_user_id'],$name,(string)$old['certificate_type'],$template,$old['submission_id'],$old['session_id'],$context,[
                'version'=>(int)$old['version']+1,'replaces'=>$id,'basis'=>(string)$old['issuance_basis'],'evidence'=>$evidence,
            ]);
            if($new===false)throw new \App\Core\ConflictError('A valid certificate for this person and purpose already exists.');
            Notifications::notifyUser($conn,['userId'=>$old['recipient_user_id'],'conferenceId'=>$conference,'type'=>'certificate','title'=>'Your certificate was corrected','body'=>'A corrected certificate replaces the earlier one, which no longer verifies.','entityType'=>'certificates','entityId'=>$new]);
            return ['id'=>$new,'message'=>'A corrected certificate was issued; the old one is revoked.'];
        });
    }

    /** The version chain of one certificate and the audit entries about it (no tokens of other people). */
    public static function history(string $conference,string $id):array
    {
        $conn=Db::pool();
        $row=$conn->first('SELECT id,recipient_user_id,certificate_type,submission_id,session_id FROM certificates WHERE id=? AND conference_id=? LIMIT 1',[$id,$conference]);
        if($row===null)throw new NotFoundError('This certificate does not exist.');
        $versions=$conn->query(
            "SELECT c.id,c.certificate_number,c.version,c.status,c.issued_at,c.revoked_at,c.revoked_reason,c.issuance_basis,c.eligibility_evidence,
                    c.replaces_certificate_id,c.content_sha256 IS NOT NULL AS has_hash,c.recipient_name,i.full_name AS issued_by,rv.full_name AS revoked_by
             FROM certificates c LEFT JOIN users i ON i.id=c.issued_by LEFT JOIN users rv ON rv.id=c.revoked_by
             WHERE c.conference_id=? AND c.recipient_user_id=? AND c.certificate_type=? AND c.dedupe_key=CONCAT(IFNULL(?,'-'),'|',IFNULL(?,'-'))
             ORDER BY c.issued_at,c.version",
            [$conference,$row['recipient_user_id'],$row['certificate_type'],$row['submission_id'],$row['session_id']],
        );
        foreach($versions as &$v){$v['eligibility_evidence']=is_string($v['eligibility_evidence'])?json_decode($v['eligibility_evidence'],true):$v['eligibility_evidence'];$v['has_hash']=(bool)$v['has_hash'];}
        $ids=array_column($versions,'id');
        $events=$ids===[]?[]:$conn->query('SELECT a.action,a.new_values,a.occurred_at,u.full_name AS actor_name,a.entity_id FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id WHERE a.entity_type=\'certificates\' AND a.entity_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY a.occurred_at',$ids);
        foreach($events as &$e){$e['new_values']=is_string($e['new_values'])?json_decode($e['new_values'],true):$e['new_values'];}
        return ['versions'=>$versions,'events'=>$events];
    }

    public static function download(string $conference,string $id,string $user,bool $canManage):array
    {
        $row=Db::pool()->first('SELECT id,recipient_user_id,certificate_number,file_path,status FROM certificates WHERE id=? AND conference_id=? LIMIT 1',[$id,$conference]);
        if($row===null)throw new NotFoundError('This certificate does not exist.');
        $owner=(string)$row['recipient_user_id']===$user;
        if(!$owner&&!$canManage)throw new \App\Core\ForbiddenError('You do not have permission to download this certificate.');
        if($owner&&!$canManage&&Db::pool()->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' AND opens_at<=NOW(3) LIMIT 1",[$conference])===null)throw new \App\Core\ForbiddenError('Certificates have not been released yet.');
        return ['certificate_id'=>$row['id'],'storage_path'=>$row['file_path']??('certificates/'.$conference.'/'.$row['id'].'.pdf'),'filename'=>$row['certificate_number'].'.pdf'];
    }

    public static function publicFile(string $token):array
    {
        $row=Db::pool()->first("SELECT id,conference_id,certificate_number,file_path,status FROM certificates WHERE verification_token=? LIMIT 1",[$token]);
        if($row===null||$row['status']!=='issued'||Db::pool()->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' AND opens_at<=NOW(3) LIMIT 1",[$row['conference_id']])===null)throw new NotFoundError('This certificate is not available for download.');
        return ['certificate_id'=>$row['id'],'storage_path'=>$row['file_path']??('certificates/'.$row['conference_id'].'/'.$row['id'].'.pdf'),'filename'=>$row['certificate_number'].'.pdf'];
    }

    /** Regenerate a previously issued PDF when local storage was lost after a deployment. */
    public static function regenerate(string $certificateId):string
    {
        $conn=Db::pool();
        $row=$conn->first('SELECT c.id,c.conference_id,c.recipient_name,c.certificate_type,c.certificate_number,c.verification_token,c.issued_at,c.template_id,co.name,co.code,co.logo_path,co.primary_color FROM certificates c JOIN conferences co ON co.id=c.conference_id WHERE c.id=? LIMIT 1',[$certificateId]);
        if($row===null)throw new NotFoundError('This certificate does not exist.');
        $template=null;
        if($row['template_id']!==null){
            try{$template=self::template($conn,(string)$row['conference_id'],(string)$row['certificate_type'],(string)$row['template_id']);}
            catch(NotFoundError){$template=null;}
        }
        if($template===null)$template=self::template($conn,(string)$row['conference_id'],(string)$row['certificate_type'],null);
        $pdf=CertificatePdf::render((string)$row['recipient_name'],(string)$row['name'],(string)$row['certificate_type'],(string)$row['certificate_number'],(string)$row['verification_token'],$row['issued_at'],$row['logo_path']===null?null:(string)$row['logo_path'],$template['background_path']??null,$row['primary_color']===null?null:(string)$row['primary_color'],$template['layout']??['name'=>['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']],$template['signatories']??[]);
        $path='certificates/'.$row['conference_id'].'/'.$row['id'].'.pdf';
        Storage::driver()->put('private',$path,$pdf,'application/pdf');
        // The regenerated file has new bytes (creation time), so its hash is recorded again.
        $conn->run('UPDATE certificates SET file_path=?,content_sha256=? WHERE id=?',[$path,hash('sha256',$pdf),$certificateId]);
        return $pdf;
    }
}
