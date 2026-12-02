<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\AuthValidation;
use App\Support\Audit;

/**
 * Operator-only (CLI) provisioning of the platform Super Admin and its recovery.
 *
 * There is deliberately no HTTP route for this: the first Super Admin of a fresh database is
 * created from a terminal on the server (`php artisan cms:create-super-admin`), and a lost admin
 * password is reset the same way (`php artisan cms:reset-admin-password`). Passwords are typed
 * at a hidden prompt, checked against the normal sign-up policy, stored only as bcrypt hashes
 * and never logged; each action writes an audit_logs entry without the password.
 */
final class SuperAdminProvisioner
{
    /** bcrypt silently ignores bytes beyond 72. */
    public const MAX_PASSWORD_BYTES = 72;

    /** @return list<string> human-readable policy problems; empty when acceptable */
    public static function passwordProblems(string $password, string $email): array
    {
        $problems = [];
        $result = AuthValidation::password()->safeParse($password);
        if (!$result['success']) {
            foreach ($result['issues'] as $issue) {
                $problems[] = (string) $issue['message'];
            }
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            $problems[] = 'Password must be at most ' . self::MAX_PASSWORD_BYTES . ' bytes.';
        }
        if (mb_strlen($password) < 12) {
            $problems[] = 'An administrator password needs at least 12 characters.';
        }
        $local = strtolower((string) strstr($email, '@', true));
        if ($local !== '' && str_contains(strtolower($password), $local)) {
            $problems[] = 'Password must not contain the email name.';
        }
        return $problems;
    }

    public static function normaliseEmail(string $email): string
    {
        $result = AuthValidation::email()->safeParse($email);
        if (!$result['success']) {
            throw new BadRequestError('Enter a valid email address.');
        }
        return (string) $result['data'];
    }

    /**
     * Creates a new active, verified account holding the platform `admin` and `super_admin` roles.
     * Refuses an address that already has an account (use $promoteExisting for that) and, unless
     * $allowAdditional, refuses when an active Super Admin already exists.
     *
     * @return array{userId: string, created: bool}
     */
    public static function create(string $email, string $fullName, ?string $password, bool $promoteExisting, bool $allowAdditional): array
    {
        $email = self::normaliseEmail($email);
        $fullName = trim($fullName);
        if ($fullName === '' || mb_strlen($fullName) > 200) {
            throw new BadRequestError('Full name must be 1-200 characters.');
        }
        return Db::tx(null, static function (Connection $conn) use ($email, $fullName, $password, $promoteExisting, $allowAdditional): array {
            // Serialise concurrent provisioning runs on the role table.
            $conn->query("SELECT user_id FROM platform_user_roles WHERE role_code IN ('admin','super_admin') FOR UPDATE");
            $roles = $conn->query("SELECT code FROM roles WHERE code IN ('admin','super_admin')");
            if (count($roles) !== 2) {
                throw new BadRequestError('The admin / super_admin roles are missing: import the reference data first.');
            }
            $activeSupers = (int) $conn->first(
                "SELECT COUNT(*) AS n FROM platform_user_roles r JOIN users u ON u.id = r.user_id WHERE r.role_code = 'super_admin' AND u.status = 'active'",
            )['n'];
            if ($activeSupers > 0 && !$allowAdditional) {
                throw new ConflictError('An active Super Admin already exists. Add more from the Super Admin dashboard, or pass --additional.');
            }

            $existing = $conn->first('SELECT id, status FROM users WHERE email = ? LIMIT 1 FOR UPDATE', [$email]);
            $created = false;
            if ($existing !== null) {
                if (!$promoteExisting) {
                    throw new ConflictError('An account with that email already exists. Pass --existing to grant it Super Admin without changing its password.');
                }
                if ($existing['status'] !== 'active') {
                    throw new BadRequestError('That account is not active.');
                }
                $userId = (string) $existing['id'];
            } else {
                if ($password === null) {
                    throw new BadRequestError('A password is required for a new account.');
                }
                $problems = self::passwordProblems($password, $email);
                if ($problems !== []) {
                    throw new BadRequestError(implode(' ', $problems));
                }
                $conn->run(
                    'INSERT INTO users (email, password_hash, full_name, email_verified_at) VALUES (?, ?, ?, NOW(3))',
                    [$email, AuthService::hashPassword($password), $fullName],
                );
                $userId = (string) $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$email])['id'];
                $created = true;
            }

            foreach (['admin', 'super_admin'] as $role) {
                $conn->run(
                    'INSERT INTO platform_user_roles (user_id, role_code, granted_by) SELECT ?, ?, NULL FROM DUAL
                     WHERE NOT EXISTS (SELECT 1 FROM platform_user_roles WHERE user_id = ? AND role_code = ?)',
                    [$userId, $role, $userId, $role],
                );
            }
            Audit::insert($conn, [
                'actorUserId' => null,
                'action' => 'super_admin.provision',
                'entityType' => 'user',
                'entityId' => $userId,
                'newValues' => ['email' => $email, 'via' => 'cli', 'account_created' => $created],
                'ipAddress' => null,
                'userAgent' => 'artisan cms:create-super-admin',
            ]);
            return ['userId' => $userId, 'created' => $created];
        });
    }

    /**
     * Recovery: sets a new password for a platform administrator, clears any lockout and revokes
     * every existing session of that account.
     */
    public static function resetPassword(string $email, string $password): string
    {
        $email = self::normaliseEmail($email);
        $problems = self::passwordProblems($password, $email);
        if ($problems !== []) {
            throw new BadRequestError(implode(' ', $problems));
        }
        return Db::tx(null, static function (Connection $conn) use ($email, $password): string {
            $user = $conn->first('SELECT id, status FROM users WHERE email = ? LIMIT 1 FOR UPDATE', [$email]);
            if ($user === null) {
                throw new NotFoundError('No account exists for that email.');
            }
            // A suspended or deactivated administrator stays that way: reactivation is a
            // deliberate decision for another Super Admin, not a side effect of recovery.
            if ($user['status'] !== 'active') {
                throw new BadRequestError('That account is not active; reactivate it from the Super Admin dashboard first.');
            }
            $userId = (string) $user['id'];
            $isAdmin = $conn->first("SELECT 1 AS found FROM platform_user_roles WHERE user_id = ? AND role_code IN ('admin','super_admin') LIMIT 1", [$userId]);
            if ($isAdmin === null) {
                throw new BadRequestError('That account is not a platform administrator; ordinary users reset their password from the sign-in page.');
            }
            $conn->run(
                "UPDATE users SET password_hash = ?, failed_login_count = 0, locked_until = NULL,
                    email_verified_at = COALESCE(email_verified_at, NOW(3)) WHERE id = ?",
                [AuthService::hashPassword($password), $userId],
            );
            $conn->run('UPDATE auth_sessions SET revoked_at = NOW(3) WHERE user_id = ? AND revoked_at IS NULL', [$userId]);
            Audit::insert($conn, [
                'actorUserId' => null,
                'action' => 'admin.password_reset_cli',
                'entityType' => 'user',
                'entityId' => $userId,
                'newValues' => ['email' => $email, 'via' => 'cli'],
                'ipAddress' => null,
                'userAgent' => 'artisan cms:reset-admin-password',
            ]);
            return $userId;
        });
    }
}
