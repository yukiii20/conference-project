<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\BadRequestError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\Crypto;

/** Platform-admin account lifecycle operations, kept separate from the read-only user API. */
final class AdminUserMutationRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $admin = Guards::admin();

        $router->post('/users/:id/suspend', $admin, static function (Req $req) {
            self::lockAccount($req->user->id, $req->params['id'], 'suspended', 'user.suspend', 'suspend', Audit::context($req));
            return Res::json(['message' => 'User suspended.']);
        });
        $router->post('/users/:id/deactivate', $admin, static function (Req $req) {
            self::lockAccount($req->user->id, $req->params['id'], 'deactivated', 'user.deactivate', 'deactivate', Audit::context($req));
            return Res::json(['message' => 'User deactivated.']);
        });
        $router->post('/users/:id/reactivate', $admin, static function (Req $req) {
            self::reactivate($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'User reactivated.']);
        });
        $router->post('/users/:id/unlock', $admin, static function (Req $req) {
            self::unlock($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'User unlocked.']);
        });
        $router->post('/users/:id/reset-password', $admin, static function (Req $req) {
            self::resetPassword($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'A password reset link has been sent to this user.']);
        });
        $router->post('/users/:id/anonymize', $admin, static function (Req $req) {
            self::anonymize($req->user->id, $req->params['id'], Audit::context($req));
            return Res::json(['message' => 'User anonymised.']);
        });

        return $router;
    }

    private static function resetPassword(string $actor, string $target, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            $user = $conn->first('SELECT id, email, full_name, status FROM users WHERE id = ? LIMIT 1 FOR UPDATE', [$target]);
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }
            if ($user['status'] !== 'active') {
                throw new BadRequestError('This account is not active.');
            }
            AuthService::issuePasswordReset($conn, $user);
            Audit::insert($conn, [
                'actorUserId' => $actor, 'action' => 'user.admin_reset_password', 'entityType' => 'users', 'entityId' => $target,
            ] + $context);
        });
    }

    private static function anonymize(string $actor, string $target, array $context): void
    {
        if ($actor === $target) {
            throw new BadRequestError('You cannot anonymise your own account.');
        }
        $photo = Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): ?string {
            $user = $conn->first(
                'SELECT id, full_name, email, phone, institution, department, position, country, orcid, bio, photo_path, status
                 FROM users WHERE id = ? LIMIT 1 FOR UPDATE',
                [$target],
            );
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }
            if ($conn->first("SELECT 1 FROM platform_user_roles WHERE user_id = ? AND role_code = 'admin' LIMIT 1", [$target]) !== null) {
                throw new BadRequestError('An administrator account cannot be anonymised — remove admin access first.');
            }
            $email = 'anon+' . substr(Crypto::generateToken(), 0, 16) . '@anonymized.invalid';
            $conn->run(
                "UPDATE users SET full_name = 'Anonymised user', email = ?, phone = NULL, institution = NULL,
                    department = NULL, position = NULL, country = NULL, orcid = NULL, bio = NULL, photo_path = NULL,
                    status = 'deactivated', anonymized_at = NOW(3) WHERE id = ?",
                [$email, $target],
            );
            $conn->run('UPDATE auth_sessions SET revoked_at = NOW(3) WHERE user_id = ? AND revoked_at IS NULL', [$target]);
            Audit::insert($conn, [
                'actorUserId' => $actor, 'action' => 'user.anonymize', 'entityType' => 'users', 'entityId' => $target,
                'oldValues' => $user,
            ] + $context);
            return is_string($user['photo_path']) ? $user['photo_path'] : null;
        });
        // Clearing photo_path left the picture itself publicly served at /files/public/<key> (a URL earlier API answers
        // exposed). Only the user's own uploaded avatar is deleted, after the commit (code review audit, CR-12).
        if ($photo !== null && str_starts_with($photo, 'avatars/' . $target . '/') && !str_contains($photo, '..')) {
            try {
                \App\Storage\Storage::driver()->delete('public', $photo);
                \App\Storage\AvatarThumbnail::deleteFor($photo);
            } catch (\Throwable $e) {
                \App\Support\Log::error('Anonymised user photo could not be deleted', $e);
            }
        }
    }

    /** @param 'suspended'|'deactivated' $status @param 'user.suspend'|'user.deactivate' $action @param 'suspend'|'deactivate' $verb */
    private static function lockAccount(string $actor, string $target, string $status, string $action, string $verb, array $context): void
    {
        if ($target === $actor) {
            throw new BadRequestError("You cannot {$verb} your own account.");
        }

        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $status, $action, $context): void {
            $user = $conn->first('SELECT id,status FROM users WHERE id=? LIMIT 1 FOR UPDATE', [$target]);
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }

            $isAdmin = $conn->first("SELECT 1 AS found FROM platform_user_roles WHERE user_id=? AND role_code='admin' LIMIT 1", [$target]) !== null;
            if ($isAdmin && !AuthService::isSuperAdmin($actor)) {
                throw new ForbiddenError('Only a super administrator can lock another administrator account.');
            }
            if ($isAdmin) {
                $isTargetSuper = $conn->first("SELECT 1 AS found FROM platform_user_roles WHERE user_id=? AND role_code='super_admin' LIMIT 1", [$target]) !== null;
                if ($isTargetSuper) {
                    $others = $conn->first("SELECT COUNT(*) AS count FROM platform_user_roles r JOIN users u ON u.id=r.user_id WHERE r.role_code='super_admin' AND u.status='active' AND u.id<>?", [$target]);
                    if ((int) ($others['count'] ?? 0) === 0) {
                        throw new BadRequestError('This is the last active super administrator — make someone else a super administrator first.');
                    }
                }
                $others = $conn->first("SELECT COUNT(*) AS count FROM platform_user_roles r JOIN users u ON u.id=r.user_id WHERE r.role_code='admin' AND u.status='active' AND u.id<>?", [$target]);
                if ((int) ($others['count'] ?? 0) === 0) {
                    throw new BadRequestError('This is the last active administrator — appoint another admin first.');
                }
            }

            $conn->run('UPDATE users SET status=? WHERE id=?', [$status, $target]);
            $conn->run('UPDATE auth_sessions SET revoked_at=NOW(3) WHERE user_id=? AND revoked_at IS NULL', [$target]);
            Audit::insert($conn, [
                'actorUserId' => $actor,
                'action' => $action,
                'entityType' => 'users',
                'entityId' => $target,
                'oldValues' => ['status' => $user['status']],
                'newValues' => ['status' => $status],
                'ipAddress' => $context['ipAddress'] ?? null,
                'userAgent' => $context['userAgent'] ?? null,
            ]);
        });
    }

    private static function reactivate(string $actor, string $target, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            $user = $conn->first('SELECT id,status FROM users WHERE id=? LIMIT 1 FOR UPDATE', [$target]);
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }
            // The same rule as lockAccount: otherwise any administrator could undo a super administrator's suspension
            // of another administrator (code review audit, CR-13).
            $isAdmin = $conn->first("SELECT 1 AS found FROM platform_user_roles WHERE user_id=? AND role_code='admin' LIMIT 1", [$target]) !== null;
            if ($isAdmin && $target !== $actor && !AuthService::isSuperAdmin($actor)) {
                throw new ForbiddenError('Only a super administrator can reactivate another administrator account.');
            }
            $conn->run("UPDATE users SET status='active',failed_login_count=0,locked_until=NULL WHERE id=?", [$target]);
            Audit::insert($conn, [
                'actorUserId' => $actor,
                'action' => 'user.reactivate',
                'entityType' => 'users',
                'entityId' => $target,
                'oldValues' => ['status' => $user['status']],
                'newValues' => ['status' => 'active'],
                'ipAddress' => $context['ipAddress'] ?? null,
                'userAgent' => $context['userAgent'] ?? null,
            ]);
        });
    }

    private static function unlock(string $actor, string $target, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            $user = $conn->first('SELECT id,failed_login_count,locked_until FROM users WHERE id=? LIMIT 1 FOR UPDATE', [$target]);
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }
            $conn->run('UPDATE users SET failed_login_count=0,locked_until=NULL WHERE id=?', [$target]);
            Audit::insert($conn, [
                'actorUserId' => $actor,
                'action' => 'user.unlock',
                'entityType' => 'users',
                'entityId' => $target,
                'oldValues' => ['failed_login_count' => $user['failed_login_count'], 'locked_until' => $user['locked_until']],
                'newValues' => ['failed_login_count' => 0, 'locked_until' => null],
                'ipAddress' => $context['ipAddress'] ?? null,
                'userAgent' => $context['userAgent'] ?? null,
            ]);
        });
    }
}
