<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\BadRequestError;
use App\Core\DbError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;

final class AdminPlatformRoles
{
    public static function grantAdmin(string $actor, string $email, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $email, $context): void {
            $user = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1 FOR UPDATE', [$email]);
            if ($user === null) {
                throw new NotFoundError('No account exists for that email yet.');
            }
            $target = $user['id'];
            if (self::hasRole($conn, $target, 'admin')) {
                return;
            }
            $conn->run("INSERT INTO platform_user_roles (user_id, role_code, granted_by) VALUES (?, 'admin', ?)", [$target, $actor]);
            self::audit($conn, $actor, $target, 'admin.grant', ['newValues' => ['email' => $email]] + $context);
        });
    }

    public static function revokeAdmin(string $actor, string $target, array $context): void
    {
        if ($actor === $target) {
            throw new BadRequestError('You cannot remove your own administrator access.');
        }
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            self::lockRoles($conn);
            if (!self::hasRole($conn, $target, 'admin')) {
                throw new NotFoundError('This user is not an administrator.');
            }
            if (!self::otherActive($conn, $target, 'admin')) {
                throw new BadRequestError('This is the last active administrator — appoint another admin first.');
            }
            if (self::hasRole($conn, $target, 'super_admin') && !self::otherActive($conn, $target, 'super_admin')) {
                throw new BadRequestError('This is the last active super administrator — make someone else a super administrator first.');
            }
            $conn->run("DELETE FROM platform_user_roles WHERE user_id = ? AND role_code IN ('admin', 'super_admin')", [$target]);
            self::audit($conn, $actor, $target, 'admin.revoke', $context);
        });
    }

    public static function grantSuperAdmin(string $actor, string $target, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            self::lockRoles($conn);
            if (!self::hasRole($conn, $target, 'admin')) {
                throw new BadRequestError('Make this person an administrator first.');
            }
            $exists = $conn->first("SELECT 1 FROM platform_user_roles WHERE role_code = 'super_admin' LIMIT 1") !== null;
            $grantees = !$exists && $target !== $actor ? [$target, $actor] : [$target];
            foreach ($grantees as $grantee) {
                if (self::hasRole($conn, $grantee, 'super_admin')) {
                    continue;
                }
                try {
                    $conn->run("INSERT INTO platform_user_roles (user_id, role_code, granted_by) VALUES (?, 'super_admin', ?)", [$grantee, $actor]);
                } catch (DbError $exception) {
                    if ($exception->errno !== 1452) {
                        throw $exception;
                    }
                    throw new BadRequestError('The super administrator role is not set up in the database yet (run database/07_super_admin.sql).');
                }
            }
            self::audit($conn, $actor, $target, 'super_admin.grant', ['newValues' => ['granted_to' => $grantees]] + $context);
        });
    }

    public static function revokeSuperAdmin(string $actor, string $target, array $context): void
    {
        if ($actor === $target) {
            throw new BadRequestError('You cannot remove your own super administrator access.');
        }
        Db::tx($actor, static function (Connection $conn) use ($actor, $target, $context): void {
            self::lockRoles($conn);
            if (!self::hasRole($conn, $target, 'super_admin')) {
                throw new NotFoundError('This person is not a super administrator.');
            }
            if (!self::otherActive($conn, $target, 'super_admin')) {
                throw new BadRequestError('This is the last active super administrator.');
            }
            $conn->run("DELETE FROM platform_user_roles WHERE user_id = ? AND role_code = 'super_admin'", [$target]);
            self::audit($conn, $actor, $target, 'super_admin.revoke', $context);
        });
    }

    private static function lockRoles(Connection $conn): void
    {
        $conn->query("SELECT user_id FROM platform_user_roles WHERE role_code IN ('admin', 'super_admin') ORDER BY user_id, role_code FOR UPDATE");
    }

    private static function hasRole(Connection $conn, string $target, string $role): bool
    {
        return $conn->first('SELECT 1 FROM platform_user_roles WHERE user_id = ? AND role_code = ? LIMIT 1', [$target, $role]) !== null;
    }

    private static function otherActive(Connection $conn, string $target, string $role): bool
    {
        return $conn->first(
            "SELECT 1 FROM platform_user_roles r JOIN users u ON u.id = r.user_id
             WHERE r.role_code = ? AND u.status = 'active' AND u.id <> ? LIMIT 1",
            [$role, $target],
        ) !== null;
    }

    private static function audit(Connection $conn, string $actor, string $target, string $action, array $context): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'action' => $action, 'entityType' => 'platform_user_roles', 'entityId' => $target,
        ] + $context);
    }
}
