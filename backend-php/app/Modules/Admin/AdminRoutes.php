<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Db\Db;
use App\Core\NotFoundError;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthValidation;
use App\Support\Audit;
use App\Support\Timezone;
use App\Validation\Z;
use App\Validation\Payload;

/** Platform admin conference and audit endpoints. */
final class AdminRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $admin = Guards::admin();
        $router->get('/dashboard', $admin, static fn () => Res::json(AdminDashboard::get()));
        $auditFilters = Validate::query(Z::object([
            'actor' => Z::string()->trim()->uuid()->optional(),
            'conference' => Z::string()->trim()->uuid()->optional(),
            'action' => Z::string()->trim()->max(80)->optional(),
            'from' => Z::string()->trim()->optional(),
            'to' => Z::string()->trim()->optional(),
            'page' => Z::coerceNumber()->int()->min(1)->default(1),
        ]));
        $router->get('/audit-log', $admin, $auditFilters, static fn (Req $req) =>
            Res::json(AdminAuditLog::list($req->query)));
        $router->get('/audit-log/export.csv', $admin, $auditFilters, static fn (Req $req) =>
            Res::send(AdminAuditLog::export($req->query), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="audit-log.csv"',
            ]));
        $router->post('/conferences/:id/archive', $admin, static function (Req $req) {
            AdminConferenceLifecycle::archive($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'Conference archived.']);
        });
        $router->post('/conferences/:id/restore', $admin, static function (Req $req) {
            AdminConferenceLifecycle::restore($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'Conference restored.']);
        });
        $createConference = Z::object([
            'name' => Z::string()->trim()->min(3, 'Name must be at least 3 characters.')->max(300),
            'short_name' => Z::string()->trim()->min(2, 'Short name must be at least 2 characters.')->max(50),
            'code' => Z::string()->trim()->toUpperCase()->regex('/^[A-Z0-9]{2,20}$/D', 'Use 2-20 uppercase letters or numbers.'),
            'slug' => Z::string()->trim()->toLowerCase()->min(2)->max(80)
                ->regex('/^[a-z0-9]+(-[a-z0-9]+)*$/D', 'Use lowercase letters, numbers, and hyphens.'),
            'start_date' => Z::string()->min(1, 'Start date is required.')
                ->refine(\App\Modules\Conferences\ManageValidation::isCalendarDate(...), 'Enter the start date as YYYY-MM-DD.'),
            'end_date' => Z::string()->min(1, 'End date is required.')
                ->refine(\App\Modules\Conferences\ManageValidation::isCalendarDate(...), 'Enter the end date as YYYY-MM-DD.'),
            'city' => Z::string()->trim()->max(120)->optional()->nullable(),
            'country' => Z::string()->trim()->toUpperCase()->length(2, 'Use a 2-letter country code, e.g. NP.'),
            // An unknown zone used to be stored (the check below fell back silently), after which every date calculation
            // for the conference threw (attendance, reports, e-mails). Code review audit, CR-14.
            'timezone' => Z::string()->trim()->min(1)->max(60)->default('Asia/Kathmandu')
                ->refine(static fn (string $zone): bool => in_array($zone, \DateTimeZone::listIdentifiers(), true), 'Choose a valid time zone, e.g. Asia/Kathmandu.'),
        ])->superRefine(static function (array $data, Payload $payload): void {
            try {
                $today = Timezone::localDateKey($data['timezone']);
            } catch (\Exception) {
                $today = Timezone::localDateKey('Asia/Kathmandu');
            }
            if (strcmp($data['start_date'], $today) < 0) {
                $payload->issues[] = ['code' => 'custom', 'message' => 'Start date cannot be before today.', 'path' => ['start_date'], 'continue' => true];
            }
            if (strcmp($data['end_date'], $data['start_date']) < 0) {
                $payload->issues[] = ['code' => 'custom', 'message' => 'End date must be on or after the start date.', 'path' => ['end_date'], 'continue' => true];
            }
        });
        $router->post('/conferences', $admin, Validate::body($createConference), static fn (Req $req) =>
            Res::json(AdminConferenceLifecycle::create($req->user->id, $req->body, Audit::context($req)), 201));
        $router->post('/conferences/:id/publish', $admin, static function (Req $req) {
            AdminConferenceLifecycle::setPublished($req->user->id, $req->params['id'], true, Audit::context($req));
            return Res::json(['message' => 'Conference published.']);
        });
        $router->post('/conferences/:id/unpublish', $admin, static function (Req $req) {
            AdminConferenceLifecycle::setPublished($req->user->id, $req->params['id'], false, Audit::context($req));
            return Res::json(['message' => 'Conference unpublished.']);
        });
        $router->post('/conferences/:id/convenor', $admin, Validate::body(Z::object([
            'email' => AuthValidation::email(),
        ])), static function (Req $req) {
            AdminConvenors::appoint($req->user->id, $req->params['id'], $req->body, false, Audit::context($req));
            return Res::json(['message' => 'Convenor appointed.']);
        });
        $router->post('/conferences/:id/convenor-invite', $admin, RateLimit::emailTrigger(), Validate::body(Z::object([
            'full_name' => AuthValidation::name(), 'email' => AuthValidation::email(), 'phone' => AuthValidation::phone(),
        ])), static fn (Req $req) => Res::json(
            AdminConvenors::appoint($req->user->id, $req->params['id'], $req->body, true, Audit::context($req)),
        ));
        $conferenceFilters = ValidateAdminQuery::conferenceFilters();
        $router->get('/conferences', $admin, $conferenceFilters, static function (Req $req) {
            $conditions = [($req->query['archived'] ?? null) === 'true' ? 'c.deleted_at IS NOT NULL' : 'c.deleted_at IS NULL'];
            $params = [];
            if (isset($req->query['query']) && $req->query['query'] !== '') {
                $escaped = str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $req->query['query']);
                $pattern = '%' . $escaped . '%';
                $conditions[] = "(c.name LIKE ? ESCAPE '\\\\' OR c.code LIKE ? ESCAPE '\\\\' OR c.slug LIKE ? ESCAPE '\\\\')";
                array_push($params, $pattern, $pattern, $pattern);
            }
            if (isset($req->query['status'])) { $conditions[] = 'c.status=?'; $params[] = $req->query['status']; }
            $rows = Db::query("SELECT c.id,c.name,c.code,c.slug,c.short_name,c.start_date,c.end_date,c.status,c.deleted_at,u.id AS convenor_id,u.full_name AS convenor_name,u.email AS convenor_email
                FROM conferences c LEFT JOIN conference_members cm ON cm.conference_id=c.id AND cm.role_code='convenor' AND cm.status='active'
                LEFT JOIN users u ON u.id=cm.user_id WHERE " . implode(' AND ', $conditions) . ' ORDER BY c.created_at DESC', $params);
            $submissionCounts = Db::query('SELECT conference_id,COUNT(*) AS n FROM submissions GROUP BY conference_id');
            $registrationCounts = Db::query("SELECT conference_id,COUNT(*) AS n FROM registrations WHERE status<>'cancelled' GROUP BY conference_id");
            $submissions = []; foreach ($submissionCounts as $row) $submissions[(string)$row['conference_id']] = (int)$row['n'];
            $registrations = []; foreach ($registrationCounts as $row) $registrations[(string)$row['conference_id']] = (int)$row['n'];
            foreach ($rows as &$row) { $id=(string)$row['id']; $row['submission_count']=$submissions[$id]??0; $row['registration_count']=$registrations[$id]??0; }
            unset($row);
            return Res::json(['conferences'=>$rows]);
        });
        $router->get('/conferences/:id/stats', $admin, static function (Req $req) {
            $conference = $req->params['id'];
            if (Db::pool()->first('SELECT id FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1', [$conference]) === null) {
                throw new NotFoundError('This conference does not exist.');
            }
            return Res::json([
                'submissions_by_status'=>Db::query('SELECT status,COUNT(*) AS count FROM submissions WHERE conference_id=? AND deleted_at IS NULL GROUP BY status', [$conference]),
                'registrations_by_status'=>Db::query('SELECT status,COUNT(*) AS count FROM registrations WHERE conference_id=? GROUP BY status', [$conference]),
                'members_by_role'=>Db::query("SELECT role_code,COUNT(*) AS count FROM conference_members WHERE conference_id=? AND status='active' GROUP BY role_code", [$conference]),
            ]);
        });
        $router->get('/admins', $admin, static function () {
            $rows = Db::query("SELECT u.id,u.full_name,u.email,u.status,pur.granted_at,
                    EXISTS(SELECT 1 FROM platform_user_roles s WHERE s.user_id=u.id AND s.role_code='super_admin') AS is_super_admin
                FROM platform_user_roles pur JOIN users u ON u.id=pur.user_id
                WHERE pur.role_code='admin' ORDER BY u.full_name");
            foreach ($rows as &$row) $row['is_super_admin'] = (bool) $row['is_super_admin'];
            unset($row);
            return Res::json(['admins'=>$rows]);
        });
        $superAdmin = Guards::superAdmin();
        $router->post('/admins', $superAdmin, Validate::body(Z::object(['email' => AuthValidation::email()])), static function (Req $req) {
            AdminPlatformRoles::grantAdmin($req->user->id, $req->body['email'], Audit::context($req));
            return Res::json(['message' => 'Administrator access granted.']);
        });
        $router->delete('/admins/:id', $superAdmin, static function (Req $req) {
            AdminPlatformRoles::revokeAdmin($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'Administrator access removed.']);
        });
        $router->post('/admins/:id/super', $superAdmin, static function (Req $req) {
            AdminPlatformRoles::grantSuperAdmin($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'Super administrator access granted.']);
        });
        $router->delete('/admins/:id/super', $superAdmin, static function (Req $req) {
            AdminPlatformRoles::revokeSuperAdmin($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'Super administrator access removed.']);
        });
        $router->post('/conferences/:id/view-as', $admin, static function (Req $req) {
            $conference=Db::pool()->first('SELECT id,slug FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$req->params['id']]);
            if($conference===null) throw new NotFoundError('This conference does not exist.');
            Db::tx($req->user->id,static function(\App\Db\Connection $conn)use($req):void{
                Audit::insert($conn,['actorUserId'=>$req->user->id,'conferenceId'=>$req->params['id'],'action'=>'conference.view_as_admin','entityType'=>'conferences','entityId'=>$req->params['id'],'ipAddress'=>$req->ip,'userAgent'=>$req->header('user-agent')]);
            });
            return Res::json(['slug'=>$conference['slug']]);
        });
        return $router;
    }
}

/** Query schema wrapper kept local to this read-only admin slice. */
final class ValidateAdminQuery
{
    public static function conferenceFilters(): \Closure
    {
        return Validate::query(Z::object([
            'query'=>Z::string()->trim()->max(200)->optional(),
            'status'=>Z::enum(['draft','registration_open','submission_open','under_review','scheduling','published','ongoing','completed','closed'])->optional(),
            'archived'=>Z::enum(['true','false'])->optional(),
        ]));
    }

}
