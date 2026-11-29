<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Notifications;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class RegistrationReceiptService
{
    private const MAX=5*1024*1024;

    public static function upload(string $user,string $conferenceId,mixed $file,array $fields,array $ctx): void
    {
        $amount=isset($fields['amount'])&&is_numeric($fields['amount'])?(float)$fields['amount']:null;
        if($amount===null||$amount<0||$amount>9999999999)throw new BadRequestError('Enter the amount you paid.',['amount'=>'Enter the amount you paid.']);
        $paid=(string)($fields['paid_on']??'');
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$paid,new \DateTimeZone('UTC'));
        $dateErrors=\DateTimeImmutable::getLastErrors();
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$paid)||!$date||($dateErrors!==false&&($dateErrors['warning_count']||$dateErrors['error_count'])))throw new BadRequestError('Enter the payment date.',['paid_on'=>'Enter the payment date.']);
        if($paid>(new \DateTimeImmutable('+1 day',new \DateTimeZone('UTC')))->format('Y-m-d'))throw new BadRequestError('The payment date cannot be in the future.',['paid_on'=>'The payment date cannot be in the future.']);
        $reference=\App\Modules\Archive\ArchiveService::plainText((string)($fields['reference']??''));
        if($reference===''||mb_strlen($reference)>120)throw new BadRequestError($reference===''?'Enter the payment reference or transaction ID.':'Keep the reference to 120 characters or fewer.',['reference'=>$reference===''?'Enter the payment reference or transaction ID.':'Keep the reference to 120 characters or fewer.']);
        if(!$file instanceof UploadedFile||!$file->isValid())throw new BadRequestError('Choose your receipt file.',['file'=>'Choose your receipt file.']);
        if($file->getSize()>self::MAX)throw new BadRequestError('The receipt must be 5 MB or smaller.',['file'=>'The receipt must be 5 MB or smaller.']);
        $bytes=$file->getContent();$mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext=match($mime){'image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf',default=>null};
        if($ext===null)throw new BadRequestError('Upload a JPG, PNG or PDF file.',['file'=>'Upload a JPG, PNG or PDF file.']);
        $conn=Db::pool();$reg=$conn->first("SELECT id FROM registrations WHERE conference_id=? AND user_id=? AND status<>'cancelled' ORDER BY registered_at DESC LIMIT 1",[$conferenceId,$user]);
        if(!$reg)throw new NotFoundError('You are not registered for this conference.');
        $key='conferences/'.$conferenceId.'/receipts/'.$reg['id'].'/receipt-'.substr(Crypto::uuid(),0,8).'.'.$ext;
        $storage=Storage::driver();$storage->put('private',$key,$bytes);$old=null;
        $base=pathinfo($file->getClientOriginalName(),PATHINFO_FILENAME);
        $name=preg_replace('/[^\p{L}\p{N} ._-]/u','',$base)??'';$name=mb_substr(trim($name),0,120);$name=($name?:'receipt').'.'.$ext;
        try{Db::tx($user,static function(Connection $c)use($user,$conferenceId,$reg,$key,$name,$mime,$amount,$paid,$reference,$ctx,&$old):void{
            $row=$c->first('SELECT status,receipt_path,rejected_at FROM registrations WHERE id=? FOR UPDATE',[$reg['id']]);
            if(!$row||$row['status']!=='pending')throw new ConflictError('Only a registration that is waiting for payment needs a receipt.');
            $old=$row['receipt_path'];
            $c->run('UPDATE registrations SET receipt_path=?,receipt_original_name=?,receipt_mime_type=?,receipt_amount=?,receipt_paid_on=?,receipt_reference=?,receipt_uploaded_at=NOW(3),rejection_reason=NULL,rejected_at=NULL,rejected_by=NULL WHERE id=?',[$key,$name,$mime,number_format($amount,2,'.',''),$paid,$reference,$reg['id']]);
            Audit::insert($c,['actorUserId'=>$user,'conferenceId'=>$conferenceId,'action'=>$row['rejected_at']?'registration.receipt_reupload':'registration.receipt_upload','entityType'=>'registrations','entityId'=>$reg['id'],'newValues'=>['amount'=>$amount,'paid_on'=>$paid,'reference'=>$reference,'mime_type'=>$mime],...$ctx]);
        });}catch(\Throwable $e){$storage->delete('private',$key);throw $e;}
        if($old)$storage->delete('private',$old);
    }

    public static function mine(string $conferenceId,string $user): \Symfony\Component\HttpFoundation\Response
    {
        $row=Db::pool()->first("SELECT receipt_path,receipt_original_name,receipt_mime_type FROM registrations WHERE conference_id=? AND user_id=? AND status<>'cancelled' ORDER BY registered_at DESC LIMIT 1",[$conferenceId,$user]);
        return self::send($row);
    }

    public static function organiser(string $conferenceId,string $registrationId): \Symfony\Component\HttpFoundation\Response
    {
        return self::send(Db::pool()->first('SELECT receipt_path,receipt_original_name,receipt_mime_type FROM registrations WHERE id=? AND conference_id=? LIMIT 1',[$registrationId,$conferenceId]));
    }

    private static function send(?array $row): \Symfony\Component\HttpFoundation\Response
    {
        if(!$row||!$row['receipt_path'])throw new NotFoundError('There is no receipt for this registration.');
        return FileSend::sendPrivateFile($row['receipt_path'],$row['receipt_original_name']??'receipt',$row['receipt_mime_type']??'application/octet-stream','inline');
    }

    public static function reject(string $actor,string $conferenceId,string $registrationId,string $reason,array $ctx): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$registrationId,$reason,$ctx):void{
            $reg=$c->first('SELECT id,user_id,status,receipt_path,rejected_at FROM registrations WHERE id=? AND conference_id=? FOR UPDATE',[$registrationId,$conferenceId]);
            if(!$reg)throw new NotFoundError('This registration does not exist.');
            if($reg['status']!=='pending'||!$reg['receipt_path']||$reg['rejected_at'])throw new ConflictError('Only a receipt that is waiting for confirmation can be rejected.');
            $c->run('UPDATE registrations SET rejection_reason=?,rejected_at=NOW(3),rejected_by=? WHERE id=?',[$reason,$actor,$registrationId]);
            $row=$c->first('SELECT r.registration_number,rc.name category_name,u.full_name,u.email,c.code conference_code,c.name conference_name,c.slug,c.start_date,c.end_date FROM registrations r JOIN registration_categories rc ON rc.id=r.category_id JOIN users u ON u.id=r.user_id JOIN conferences c ON c.id=r.conference_id WHERE r.id=?',[$registrationId]);
            Notifications::notifyUser($c,['userId'=>$reg['user_id'],'conferenceId'=>$conferenceId,'type'=>'payment','title'=>'Your payment receipt needs attention','body'=>"The organisers could not confirm your registration: $reason",'linkPath'=>'/c/'.$row['slug'].'#registration']);
            $start=substr((string)$row['start_date'],0,10);$end=substr((string)$row['end_date'],0,10);
            $data=['full_name'=>$row['full_name'],'conference_code'=>$row['conference_code'],'conference_name'=>$row['conference_name'],'conference_dates'=>$start===$end?$start:"$start to $end",'registration_number'=>$row['registration_number'],'category_name'=>$row['category_name'],'reason'=>$reason,'registration_url'=>(string)\App\Core\Env::get('APP_URL').'/c/'.$row['slug'].'#registration'];
            $fallback='[{{conference_code}}] Your payment receipt needs attention';
            $template=$c->first('SELECT subject FROM email_templates WHERE template_key=? AND (conference_id=? OR conference_id IS NULL) ORDER BY conference_id IS NULL LIMIT 1',['registration_rejected',$conferenceId]);
            EmailQueue::queue($c,['userId'=>$reg['user_id'],'conferenceId'=>$conferenceId,'recipientEmail'=>$row['email'],'templateKey'=>'registration_rejected','subject'=>EmailQueue::render((string)($template['subject']??$fallback),$data),'templateData'=>$data,'entityType'=>'registrations','entityId'=>$registrationId]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration.reject','entityType'=>'registrations','entityId'=>$registrationId,'newValues'=>['reason'=>$reason],...$ctx]);
        });
    }
}
