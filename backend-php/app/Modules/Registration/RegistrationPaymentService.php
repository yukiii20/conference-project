<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\Notifications;

/** Manual payment operations ported from registration/fees.service.ts. */
final class RegistrationPaymentService
{
    public static function list(string $conferenceId, string $registrationId): array
    {
        $db = Db::pool();
        $registration = $db->first('SELECT amount_due,currency FROM registrations WHERE id=? AND conference_id=? LIMIT 1', [$registrationId, $conferenceId]);
        if ($registration === null) throw new NotFoundError('This registration does not exist.');
        $payments = $db->query(
            'SELECT p.id,p.amount,p.currency,p.method,p.provider_reference,p.status,p.failure_reason,p.refunded_amount,
                    u.full_name AS recorded_by_name,p.paid_at,p.created_at
             FROM payments p LEFT JOIN users u ON u.id=p.recorded_by
             WHERE p.registration_id=? AND p.conference_id=? ORDER BY p.created_at DESC',
            [$registrationId, $conferenceId],
        );
        return [
            'payments' => $payments,
            'amount_due' => $registration['amount_due'],
            'amount_paid' => self::amountPaid($db, $registrationId),
            'currency' => $registration['currency'],
        ];
    }

    public static function record(string $actor, string $conferenceId, string $registrationId, array $input, array $ctx): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $registrationId, $input, $ctx): array {
            $registration = self::loadRegistration($conn, $conferenceId, $registrationId);
            if ($registration['status'] === 'cancelled') throw new ConflictError('This registration was cancelled; a payment cannot be recorded against it.');

            $id = \App\Support\Crypto::uuid();
            $paidAt = $input['paid_at'] ?? \App\Support\Crypto::now();
            $conn->run(
                "INSERT INTO payments (id,conference_id,registration_id,amount,currency,method,provider,provider_reference,status,recorded_by,verified_at,paid_at)
                 VALUES (?,?,?,?,?,?,'manual',?,'successful',?,NOW(3),?)",
                [$id,$conferenceId,$registrationId,$input['amount'],$registration['currency'],$input['method'],$input['reference']??null,$actor,$paidAt],
            );
            $paid = self::amountPaid($conn, $registrationId);
            $confirmed = $registration['status'] === 'pending' && $paid >= (float) $registration['amount_due'];
            if ($confirmed) $conn->run("UPDATE registrations SET status='confirmed',confirmed_at=NOW(3) WHERE id=?", [$registrationId]);

            EmailQueue::queue($conn, [
                'userId'=>$registration['user_id'],'conferenceId'=>$conferenceId,'recipientEmail'=>$registration['email'],
                'templateKey'=>'payment_received','subject'=>'[{{conference_code}}] Payment received',
                'templateData'=>[
                    'full_name'=>$registration['full_name'],'amount'=>number_format((float)$input['amount'],2,'.',''),
                    'currency'=>$registration['currency'],'registration_number'=>$registration['registration_number'],
                ],'entityType'=>'payments','entityId'=>$id,
            ]);
            Notifications::notifyUser($conn, [
                'userId'=>$registration['user_id'],'conferenceId'=>$conferenceId,'type'=>'payment',
                'title'=>$confirmed?'Payment received - your registration is confirmed':'Payment received',
                'body'=>'We recorded your payment of '.number_format((float)$input['amount'],2,'.','').' '.$registration['currency'].'.',
            ]);
            Audit::insert($conn, [
                'actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'payment.record','entityType'=>'payments','entityId'=>$id,
                'newValues'=>['registration_id'=>$registrationId,'amount'=>$input['amount'],'method'=>$input['method'],'reference'=>$input['reference']??null,'auto_confirmed'=>$confirmed],
                ...$ctx,
            ]);
            return ['id'=>$id,'amount_paid'=>$paid,'confirmed'=>$confirmed];
        });
    }

    public static function void(string $actor,string $conferenceId,string $registrationId,string $paymentId,string $reason,array $ctx): void
    {
        Db::tx($actor, static function(Connection $conn) use($actor,$conferenceId,$registrationId,$paymentId,$reason,$ctx): void {
            self::loadRegistration($conn,$conferenceId,$registrationId);
            $payment=$conn->first('SELECT id,status,amount FROM payments WHERE id=? AND registration_id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$paymentId,$registrationId,$conferenceId]);
            if($payment===null)throw new NotFoundError('This payment does not exist.');
            if($payment['status']!=='successful')throw new ConflictError('Only a successful payment can be voided.');
            $conn->run("UPDATE payments SET status='cancelled',failure_reason=? WHERE id=?",[$reason,$paymentId]);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'payment.void','entityType'=>'payments','entityId'=>$paymentId,
                'oldValues'=>['status'=>$payment['status'],'amount'=>$payment['amount']],'newValues'=>['status'=>'cancelled','reason'=>$reason],...$ctx]);
        });
    }

    public static function waive(string $actor,string $conferenceId,string $registrationId,string $reason,array $ctx): void
    {
        Db::tx($actor, static function(Connection $conn) use($actor,$conferenceId,$registrationId,$reason,$ctx): void {
            $registration=self::loadRegistration($conn,$conferenceId,$registrationId);
            if($registration['status']==='cancelled')throw new ConflictError('This registration was cancelled.');
            if((float)$registration['amount_due']===0.0&&$registration['status']==='confirmed')throw new BadRequestError('Nothing is owed on this registration.');
            $conn->run("UPDATE registrations SET amount_due=0,waiver_reason=?,waived_by=?,status=IF(status='pending','confirmed',status),confirmed_at=IF(status='confirmed' AND confirmed_at IS NULL,NOW(3),confirmed_at) WHERE id=?",[$reason,$actor,$registrationId]);
            Notifications::notifyUser($conn,['userId'=>$registration['user_id'],'conferenceId'=>$conferenceId,'type'=>'payment','title'=>'Your registration fee was waived',
                'body'=>$registration['status']==='pending'?'Your registration is now confirmed.':'Nothing further is owed.']);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration.waive','entityType'=>'registrations','entityId'=>$registrationId,
                'oldValues'=>['amount_due'=>$registration['amount_due'],'status'=>$registration['status']],'newValues'=>['amount_due'=>0,'waiver_reason'=>$reason],...$ctx]);
        });
    }

    private static function loadRegistration(Connection $conn,string $conferenceId,string $registrationId): array
    {
        $row=$conn->first('SELECT r.id,r.status,r.user_id,r.registration_number,r.amount_due,r.currency,u.full_name,u.email FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.id=? AND r.conference_id=? LIMIT 1 FOR UPDATE',[$registrationId,$conferenceId]);
        if($row===null)throw new NotFoundError('This registration does not exist.');
        return $row;
    }

    private static function amountPaid(Connection $conn,string $registrationId): int|float
    {
        return Fees::num($conn->first("SELECT COALESCE(SUM(amount-refunded_amount),0) AS paid FROM payments WHERE registration_id=? AND status='successful'",[$registrationId])['paid']??0);
    }
}
