<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Auth\SessionScope;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;

/** Read-only audience feedback routes needed by the organiser feedback view. */
final class AudienceRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $router->get('/:id/audience-feedback', Guards::auth(), static function (Req $req) {
            return Res::json(
                AudienceFeedback::summary($req->user->id, $req->params['id'], $req->query),
                200,
                ['Cache-Control' => 'no-store'],
            );
        });
        $router->get('/:id/audience-feedback/export.csv', Guards::auth(), static function (Req $req) {
            $summary = AudienceFeedback::summary($req->user->id, $req->params['id'], $req->query);
            return Res::send("\xEF\xBB\xBF" . AudienceFeedback::csv($summary), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="audience-feedback.csv"',
                'Cache-Control' => 'no-store',
            ]);
        });
        $router->get('/:id/audience-settings', Guards::permission('conference.manage'), static function (Req $req) {
            $row = Db::pool()->first(
                'SELECT qa_minutes_after_end, audience_feedback_closes_at, schedule_change_emails, audience_abstracts_enabled, public_abstracts_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1',
                [$req->params['id']],
            );
            $settings = $row === null ? [
                'qa_minutes_after_end' => 30,
                'audience_feedback_closes_at' => null,
                'schedule_change_emails' => true,
                'audience_abstracts_enabled' => true,
                'public_abstracts_enabled' => false,
            ] : [
                'qa_minutes_after_end' => (int) $row['qa_minutes_after_end'],
                'audience_feedback_closes_at' => $row['audience_feedback_closes_at'] instanceof \DateTimeInterface ? \App\Core\Json::isoDate($row['audience_feedback_closes_at']) : null,
                'schedule_change_emails' => (bool) $row['schedule_change_emails'],
                'audience_abstracts_enabled' => (bool) $row['audience_abstracts_enabled'],
                'public_abstracts_enabled' => (bool) $row['public_abstracts_enabled'],
            ];
            return Res::json(['settings' => $settings]);
        });
        $router->get('/:id/audience/speakers', Guards::permission('audience.view_content'), static fn (Req $req) => Res::json([
            'speakers' => AudienceContent::speakers($req->params['id']),
        ]));
        $router->get('/:id/audience/programme', Guards::permission('audience.view_content'), static fn (Req $req) => Res::json(
            AudienceContent::programme($req->params['id'], $req->user->id),
        ));
        $router->get('/:id/audience/abstracts', Guards::permission('audience.view_accepted_abstracts'), static function (Req $req) {
            AudienceContent::assertAudienceAbstractsOn($req->params['id']);
            return Res::json(AudienceContent::acceptedAbstracts($req->params['id'], $req->query));
        });
        $router->get('/:id/audience/certificate-progress', Guards::permission('audience.view_content'), static fn (Req $req) => Res::json(
            AudienceContent::certificateProgress($req->params['id'], $req->user->id),
        ));
        $router->get('/:id/abstracts/public', static function (Req $req) {
            AudienceContent::assertPublicAbstractsOn($req->params['id']);
            return Res::json(AudienceContent::acceptedAbstracts($req->params['id'], $req->query));
        });
        $router->post('/:id/my-ticket/email', Guards::auth(), static function (Req $req) {
            SessionScope::assertConferenceInSession($req->params['id']);
            Ticket::resendTicketEmail($req->params['id'], $req->user->id, [
                'ipAddress' => $req->ip,
                'userAgent' => $req->header('user-agent'),
            ]);
            return Res::json(['message' => 'Your ticket is on its way to your email.']);
        });
        $router->get('/:id/my-ticket', Guards::auth(), static function (Req $req) {
            $ticket = Ticket::myTicket($req->params['id'], $req->user->id);
            if ($ticket === null) {
                throw new NotFoundError('You do not have an active registration for this conference.');
            }
            return Res::json($ticket, 200, ['Cache-Control' => 'no-store']);
        });
        return $router;
    }
}

/** Port of the audience organiser summary read path; mutations remain in their own module work. */
final class AudienceFeedback
{
    private static function iso(mixed $value): mixed
    {
        return $value instanceof \DateTimeInterface ? \App\Core\Json::isoDate($value) : $value;
    }

