<?php

declare(strict_types=1);

namespace App\Modules\Registration;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Audience\Ticket;
use App\Modules\Submissions\DeadlineWindow;
use App\Support\Audit;
use App\Support\ConferenceEnded;
use App\Support\Crypto;

/**
 * The registration steps shared with sign-up (modules/registration/service.ts:
 * ensureAtLeastOneCategory, register, ensureAudienceMembership, registerInTransaction).
 */
final class RegistrationCore
{
    /** Authenticated category manager view (Node service listCategories). */
    public static function listCategories(string $conferenceId): array
    {
        $db = Db::pool();
        Db::tx(null, static fn (Connection $conn) => self::ensureAtLeastOneCategory($conn, $conferenceId));
        $rows = $db->query('SELECT id,code,name,description,is_active,display_order FROM registration_categories WHERE conference_id=? ORDER BY display_order,name', [$conferenceId]);
        foreach ($rows as &$row) {
            $fee = Fees::currentFeeFor($db, $row['id']);
            if ($fee !== null) {
                $fee['valid_until'] = self::iso($fee['valid_until']);
                unset($fee['id']);
            }
            $row['current_fee'] = $fee;
            $row['priced'] = Fees::categoryHasActiveFees($db, $row['id']);
        }
        unset($row);
        return ['categories' => $rows];
    }

