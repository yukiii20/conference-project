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
            'participation'=>$conn->query("SELECT DISTINCT r.user_id,u.full_name FROM registrations r JOIN users u ON u.id=r.user_id JOIN conference_settings cs ON cs.conference_id=r.conference_id WHERE r.conference_id=? AND r.status='confirmed' AND EXISTS(SELECT 1 FROM conference_attendance ca WHERE ca.registration_id=r.id) AND (cs.certificate_min_sessions IS NULL OR (SELECT COUNT(*) FROM session_attendance sa WHERE sa.user_id=r.user_id AND sa.conference_id=r.conference_id)>=cs.certificate_min_sessions)",[$conference]),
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

    private static function issue(Connection $conn,string $actor,string $conference,string $recipient,string $name,string $type,?array $template,?string $submission,?string $session,array $context):bool
    {
        $event=$conn->first('SELECT id,name,code,primary_color,logo_path FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conference]);
        if($event===null)throw new NotFoundError('This conference does not exist.');
        $conn->run("INSERT INTO conference_counters(conference_id,counter_key,current_value) VALUES(?,'certificate',0) ON DUPLICATE KEY UPDATE conference_id=conference_id",[$conference]);
        $counter=$conn->first("SELECT current_value FROM conference_counters WHERE conference_id=? AND counter_key='certificate' FOR UPDATE",[$conference]);
        $next=(int)($counter['current_value']??0)+1;
        $conn->run("UPDATE conference_counters SET current_value=? WHERE conference_id=? AND counter_key='certificate'",[$next,$conference]);
        $number=(string)$event['code'].'-C'.str_pad((string)$next,4,'0',STR_PAD_LEFT);
        $id=Crypto::uuid();$token=Crypto::generateUrlSafeToken(32);
        try{$conn->run('INSERT INTO certificates(id,conference_id,recipient_user_id,recipient_name,certificate_type,template_id,submission_id,session_id,certificate_number,verification_token,issued_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$id,$conference,$recipient,$name,$type,$template['id']??null,$submission,$session,$number,$token,$actor]);}
        catch(DbError $e){if($e->errno===1062)return false;throw $e;}
        $signatories=$template['signatories']??[];
        $background=$template['background_path']??null;
        $pdf=CertificatePdf::render($name,(string)$event['name'],$type,$number,$token,new \DateTimeImmutable('now',new \DateTimeZone('UTC')),$event['logo_path']===null?null:(string)$event['logo_path'],$background===null?null:(string)$background,$event['primary_color']===null?null:(string)$event['primary_color'],$template['layout']??['name'=>['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']],is_array($signatories)?$signatories:[]);
        $path='certificates/'.$conference.'/'.$id.'.pdf';
        Storage::driver()->put('private',$path,$pdf,'application/pdf');
        $conn->run('UPDATE certificates SET file_path=? WHERE id=?',[$path,$id]);

        if($conn->first("SELECT 1 AS released FROM conference_deadlines WHERE conference_id=? AND deadline_type='certificate_release' AND opens_at<=NOW(3) LIMIT 1",[$conference])!==null){self::notifyReady($conn,$conference,$id);}
        Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate.issue','entityType'=>'certificates','entityId'=>$id,'newValues'=>['certificate_type'=>$type,'recipient_user_id'=>$recipient],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        return true;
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
            foreach($recipients as $r){if(self::issue($conn,$actor,$conference,(string)$r['user_id'],(string)$r['full_name'],$type,$template,$r['submission_id']??null,$r['session_id']??null,$context))$issued++;else $skipped++;}
            return ['issued'=>$issued,'skipped'=>$skipped];
        });
    }

    /** @return array{issued:int,skipped:int} */
    public static function bestPaper(string $actor,string $conference,string $submissionId,?string $templateId,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$submissionId,$templateId,$context):array{
            if($conn->first('SELECT id FROM submissions WHERE id=? AND conference_id=? LIMIT 1',[$submissionId,$conference])===null)throw new NotFoundError('This submission does not exist.');
            $authors=$conn->query('SELECT user_id,full_name FROM submission_authors WHERE submission_id=? AND user_id IS NOT NULL',[$submissionId]);$template=self::template($conn,$conference,'best_paper',$templateId);$issued=0;$skipped=0;
            foreach($authors as $author){if(self::issue($conn,$actor,$conference,(string)$author['user_id'],(string)$author['full_name'],'best_paper',$template,$submissionId,null,$context))$issued++;else $skipped++;}
            return ['issued'=>$issued,'skipped'=>$skipped];
        });
    }

    /** @return array{issued:bool} */
    public static function speaker(string $actor,string $conference,string $speakerId,?string $templateId,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$speakerId,$templateId,$context):array{
            $speaker=$conn->first('SELECT user_id,full_name FROM conference_speakers WHERE id=? AND conference_id=? LIMIT 1',[$speakerId,$conference]);
            if($speaker===null)throw new NotFoundError('This speaker does not exist.');
            if($speaker['user_id']===null)throw new BadRequestError('This speaker has no linked account to issue a certificate to.');
            $template=self::template($conn,$conference,'speaker',$templateId);$issued=self::issue($conn,$actor,$conference,(string)$speaker['user_id'],(string)$speaker['full_name'],'speaker',$template,null,null,$context);
            return ['issued'=>$issued];
        });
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
        $conn->run('UPDATE certificates SET file_path=? WHERE id=?',[$path,$certificateId]);
        return $pdf;
    }
}
