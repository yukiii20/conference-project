<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\ConflictError;
use App\Core\Env;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\Notifications;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/** Self-service cancellation and organiser registration lifecycle actions. */
final class RegistrationLifecycleService
{
    public static function cancelSelf(string $conferenceId,string $userId,array $ctx): void
    {
        Db::tx($userId,static function(Connection $conn)use($conferenceId,$userId,$ctx):void{
            $row=$conn->first("SELECT id,status FROM registrations WHERE conference_id=? AND user_id=? AND status<>'cancelled' ORDER BY registered_at DESC LIMIT 1 FOR UPDATE",[$conferenceId,$userId]);
            if($row===null)throw new NotFoundError('You do not have an active registration for this conference.');
            $conn->run("UPDATE registrations SET status='cancelled',cancelled_at=NOW(3) WHERE id=?",[$row['id']]);
            Audit::insert($conn,['actorUserId'=>$userId,'conferenceId'=>$conferenceId,'action'=>'registration.cancel','entityType'=>'registrations','entityId'=>$row['id'],'oldValues'=>['status'=>$row['status']],...$ctx]);
        });
    }

    public static function confirm(string $actor,string $conferenceId,string $registrationId,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$registrationId,$ctx):void{
            $row=self::loadForAdmin($conn,$conferenceId,$registrationId);
            if($row['status']!=='pending')throw new ConflictError('Only a pending registration can be confirmed.');
            $conn->run("UPDATE registrations SET status='confirmed',confirmed_at=NOW(3),rejection_reason=NULL,rejected_at=NULL,rejected_by=NULL WHERE id=?",[$registrationId]);
            Notifications::notifyUser($conn,['userId'=>$row['user_id'],'conferenceId'=>$conferenceId,'type'=>'payment','title'=>'Your registration is confirmed','body'=>'Your registration has been confirmed by the organisers.']);
            self::queueConfirmationEmail($conn,$conferenceId,$registrationId);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration.confirm','entityType'=>'registrations','entityId'=>$registrationId,
                'oldValues'=>['status'=>$row['status']],'newValues'=>['status'=>'confirmed'],...$ctx]);
        });
    }

    public static function cancelByAdmin(string $actor,string $conferenceId,string $registrationId,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$conferenceId,$registrationId,$ctx):void{
            $row=self::loadForAdmin($conn,$conferenceId,$registrationId);
            if($row['status']==='cancelled')throw new ConflictError('This registration is already cancelled.');
            $conn->run("UPDATE registrations SET status='cancelled',cancelled_at=NOW(3) WHERE id=?",[$registrationId]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration.admin_cancel','entityType'=>'registrations','entityId'=>$registrationId,
                'oldValues'=>['status'=>$row['status']],'newValues'=>['status'=>'cancelled'],...$ctx]);
        });
    }

    private static function loadForAdmin(Connection $conn,string $conferenceId,string $registrationId): array
    {
        $row=$conn->first('SELECT r.id,r.status,r.user_id,u.full_name,u.email FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.id=? AND r.conference_id=? LIMIT 1 FOR UPDATE',[$registrationId,$conferenceId]);
        if($row===null)throw new NotFoundError('This registration does not exist.');
        return $row;
    }

    private static function queueConfirmationEmail(Connection $conn,string $conferenceId,string $registrationId): void
    {
        $row=$conn->first('SELECT r.user_id,r.registration_number,rc.name category_name,u.full_name,u.email,c.code conference_code,c.name conference_name,c.slug,c.start_date,c.end_date
            FROM registrations r JOIN registration_categories rc ON rc.id=r.category_id JOIN users u ON u.id=r.user_id JOIN conferences c ON c.id=r.conference_id WHERE r.id=? LIMIT 1',[$registrationId]);
        if($row===null)return;
        $start=self::dateKey($row['start_date']);$end=self::dateKey($row['end_date']);
        $expires=(int)floor(microtime(true))+180*24*60*60;
        $signature=rtrim(strtr(base64_encode(hash_hmac('sha256',"ticket-qr:$registrationId:$expires",(string)Env::get('SESSION_SECRET'),true)),'+/','-_'),'=');
        $data=['full_name'=>$row['full_name'],'conference_code'=>$row['conference_code'],'conference_name'=>$row['conference_name'],'conference_dates'=>$start===$end?$start:"$start to $end",
            'registration_number'=>$row['registration_number'],'category_name'=>$row['category_name'],'ticket_url'=>(string)Env::get('APP_URL').'/c/'.$row['slug'].'/ticket',
            'qr_image_url'=>(string)Env::get('APP_URL')."/api/conferences/$conferenceId/registrations/$registrationId/ticket-qr.png?expires=$expires&sig=".rawurlencode($signature)];
        $template=$conn->first('SELECT subject FROM email_templates WHERE template_key=? AND (conference_id=? OR conference_id IS NULL) ORDER BY conference_id IS NULL LIMIT 1',['registration_confirmed',$conferenceId]);
        $subject=EmailQueue::render((string)($template['subject']??'[{{conference_code}}] Registration confirmed - ticket {{registration_number}}'),$data);
        EmailQueue::queue($conn,['userId'=>$row['user_id'],'conferenceId'=>$conferenceId,'recipientEmail'=>$row['email'],'templateKey'=>'registration_confirmed','subject'=>$subject,
            'templateData'=>$data,'entityType'=>'registrations','entityId'=>$registrationId]);
    }

    private static function dateKey(mixed $value): string
    {
        if($value instanceof \DateTimeInterface)return $value->format('Y-m-d');
        return substr((string)$value,0,10);
    }

    public static function signedQr(string $conferenceId,string $registrationId,mixed $expires,mixed $signature): string
    {
        $exp=\App\Core\JsNumber::from($expires);
        if(!is_finite($exp)||floor($exp)!==$exp||!is_string($signature)||(int)$exp*1000<\App\Support\Crypto::nowMs())throw new NotFoundError('This link has expired.');
        $expected=rtrim(strtr(base64_encode(hash_hmac('sha256',"ticket-qr:$registrationId:".(string)(int)$exp,(string)Env::get('SESSION_SECRET'),true)),'+/','-_'),'=');
        if(!hash_equals($expected,$signature))throw new NotFoundError('Not found.');
        $row=Db::pool()->first("SELECT qr_token,ticket_revoked_at FROM registrations WHERE id=? AND conference_id=? AND status='confirmed' LIMIT 1",[$registrationId,$conferenceId]);
        $token=$row['qr_token']??null;
        if(!$token)throw new NotFoundError('This ticket is not confirmed.');
        // A revoked ticket has no QR image (the e-mailed link stops working too).
        if($row['ticket_revoked_at']!==null)throw new \App\Core\AppError(410,'This ticket has been revoked. Ask the registration desk.',null,'ticket_revoked');
        return self::ticketQr($token);
    }

    public static function ownerQr(string $conferenceId, string $userId): string
    {
        $row = Db::pool()->first(
            "SELECT qr_token, ticket_revoked_at FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed'
             ORDER BY registered_at DESC LIMIT 1",
            [$conferenceId, $userId],
        );
        $token = $row['qr_token'] ?? null;
        if (!$token) {
            throw new NotFoundError('Your QR ticket is available once your registration is confirmed.');
        }
        if ($row['ticket_revoked_at'] !== null) {
            throw new \App\Core\AppError(410, 'Your ticket has been revoked. Please contact the registration desk.', null, 'ticket_revoked');
        }
        return self::ticketQr($token);
    }

    private static function ticketQr(string $token): string
    {
        $options=new QROptions(['outputInterface'=>QRGdImagePNG::class,'outputBase64'=>false,'scale'=>5,'quietzoneSize'=>2]);
        $png=(new QRCode($options))->render((string)Env::get('APP_URL').'/checkin/'.$token);
        $source=imagecreatefromstring($png);
        if($source===false)throw new \RuntimeException('Could not render the ticket QR code.');
        $image=imagecreatetruecolor(320,320);imagecopyresized($image,$source,0,0,0,0,320,320,imagesx($source),imagesy($source));
        ob_start();imagepng($image);$result=ob_get_clean();imagedestroy($source);imagedestroy($image);
        return (string)$result;
    }
}