    public static function createCategory(string $actor, string $conferenceId, array $input, array $ctx = []): array
    {
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $input, $ctx): array {
            try {
                $conn->run('INSERT INTO registration_categories (conference_id,code,name,description,is_active,display_order) VALUES (?,?,?,?,?,?)',
                    [$conferenceId, $input['code'], $input['name'], $input['description'] ?? null, $input['is_active'], $input['display_order']]);
            } catch (DbError $e) {
                if ($e->errno === 1062) throw new BadRequestError('A category with this code already exists.');
                throw $e;
            }
            $id = $conn->first('SELECT id FROM registration_categories WHERE conference_id=? AND code=? LIMIT 1', [$conferenceId, $input['code']])['id'] ?? null;
            if (!$id) throw new \RuntimeException('Could not create this category.');
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration_category.create','entityType'=>'registration_categories','entityId'=>$id,'newValues'=>$input,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
            return ['id'=>$id];
        });
    }

    public static function updateCategory(string $actor, string $conferenceId, string $categoryId, array $input, array $ctx = []): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conferenceId, $categoryId, $input, $ctx): void {
            $old = $conn->first('SELECT id,code,name,description,is_active,display_order FROM registration_categories WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE', [$categoryId,$conferenceId]);
            if ($old === null) throw new NotFoundError('This category does not exist.');
            try {
                $conn->run('UPDATE registration_categories SET code=?,name=?,description=?,is_active=?,display_order=? WHERE id=?',
                    [$input['code'],$input['name'],$input['description']??null,$input['is_active'],$input['display_order'],$categoryId]);
            } catch (DbError $e) {
                if ($e->errno === 1062) throw new BadRequestError('A category with this code already exists.');
                throw $e;
            }
            Audit::insert($conn, ['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'registration_category.update','entityType'=>'registration_categories','entityId'=>$categoryId,'oldValues'=>$old,'newValues'=>$input,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    /** Manual daily conference check-in, ported from registration/service.ts performCheckin. */
    public static function manualCheckin(string $actor,string $conferenceId,string $registrationId,?string $date,array $ctx): array
    {
        $registration=Db::pool()->first('SELECT r.id,r.conference_id,r.status,r.user_id,u.full_name,r.registration_number FROM registrations r JOIN users u ON u.id=r.user_id WHERE r.id=? LIMIT 1',[$registrationId]);
        if(!$registration)throw new NotFoundError('This registration does not exist.');
        return Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$registration,$date,$ctx):array{
            if($registration['conference_id']!==$conferenceId)throw new BadRequestError('This registration is for a different conference.');
            if($registration['status']==='cancelled')throw new BadRequestError('This registration has been cancelled.');
            if($registration['status']!=='confirmed')throw new BadRequestError('This registration is not confirmed yet.');
            $timezone=$c->first('SELECT timezone FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$conferenceId])['timezone']??null;
            if(!$timezone)throw new NotFoundError('This conference does not exist.');
            $attendanceDate=$date??\App\Support\Timezone::localDateKey($timezone);
            try{$c->run('INSERT INTO conference_attendance (conference_id,registration_id,user_id,attendance_date,method,checked_in_by) VALUES (?,?,?,?,?,?)',[$conferenceId,$registration['id'],$registration['user_id'],$attendanceDate,'manual',$actor]);}
            catch(DbError $e){if($e->errno===1062)throw new ConflictError('Already checked in today.');throw $e;}
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'attendance.check_in','entityType'=>'conference_attendance','entityId'=>$registration['id'],'newValues'=>['attendance_date'=>$attendanceDate,'method'=>'manual'],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
            return ['full_name'=>$registration['full_name'],'registration_number'=>$registration['registration_number']];
        });
    }

    /** Auto-creates a single "general" category the first time anyone looks to register. */
    public static function ensureAtLeastOneCategory(Connection $conn, string $conferenceId): void
    {
        if ($conn->query('SELECT 1 FROM registration_categories WHERE conference_id = ? LIMIT 1', [$conferenceId]) !== []) {
            return;
        }
        $conn->run(
            "INSERT INTO registration_categories (conference_id, code, name, description, is_active, display_order)
             VALUES (?, 'general', 'General', NULL, TRUE, 0)",
            [$conferenceId],
        );
    }

    /** Port of getPublicRegistrationOptions: a public view may lazily create the default category. */
    public static function publicOptions(string $conferenceId): ?array
    {
        $db=Db::pool();
        if(!$db->first("SELECT id FROM conferences WHERE id=? AND deleted_at IS NULL AND status<>'draft' LIMIT 1",[$conferenceId]))return null;
        Db::tx(null,static fn(Connection $c)=>self::ensureAtLeastOneCategory($c,$conferenceId));
        $window=DeadlineWindow::load($conferenceId,'registration');
        $rows=$db->query('SELECT id,name,description FROM registration_categories WHERE conference_id=? AND is_active=TRUE ORDER BY display_order,name',[$conferenceId]);
        $categories=[];
        foreach($rows as $row){
            $fee=Fees::currentFeeFor($db,$row['id']);
            if($fee!==null){$date=$fee['valid_until'];$fee['valid_until']=$date instanceof \DateTimeInterface?$date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z'):(string)$date;}
            $categories[]=['id'=>$row['id'],'name'=>$row['name'],'description'=>$row['description'],'current_fee'=>$fee,'priced'=>Fees::categoryHasActiveFees($db,$row['id'])];
        }
        return ['open'=>DeadlineWindow::isOpen($window),'opens_at'=>self::iso($window['opens_at']??null),'closes_at'=>self::iso($window['closes_at']??null),'categories'=>$categories];
    }

    private static function iso(mixed $value):?string
    {
        if($value===null)return null;
        if($value instanceof \DateTimeInterface)return \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z');
        try{return (new \DateTimeImmutable((string)$value,new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s.v\\Z');}catch(\Throwable){return null;}
    }

    public static function register(string $conferenceId, string $userId, string $categoryId, array $ctx = []): array
    {
        return Db::tx($userId, static fn (Connection $conn) => self::registerInTransaction($conn, $conferenceId, $userId, $categoryId, $ctx));
    }

    /** Gives the Audience role, active at once; never reactivates a removed membership. True when created. */
    public static function ensureAudienceMembership(Connection $conn, string $conferenceId, string $userId, array $ctx = [], string $source = 'registration'): bool
    {
        $result = $conn->run(
            "INSERT IGNORE INTO conference_members (conference_id, user_id, role_code, status, added_by)
             VALUES (?, ?, 'attendee', 'active', ?)",
            [$conferenceId, $userId, $userId],
        );
        $created = $result->affectedRows > 0;
        if ($created) {
            Audit::insert($conn, [
                'actorUserId' => $userId,
                'conferenceId' => $conferenceId,
                'action' => 'member.audience_granted',
                'entityType' => 'users',
                'entityId' => $userId,
                'newValues' => ['role_code' => 'attendee', 'status' => 'active', 'source' => $source],
                'ipAddress' => $ctx['ipAddress'] ?? null,
                'userAgent' => $ctx['userAgent'] ?? null,
            ]);
        }
        return $created;
    }

    /**
     * @return array{id: string, registration_number: string, status: string, amount_due: int|float, currency: string}
     */
    public static function registerInTransaction(Connection $conn, string $conferenceId, string $userId, string $categoryId, array $ctx = []): array
    {
        ConferenceEnded::assertNotEnded($conn, $conferenceId);
        $window = DeadlineWindow::load($conferenceId, 'registration');
        if (!DeadlineWindow::isOpen($window)) {
            throw new ConflictError('Registration is not open right now.');
        }

        self::ensureAtLeastOneCategory($conn, $conferenceId);
        $category = $conn->query(
            'SELECT id FROM registration_categories WHERE id = ? AND conference_id = ? AND is_active = TRUE LIMIT 1',
            [$categoryId, $conferenceId],
        );
        if ($category === []) {
            throw new BadRequestError('Choose a valid, active registration category.');
        }

        $conference = $conn->first(
            'SELECT co.code, cs.registration_requires_payment, cs.default_currency
             FROM conferences co JOIN conference_settings cs ON cs.conference_id = co.id
             WHERE co.id = ? AND co.deleted_at IS NULL LIMIT 1',
            [$conferenceId],
        );
        if ($conference === null) {
            throw new NotFoundError('This conference does not exist.');
        }

        $conn->run(
            "INSERT INTO conference_counters (conference_id, counter_key, current_value) VALUES (?, 'registration', 0)
             ON DUPLICATE KEY UPDATE conference_id = conference_id",
            [$conferenceId],
        );
        $counter = $conn->first(
            "SELECT current_value FROM conference_counters WHERE conference_id = ? AND counter_key = 'registration' FOR UPDATE",
            [$conferenceId],
        );
        $next = (int) ($counter['current_value'] ?? 0) + 1;
        $conn->run("UPDATE conference_counters SET current_value = ? WHERE conference_id = ? AND counter_key = 'registration'", [$next, $conferenceId]);
        $registrationNumber = $conference['code'] . '-R' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        $price = Fees::priceForNewRegistration($conn, $categoryId, (string) $conference['default_currency']);
        $status = ($price['amount'] > 0 || $conference['registration_requires_payment']) ? 'pending' : 'confirmed';
        $qrToken = Crypto::generateUrlSafeToken(48);

        try {
            $conn->run(
                'INSERT INTO registrations
                   (conference_id, user_id, category_id, fee_id, registration_number, status, amount_due, currency, qr_token, confirmed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' . ($status === 'confirmed' ? 'NOW(3)' : 'NULL') . ')',
                [$conferenceId, $userId, $categoryId, $price['feeId'], $registrationNumber, $status, $price['amount'], $price['currency'], $qrToken],
            );
        } catch (DbError $e) {
            if ($e->errno === 1062) {
                throw new ConflictError('You already have an active registration for this conference.');
            }
            throw $e;
        }

        $id = (string) $conn->first('SELECT id FROM registrations WHERE registration_number = ? LIMIT 1', [$registrationNumber])['id'];

        Audit::insert($conn, [
            'actorUserId' => $userId,
            'conferenceId' => $conferenceId,
            'action' => 'registration.create',
            'entityType' => 'registrations',
            'entityId' => $id,
            'newValues' => ['category_id' => $categoryId, 'status' => $status, 'fee_id' => $price['feeId'], 'amount_due' => $price['amount'], 'currency' => $price['currency']],
            'ipAddress' => $ctx['ipAddress'] ?? null,
            'userAgent' => $ctx['userAgent'] ?? null,
        ]);
        self::ensureAudienceMembership($conn, $conferenceId, $userId, $ctx);
        Ticket::queueTicketEmail($conn, $conferenceId, $userId);
        return ['id' => $id, 'registration_number' => $registrationNumber, 'status' => $status, 'amount_due' => $price['amount'], 'currency' => $price['currency']];
    }
}
