<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Crypto;
use App\Support\Audit;

final class ReceiptSettingsService
{
    public static function get(string $conferenceId): array
    {
        $row=Db::pool()->first('SELECT payment_instructions,payment_qr_path FROM conference_settings WHERE conference_id=? LIMIT 1',[$conferenceId]);
        return ['payment_instructions'=>$row['payment_instructions']??null,'has_qr'=>!empty($row['payment_qr_path'])];
    }

    public static function publicInfo(string $conferenceId): array
    {
        if(Db::pool()->first("SELECT 1 FROM conferences WHERE id=? AND deleted_at IS NULL AND status<>'draft' LIMIT 1",[$conferenceId])===null)throw new NotFoundError('Conference not found.');
        return self::get($conferenceId);
    }

    public static function save(string $actor,string $conferenceId,?string $instructions,array $ctx): void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$instructions,$ctx):void{
            $c->run('INSERT INTO conference_settings (conference_id,payment_instructions) VALUES (?,?) ON DUPLICATE KEY UPDATE payment_instructions=VALUES(payment_instructions)',[$conferenceId,$instructions]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'payment_settings.update','entityType'=>'conference_settings','entityId'=>$conferenceId,'newValues'=>['payment_instructions_length'=>mb_strlen($instructions??'')],...$ctx]);
        });
    }

    public static function qr(string $conferenceId): \Symfony\Component\HttpFoundation\Response
    {
        $row=Db::pool()->first('SELECT payment_qr_path FROM conference_settings WHERE conference_id=? LIMIT 1',[$conferenceId]);
        if(empty($row['payment_qr_path']))throw new NotFoundError('There is no payment QR image.');
        $key=(string)$row['payment_qr_path'];
        return FileSend::sendPrivateFile($key,'payment-qr.'.(str_ends_with($key,'.png')?'png':'jpg'),str_ends_with($key,'.png')?'image/png':'image/jpeg','inline');
    }

    public static function uploadQr(string $actor,string $conferenceId,mixed $file,array $ctx): void
    {
        if(!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile||!$file->isValid())throw new \App\Core\BadRequestError('Choose an image to upload.',['file'=>'Choose an image to upload.']);
        if($file->getSize()>2*1024*1024)throw new \App\Core\BadRequestError('The image must be 2 MB or smaller.',['file'=>'The image must be 2 MB or smaller.']);
        $bytes=$file->getContent();$mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext=match($mime){'image/png'=>'png','image/jpeg'=>'jpg',default=>null};
        if($ext===null)throw new \App\Core\BadRequestError('Upload a PNG or JPG image.',['file'=>'Upload a PNG or JPG image.']);
        $key="conferences/$conferenceId/payment/payment-qr-v1-".substr(Crypto::uuid(),0,8).".$ext";
        $storage=Storage::driver();$storage->put('private',$key,$bytes);
        $old=null;
        try{Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$key,$file,$ctx,&$old):void{
            $row=$c->first('SELECT payment_qr_path FROM conference_settings WHERE conference_id=? LIMIT 1 FOR UPDATE',[$conferenceId]);$old=$row['payment_qr_path']??null;
            $c->run('INSERT INTO conference_settings (conference_id,payment_qr_path) VALUES (?,?) ON DUPLICATE KEY UPDATE payment_qr_path=VALUES(payment_qr_path)',[$conferenceId,$key]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'payment_settings.upload_qr','entityType'=>'conference_settings','entityId'=>$conferenceId,'newValues'=>['size_bytes'=>$file->getSize()],...$ctx]);
        });}catch(\Throwable $e){$storage->delete('private',$key);throw $e;}
        if($old)$storage->delete('private',$old);
    }

    public static function removeQr(string $actor,string $conferenceId,array $ctx): void
    {
        $old=null;Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$ctx,&$old):void{
            $row=$c->first('SELECT payment_qr_path FROM conference_settings WHERE conference_id=? LIMIT 1 FOR UPDATE',[$conferenceId]);$old=$row['payment_qr_path']??null;
            if(!$old)throw new NotFoundError('There is no payment QR image.');
            $c->run('UPDATE conference_settings SET payment_qr_path=NULL WHERE conference_id=?',[$conferenceId]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'payment_settings.remove_qr','entityType'=>'conference_settings','entityId'=>$conferenceId,...$ctx]);
        });Storage::driver()->delete('private',$old);
    }
}
