<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\NotFoundError;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

/** Read-only platform administrator user listing and detail routes. */
final class AdminUserRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $admin = Guards::admin();
        $querySchema = Validate::query(Z::object([
            'query' => Z::string()->trim()->max(200)->optional(),
            'status' => Z::enum(['active', 'suspended', 'deactivated'])->optional(),
            'page' => Z::coerceNumber()->int()->min(1)->default(1),
        ]));

        $router->get('/users', $admin, $querySchema, static function (Req $req) {
            $conditions = [];
            $params = [];
            if (isset($req->query['query']) && $req->query['query'] !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $req->query['query']);
                $pattern = '%' . $escaped . '%';
                $conditions[] = "(full_name LIKE ? ESCAPE '\\\\' OR email LIKE ? ESCAPE '\\\\')";
                array_push($params, $pattern, $pattern);
            }
            if (isset($req->query['status'])) {
                $conditions[] = 'status=?';
                $params[] = $req->query['status'];
            }
            $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
            $page = (int) ($req->query['page'] ?? 1);
            $users = Db::query(
                "SELECT id,full_name,email,phone,photo_path,status,failed_login_count,locked_until,created_at FROM users{$where} ORDER BY created_at DESC LIMIT 50 OFFSET ?",
                [...$params, ($page - 1) * 50],
            );
            $count = Db::pool()->first("SELECT COUNT(*) AS count FROM users{$where}", $params);
            return Res::json(['users' => $users, 'page' => $page, 'page_size' => 50, 'total' => (int) ($count['count'] ?? 0)]);
        });

        $router->get('/users/:id', $admin, static function (Req $req) {
            $user = Db::pool()->first(
                'SELECT id,full_name,email,phone,status,failed_login_count,locked_until,last_login_at,created_at FROM users WHERE id=? LIMIT 1',
                [$req->params['id']],
            );
            if ($user === null) {
                throw new NotFoundError('This user does not exist.');
            }
            $user['memberships'] = Db::query(
                'SELECT c.id AS conference_id,c.name AS conference_name,c.slug AS conference_slug,cm.role_code,cm.status FROM conference_members cm JOIN conferences c ON c.id=cm.conference_id WHERE cm.user_id=? ORDER BY c.name,cm.role_code',
                [$req->params['id']],
            );
            return Res::json($user);
        });

        return $router;
    }
}
