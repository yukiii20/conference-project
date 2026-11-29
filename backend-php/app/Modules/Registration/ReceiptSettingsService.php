<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Storage\FileSend;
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
}
