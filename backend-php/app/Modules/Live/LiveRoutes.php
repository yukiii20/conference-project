<?php

declare(strict_types=1);

namespace App\Modules\Live;

use App\Core\ForbiddenError;
use App\Db\Db;
use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Archive\ArchiveService;
use App\Modules\Audience\AudienceQuestions;
use App\Support\Audit;
use App\Validation\Z;

/**
 * Live session views (2026-12-15): one small JSON answer per refresh for the audience, the moderator and the
 * projector, so clients poll a single endpoint (bounded, adaptive, paused when hidden: src/lib/useLivePoll.ts).
 * MySQL is the only record. Values shared by everyone in a session (poll totals, the approved question list) are
 * kept for 2 s in App\Support\LiveCache (questions: cleared after every committed question change or upvote; poll
 * totals: cleared when the poll opens, closes or changes, not per vote). Per-person data is never cached.
 */
final class LiveRoutes
{
    public static function router(): Router
    {
        $r = new Router();
        $noStore = ['Cache-Control' => 'no-store'];
        $moderator = static function (Req $req, callable $next) {
            Guards::authenticate($req);
            AudienceQuestions::assertCanModerate($req->user->id, $req->params['id'], $req->params['sessionId']);
            return $next($req);
        };
        $sessionInfo = static function (array $s): array {
            return [
                'id' => $s['id'], 'title' => $s['title'], 'status' => $s['status'],
                'starts_at' => \App\Core\Json::isoDate(AudienceQuestions::date($s['starts_at'])),
                'ends_at' => \App\Core\Json::isoDate(AudienceQuestions::date($s['ends_at'])),
            ];
        };

        // Audience
        $r->get('/:id/audience/sessions/:sessionId/live', Guards::permission('audience.view_content'), RateLimit::livePoll(),
            static function (Req $req) use ($noStore, $sessionInfo) {
                $conference = $req->params['id']; $sessionId = $req->params['sessionId']; $user = $req->user->id;
                $session = AudienceQuestions::session($conference, $sessionId);
                $mine = (int) (Db::pool()->first('SELECT COUNT(*) n FROM session_questions WHERE session_id = ? AND user_id = ?', [$sessionId, $user])['n'] ?? 0);
                $registered = Db::pool()->first("SELECT 1 AS ok FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1", [$conference, $user]) !== null;
                return Res::json([
                    'session' => $sessionInfo($session),
                    'room' => AudienceQuestions::room($conference, $session),
                    'can_participate' => $registered,
                    'my_count' => $mine, 'limit' => 5,
                    'questions' => AudienceQuestions::live($conference, $sessionId, $user, 'audience', (string) ($req->query['sort'] ?? 'votes')),
                    'poll' => PollService::current($conference, $sessionId, 'audience', $user),
                ], 200, $noStore);
            });
        $vote = Z::object(['option_ids' => Z::array(Z::string()->uuid())->min(1, 'Choose an answer.')->max(20)]);
        $r->put('/:id/audience/polls/:pollId/vote', Guards::permission('audience.ask_question'), ConferenceEndedGuard::conference(), RateLimit::pollVote(), Validate::body($vote),
            static function (Req $req) {
                if (Db::pool()->first("SELECT 1 AS ok FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1", [$req->params['id'], $req->user->id]) === null) {
                    throw new ForbiddenError('You need a confirmed registration for this conference to vote.');
                }
                return Res::json(PollService::vote($req->user->id, $req->params['id'], $req->params['pollId'], $req->body['option_ids']));
            });

        // Moderator and projector
        $r->get('/:id/sessions/:sessionId/live/moderate', $moderator, RateLimit::livePoll(), static function (Req $req) use ($noStore, $sessionInfo) {
            $conference = $req->params['id']; $sessionId = $req->params['sessionId'];
            $session = AudienceQuestions::session($conference, $sessionId);
            $questions = AudienceQuestions::live($conference, $sessionId, $req->user->id, 'moderator', (string) ($req->query['sort'] ?? 'votes'));
            $counts = ['pending' => 0, 'visible' => 0, 'answered' => 0, 'hidden' => 0];
            foreach ($questions as $q) $counts[$q['status']] = ($counts[$q['status']] ?? 0) + 1;
            return Res::json([
                'session' => $sessionInfo($session),
                'room' => AudienceQuestions::room($conference, $session),
                'counts' => $counts,
                'questions' => $questions,
                'polls' => PollService::forModerator($conference, $sessionId),
            ], 200, $noStore);
        });
        $r->get('/:id/sessions/:sessionId/live/display', $moderator, RateLimit::livePoll(), static function (Req $req) use ($noStore, $sessionInfo) {
            $conference = $req->params['id']; $sessionId = $req->params['sessionId'];
            $session = AudienceQuestions::session($conference, $sessionId);
            $branding = Db::pool()->first('SELECT name, short_name, primary_color, logo_path FROM conferences WHERE id = ? LIMIT 1', [$conference]);
            $questions = array_values(array_filter(
                AudienceQuestions::live($conference, $sessionId, $req->user->id, 'display', 'votes'),
                static fn (array $q): bool => $q['status'] === 'visible',
            ));
            return Res::json([
                'conference' => ['name' => $branding['name'] ?? '', 'short_name' => $branding['short_name'] ?? null, 'primary_color' => $branding['primary_color'] ?? null, 'logo_path' => $branding['logo_path'] ?? null],
                'session' => $sessionInfo($session),
                'room' => AudienceQuestions::room($conference, $session),
                'questions' => array_slice($questions, 0, 12),
                'poll' => PollService::current($conference, $sessionId, 'display', null),
            ], 200, $noStore);
        });

        $text = static fn (int $min, int $max, string $message) => Z::string()
            ->transform(static fn (string $value): string => ArchiveService::plainText($value))
            ->pipe(Z::string()->min($min, $message)->max($max, $message));
        $poll = Z::object([
            'question' => $text(3, 300, 'Write a question of 3 to 300 characters.'),
            'options' => Z::array($text(1, 200, 'Each option needs 1 to 200 characters.'))->min(2, 'Add at least two options.')->max(10, 'Up to 10 options.'),
            'allow_multiple' => Z::boolean()->default(false),
            'max_choices' => Z::number()->int()->min(2)->max(20)->nullable()->optional(),
            'allow_vote_change' => Z::boolean()->default(false),
            'results_visibility' => Z::enum(['live', 'after_close', 'hidden'])->default('after_close'),
        ]);
        $r->get('/:id/sessions/:sessionId/polls', $moderator, static fn (Req $req) => Res::json(['polls' => PollService::forModerator($req->params['id'], $req->params['sessionId'])], 200, $noStore));
        $r->post('/:id/sessions/:sessionId/polls', $moderator, Validate::body($poll), static fn (Req $req) =>
            Res::json(PollService::create($req->user->id, $req->params['id'], $req->params['sessionId'], $req->bodyArray(), Audit::context($req)), 201));
        $r->put('/:id/sessions/:sessionId/polls/:pollId', $moderator, Validate::body($poll), static function (Req $req) {
            PollService::update($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['pollId'], $req->bodyArray(), Audit::context($req));
            return Res::json(['message' => 'Poll updated.']);
        });
        $r->delete('/:id/sessions/:sessionId/polls/:pollId', $moderator, static function (Req $req) {
            PollService::deleteDraft($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['pollId'], Audit::context($req));
            return Res::json(['message' => 'Draft deleted.']);
        });
        $r->post('/:id/sessions/:sessionId/polls/:pollId/open', $moderator, static function (Req $req) {
            PollService::open($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['pollId'], Audit::context($req));
            return Res::json(['message' => 'Voting is open.']);
        });
        $r->post('/:id/sessions/:sessionId/polls/:pollId/close', $moderator, static function (Req $req) {
            PollService::close($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['pollId'], Audit::context($req));
            return Res::json(['message' => 'Voting is closed.']);
        });
        $r->patch('/:id/sessions/:sessionId/polls/:pollId/visibility', $moderator, Validate::body(Z::object(['results_visibility' => Z::enum(['live', 'after_close', 'hidden'])])), static function (Req $req) {
            PollService::setVisibility($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['pollId'], $req->body['results_visibility'], Audit::context($req));
            return Res::json(['message' => 'Updated.']);
        });
        $r->get('/:id/sessions/:sessionId/polls/:pollId/export.csv', $moderator, static fn (Req $req) =>
            Res::send(PollService::exportCsv($req->params['id'], $req->params['sessionId'], $req->params['pollId']), 200, [
                'Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="poll-results.csv"', 'Cache-Control' => 'no-store',
            ]));
        return $r;
    }
}
