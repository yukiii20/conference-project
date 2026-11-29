<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

/** Registration price windows and their audit history, matching registration/fees.service.ts. */
final class RegistrationFeeService
{
    public static function list(string $conferenceId): array
    {
        return Db::query(
            'SELECT f.id,f.category_id,f.fee_type,f.amount,f.currency,f.valid_from,f.valid_until,f.is_active
             FROM registration_fees f JOIN registration_categories c ON c.id=f.category_id
             WHERE c.conference_id=? ORDER BY c.display_order,c.name,f.valid_from',
            [$conferenceId],
        );
    }

    private static function assertCategory(Connection $conn, string $conferenceId, string $categoryId): void
    {
        if ($conn->first('SELECT 1 FROM registration_categories WHERE id=? AND conference_id=? LIMIT 1', [$categoryId, $conferenceId]) === null) {
            throw new NotFoundError('This category does not exist.');
        }
    }

    /** @return array<string,mixed> */
    private static function load(Connection $conn, string $conferenceId, string $feeId): array
    {
        $fee = $conn->first(
            'SELECT f.id,f.category_id,f.fee_type,f.amount,f.currency,f.valid_from,f.valid_until,f.is_active
             FROM registration_fees f JOIN registration_categories c ON c.id=f.category_id
             WHERE f.id=? AND c.conference_id=? LIMIT 1 FOR UPDATE',
            [$feeId, $conferenceId],
        );
        if ($fee === null) throw new NotFoundError('This price does not exist.');
        return $fee;
    }

    private static function triggerConflict(\Throwable $error): never
    {
        if ($error instanceof DbError && $error->isSignal()) throw new ConflictError($error->sqlMessage);
        throw $error;
    }

    /** @return array{id:string} */
    public static function create(string $actor, string $conferenceId, string $categoryId, array $input, array $ctx): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $categoryId, $input, $ctx): array {
            self::assertCategory($conn, $conferenceId, $categoryId);
            $id = Crypto::uuid();
            try {
                $conn->run(
                    'INSERT INTO registration_fees (id,category_id,fee_type,amount,currency,valid_from,valid_until,is_active) VALUES (?,?,?,?,?,?,?,?)',
                    [$id, $categoryId, $input['fee_type'], $input['amount'], $input['currency'], $input['valid_from'], $input['valid_until'], $input['is_active']],
                );
            } catch (\Throwable $error) {
                self::triggerConflict($error);
            }
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration_fee.create','entityType'=>'registration_fees','entityId'=>$id,
                'newValues'=>['category_id'=>$categoryId]+$input]+$ctx);
            return ['id'=>$id];
        });
    }

    public static function update(string $actor, string $conferenceId, string $feeId, array $input, array $ctx): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $feeId, $input, $ctx): void {
            $current = self::load($conn, $conferenceId, $feeId);
            try {
                $conn->run('UPDATE registration_fees SET fee_type=?,amount=?,currency=?,valid_from=?,valid_until=?,is_active=? WHERE id=?',
                    [$input['fee_type'],$input['amount'],$input['currency'],$input['valid_from'],$input['valid_until'],$input['is_active'],$feeId]);
            } catch (\Throwable $error) {
                self::triggerConflict($error);
            }
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration_fee.update','entityType'=>'registration_fees','entityId'=>$feeId,
                'oldValues'=>$current,'newValues'=>$input]+$ctx);
        });
    }

    /** @return array{deactivated:bool} */
    public static function delete(string $actor, string $conferenceId, string $feeId, array $ctx): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $feeId, $ctx): array {
            $current = self::load($conn, $conferenceId, $feeId);
            $used = $conn->first('SELECT 1 FROM registrations WHERE fee_id=? LIMIT 1', [$feeId]) !== null;
            if ($used) {
                $conn->run('UPDATE registration_fees SET is_active=FALSE WHERE id=?', [$feeId]);
            } else {
                $conn->run('DELETE FROM registration_fees WHERE id=?', [$feeId]);
            }
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,
                'action'=>$used?'registration_fee.deactivate':'registration_fee.delete','entityType'=>'registration_fees','entityId'=>$feeId,'oldValues'=>$current]+$ctx);
            return ['deactivated'=>$used];
        });
    }
}
