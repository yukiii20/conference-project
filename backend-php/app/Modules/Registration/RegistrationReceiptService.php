<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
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
}