    private static function average(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values) + 0.0, 2, PHP_ROUND_HALF_UP);
    }

    private static function distribution(array $values): array
    {
        $out = [0, 0, 0, 0, 0];
        foreach ($values as $value) {
            $out[(int) $value - 1]++;
        }
        return $out;
    }

    private static function filters(array $query): array
    {
        $rating = null;
        if (array_key_exists('rating', $query) && is_scalar($query['rating'])) {
            $number = (float) $query['rating'];
            if (is_finite($number) && floor($number) === $number && $number >= 1 && $number <= 5) {
                $rating = (int) $number;
            }
        }
        $sessionId = $query['session_id'] ?? null;
        if (!is_string($sessionId) || !preg_match('/^[0-9a-f-]{36}$/i', $sessionId)) {
            $sessionId = null;
        }
        $q = is_string($query['q'] ?? null) && trim($query['q']) !== '' ? mb_substr(trim($query['q']), 0, 100) : null;
        return [
            'kind' => in_array($query['kind'] ?? null, ['conference', 'session'], true) ? $query['kind'] : null,
            'session_id' => $sessionId,
            'rating' => $rating,
            'status' => in_array($query['status'] ?? null, ['visible', 'hidden'], true) ? $query['status'] : null,
            'with_comment' => in_array($query['with_comment'] ?? null, ['true', '1'], true),
            'q' => $q === null ? null : mb_strtolower($q),
        ];
    }

    public static function summary(string $userId, string $conferenceId, array $query): array
    {
        SessionScope::assertConferenceInSession($conferenceId);
        $all = AuthService::isPlatformAdmin($userId);
        if (!$all) {
            $permissions = AuthService::getConferencePermissions($userId, $conferenceId);
            $all = isset($permissions['audience.moderate']);
        }

        $sessionIds = [];
        if (!$all) {
            $sessionIds = array_column(Db::query(
                'SELECT c.session_id FROM session_chairs c JOIN conference_sessions s ON s.id = c.session_id WHERE c.user_id = ? AND s.conference_id = ?',
                [$userId, $conferenceId],
            ), 'session_id');
            if ($sessionIds === []) {
                throw new ForbiddenError('Only the organisers and session chairs can see audience feedback.');
            }
        }

        $filters = self::filters($query);
        $ratingSql = "SELECT r.id, r.session_id, s.title AS session_title, s.starts_at, r.rating, r.comment, r.is_anonymous, r.status, r.created_at, r.updated_at, u.full_name
            FROM session_ratings r JOIN conference_sessions s ON s.id = r.session_id JOIN users u ON u.id = r.user_id
            WHERE r.conference_id = ? AND r.status <> 'deleted'";
        $ratingParams = [$conferenceId];
        if (!$all) {
            $ratingSql .= ' AND r.session_id IN (?)';
            $ratingParams[] = $sessionIds;
        }
        $ratingSql .= ' ORDER BY r.created_at DESC';
        $ratings = Db::query($ratingSql, $ratingParams);

        $conferenceRows = [];
        if ($all) {
            $conferenceRows = Db::query(
                "SELECT f.id, f.rating, f.liked, f.improve, f.comments, f.is_anonymous, f.status, f.created_at, COALESCE(f.updated_at, f.created_at) AS updated_at, u.full_name, f.name
                 FROM conference_feedback f LEFT JOIN users u ON u.id = f.user_id WHERE f.conference_id = ? AND f.status <> 'deleted' ORDER BY f.created_at DESC",
                [$conferenceId],
            );
        }

        $sessionSql = "SELECT s.id, s.title, s.starts_at FROM conference_sessions s WHERE s.conference_id = ? AND s.status = 'published'";
        $sessionParams = [$conferenceId];
        if (!$all) {
            $sessionSql .= ' AND s.id IN (?)';
            $sessionParams[] = $sessionIds;
        }
        $sessionSql .= ' ORDER BY s.starts_at';
        $sessionRows = Db::query($sessionSql, $sessionParams);

        $visibleRatingValues = [];
        foreach ($ratings as $row) {
            if ($row['status'] === 'visible') {
                $visibleRatingValues[(string) $row['session_id']][] = (int) $row['rating'];
            }
        }
        $sessions = [];
        foreach ($sessionRows as $row) {
            $values = $visibleRatingValues[(string) $row['id']] ?? [];
            $sessions[] = ['session_id' => $row['id'], 'title' => $row['title'], 'starts_at' => self::iso($row['starts_at']), 'count' => count($values), 'average' => self::average($values), 'distribution' => self::distribution($values)];
        }

        $visibleConferenceValues = [];
        $items = [];
        foreach ($conferenceRows as $row) {
            if ($row['status'] === 'visible') {
                $visibleConferenceValues[] = (int) $row['rating'];
            }
            $parts = [];
            foreach ([['Liked', $row['liked']], ['Improve', $row['improve']], ['Comments', $row['comments']]] as [$label, $text]) {
                if ($text) $parts[] = $label . ': ' . $text;
            }
            $items[] = ['kind' => 'conference', 'id' => $row['id'], 'session_id' => null, 'session_title' => null,
                'rating' => (int) $row['rating'], 'text' => $parts === [] ? null : implode("\n", $parts),
                'author_name' => $row['is_anonymous'] ? null : ($row['full_name'] ?? $row['name'] ?? null),
                'status' => $row['status'], 'created_at' => self::iso($row['created_at']), 'updated_at' => self::iso($row['updated_at'])];
        }
        foreach ($ratings as $row) {
            $items[] = ['kind' => 'session', 'id' => $row['id'], 'session_id' => $row['session_id'], 'session_title' => $row['session_title'],
                'rating' => (int) $row['rating'], 'text' => $row['comment'],
                'author_name' => $row['is_anonymous'] ? null : $row['full_name'], 'status' => $row['status'],
                'created_at' => self::iso($row['created_at']), 'updated_at' => self::iso($row['updated_at'])];
        }
        $items = array_values(array_filter($items, static function (array $item) use ($filters): bool {
            if ($filters['kind'] !== null && $item['kind'] !== $filters['kind']) return false;
            if ($filters['session_id'] !== null && $item['session_id'] !== $filters['session_id']) return false;
            if ($filters['rating'] !== null && $item['rating'] !== $filters['rating']) return false;
            if ($filters['status'] !== null && $item['status'] !== $filters['status']) return false;
            if ($filters['with_comment'] && !$item['text']) return false;
            if ($filters['q'] !== null && !str_contains(mb_strtolower($item['text'] ?? ''), $filters['q']) && !str_contains(mb_strtolower($item['session_title'] ?? ''), $filters['q'])) return false;
            return true;
        }));
        usort($items, static fn(array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return ['scope' => $all ? 'all' : 'chair',
            'conference' => $all ? ['count' => count($visibleConferenceValues), 'average' => self::average($visibleConferenceValues), 'distribution' => self::distribution($visibleConferenceValues)] : null,
            'sessions' => $sessions, 'items' => $items];
    }

    public static function csv(array $summary): string
    {
        $lines = [self::csvRow(['Type', 'Session', 'Rating', 'Feedback', 'From', 'Status', 'Submitted', 'Last edited'])];
        foreach ($summary['items'] as $item) {
            $lines[] = self::csvRow([
                $item['kind'] === 'conference' ? 'Conference' : 'Session',
                $item['session_title'] ?? '', $item['rating'], $item['text'] ?? '',
                $item['author_name'] ?? 'Anonymous', $item['status'], $item['created_at'], $item['updated_at'],
            ]);
        }
        return implode("\r\n", $lines) . "\r\n";
    }

    private static function csvRow(array $values): string
    {
        return implode(',', array_map(static function (mixed $value): string {
            if ($value === null) {
                $text = '';
            } elseif ($value instanceof \DateTimeInterface) {
                $text = \App\Core\Json::isoDate($value);
            } elseif (is_string($value)) {
                $text = preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
            } elseif (is_bool($value)) {
                $text = $value ? 'true' : 'false';
            } elseif (is_array($value) || is_object($value)) {
                $text = \App\Core\Json::encode($value);
            } else {
                $text = (string) $value;
            }
            return '"' . str_replace('"', '""', $text) . '"';
        }, $values));
    }
}
