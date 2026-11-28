<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Db\Db;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Validation\Z;

final class PublicExtrasRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $query = Z::object(['deadline_type' => Z::string()->trim()->min(1)->max(50)]);
        $router->get('/public-deadlines', Validate::query($query), static fn (Req $request) => Res::json([
            'deadlines' => Db::query(
                "SELECT d.conference_id, d.opens_at, d.closes_at
                 FROM conference_deadlines d JOIN conferences c ON c.id = d.conference_id
                 WHERE d.deadline_type = ? AND d.is_public = TRUE AND c.status <> 'draft' AND c.deleted_at IS NULL",
                [$request->query['deadline_type']],
            ),
        ], 200, ConferenceRoutes::CACHE));
        $router->get('/public-track-count', static fn () => Res::json([
            'count' => (int) (Db::pool()->first(
                "SELECT COUNT(*) AS count FROM conference_tracks t JOIN conferences c ON c.id = t.conference_id
                 WHERE t.is_active = TRUE AND c.status <> 'draft' AND c.deleted_at IS NULL",
            )['count'] ?? 0),
        ], 200, ConferenceRoutes::CACHE));
        $router->get('/public-stats', static fn () => Res::json(array_map(
            static fn ($value): int => (int) $value,
            Db::pool()->first(
                "SELECT
                    (SELECT COUNT(*) FROM conferences c WHERE c.status <> 'draft' AND c.deleted_at IS NULL) AS conferences,
                    (SELECT COUNT(*) FROM submissions s JOIN conferences c ON c.id = s.conference_id
                     WHERE s.status NOT IN ('draft', 'withdrawn') AND s.deleted_at IS NULL
                       AND c.status <> 'draft' AND c.deleted_at IS NULL) AS submissions,
                    (SELECT COUNT(*) FROM registrations r JOIN conferences c ON c.id = r.conference_id
                     WHERE r.status <> 'cancelled' AND c.status <> 'draft' AND c.deleted_at IS NULL) AS registrations,
                    (SELECT COUNT(DISTINCT LOWER(TRIM(c.country))) FROM conferences c
                     WHERE c.status <> 'draft' AND c.deleted_at IS NULL AND c.country IS NOT NULL
                       AND TRIM(c.country) <> '') AS countries",
            ),
        ), 200, ConferenceRoutes::CACHE));
        return $router;
    }
}
