<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Auth\SessionScope;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Db;
use App\Db\Connection;
use App\Http\Middleware\Guards;
use App\Http\Middleware\ConferenceEndedGuard;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;
use App\Support\Audit;
use App\Support\DateInput;
use App\Modules\Archive\ArchiveService;
use App\Validation\Z;

/** Read-only audience feedback routes needed by the organiser feedback view. */
final class AudienceRoutes
{
    public static function router(): Router
    {
        $router = new Router();
        $report = Guards::permission('report.view');
        $router->get('/:id/audience-report', $report, static fn (Req $req) =>
            Res::json(AudienceReport::get($req->params['id'])));
        $router->get('/:id/audience-report/export.csv', $report, static fn (Req $req) =>
            Res::send("\xEF\xBB\xBF" . AudienceReport::csv($req->params['id']), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="audience-report.csv"',
                'Cache-Control' => 'no-store',
            ]));
        $router->get('/:id/audience-report/questions.csv', $report, static fn (Req $req) =>
            Res::send("\xEF\xBB\xBF" . AudienceReport::questionsCsv($req->params['id']), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="audience-questions.csv"',
                'Cache-Control' => 'no-store',
            ]));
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
        $moderate = Guards::permission('audience.moderate');
        $router->patch('/:id/audience-feedback/:kind/:itemId', $moderate,
            Validate::body(Z::object(['status' => Z::enum(['visible', 'hidden'])])), static function (Req $req) {
                AudienceFeedback::moderate($req->user->id, $req->params['id'], $req->params['kind'],
                    $req->params['itemId'], $req->body['status'], Audit::context($req));
                return Res::json(['message' => 'Updated.']);
            });
        $router->delete('/:id/audience-feedback/:kind/:itemId', $moderate, static function (Req $req) {
            AudienceFeedback::moderate($req->user->id, $req->params['id'], $req->params['kind'],
                $req->params['itemId'], 'deleted', Audit::context($req));
            return Res::json(['message' => 'Feedback deleted.']);
        });

        $manage = Guards::permission('conference.manage');
        $router->get('/:id/audience-settings', $manage, static fn (Req $req) =>
            Res::json(['settings' => AudienceSettings::read($req->params['id'])]));
        $settings = Z::object([
            'qa_minutes_after_end' => Z::coerceNumber()->int('Use whole minutes.')
                ->min(0, 'Use 0 to 1440 minutes.')->max(1440, 'Use 0 to 1440 minutes.'),
            'audience_feedback_closes_at' => Z::string()->nullable()->optional()
                ->transform(static fn (mixed $value) => $value === '' || !is_string($value) ? null : $value)
                ->refine(static fn (?string $value): bool => $value === null || DateInput::parse($value) !== null,
                    'Enter a valid date and time.'),
            'schedule_change_emails' => Z::boolean(),
            'audience_abstracts_enabled' => Z::boolean(),
            'public_abstracts_enabled' => Z::boolean(),
        ]);
        $router->put('/:id/audience-settings', $manage, Validate::body($settings), static function (Req $req) {
            $conference = $req->params['id'];
            AudienceSettings::save($req->user->id, $conference, $req->body, Audit::context($req));
            return Res::json(['message' => 'Audience settings saved.', 'settings' => AudienceSettings::read($conference)]);
        });
        $router->get('/:id/audience/speakers', Guards::permission('audience.view_content'), static fn (Req $req) => Res::json([
            'speakers' => AudienceContent::speakers($req->params['id']),
        ]));
        $router->get('/:id/audience/programme', Guards::permission('audience.view_content'), static fn (Req $req) => Res::json(
            AudienceContent::programme($req->params['id'], $req->user->id),
        ));
        $router->post('/:id/audience/sessions/:sessionId/join-online', Guards::permission('audience.view_content'), ConferenceEndedGuard::conference(), static function (Req $req) {
            return Res::json(AudienceContent::joinOnline($req->params['id'], $req->params['sessionId'], $req->user->id), 200, ['Cache-Control' => 'no-store']);
        });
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
        $router->get('/:id/audience/sessions/:sessionId/questions', Guards::permission('audience.view_content'), static function (Req $req) {
            $req->locals['responseHeaders']['Cache-Control'] = 'no-store';
            return Res::json(
                AudienceQuestions::listForAudience($req->params['id'], $req->params['sessionId'], $req->user->id, $req->query['sort'] ?? null),
                200,
                ['Cache-Control' => 'no-store'],
            );
        });
        $router->get('/:id/sessions/:sessionId/questions/moderate', Guards::auth(), static function (Req $req) {
            $status = in_array($req->query['status'] ?? null, ['visible', 'answered', 'hidden', 'pending'], true)
                ? $req->query['status']
                : null;
            return Res::json(
                AudienceQuestions::listForModerator($req->params['id'], $req->params['sessionId'], $req->user->id, $req->query['sort'] ?? null, $status),
                200,
                ['Cache-Control' => 'no-store'],
            );
        });
        $askQuestion = Z::object([
            'body' => Z::string()->transform(static fn (string $value): string => ArchiveService::plainText($value))
                ->pipe(Z::string()->min(1, 'Type your question.')->max(300, 'Keep your question to 300 characters or fewer.')),
            'is_anonymous' => Z::boolean()->default(false),
            'presentation_id' => Z::string()->uuid()->nullable()->optional(),
        ]);
        $router->post(
            '/:id/audience/sessions/:sessionId/questions',
            Guards::permission('audience.ask_question'),
            ConferenceEndedGuard::conference(),
            RateLimit::qaAsk(),
            Validate::body($askQuestion),
            static function (Req $req) {
                $asked = AudienceQuestions::ask($req->params['id'], $req->params['sessionId'], $req->user->id, $req->body);
                return Res::json(['id' => $asked['id'], 'message' => $asked['status'] === 'pending'
                    ? 'Thank you. Your question will appear once a moderator approves it.'
                    : 'Your question has been posted.'], 201);
            },
        );
        $vote = static function (Req $req, bool $value) {
            return Res::json(AudienceQuestions::setVote($req->params['id'], $req->params['questionId'], $req->user->id, $value));
        };
        $router->put(
            '/:id/audience/questions/:questionId/vote',
            Guards::permission('audience.ask_question'),
            ConferenceEndedGuard::conference(),
            RateLimit::qaVote(),
            static fn (Req $req) => $vote($req, true),
        );
        $router->delete(
            '/:id/audience/questions/:questionId/vote',
            Guards::permission('audience.ask_question'),
            ConferenceEndedGuard::conference(),
            RateLimit::qaVote(),
            static fn (Req $req) => $vote($req, false),
        );
        $moderateBody = Z::object(['status' => Z::enum(['visible', 'answered', 'hidden'])]);
        $router->patch(
            '/:id/sessions/:sessionId/questions/:questionId',
            Guards::auth(),
            Validate::body($moderateBody),
            static function (Req $req) {
                AudienceQuestions::assertCanModerate($req->user->id, $req->params['id'], $req->params['sessionId']);
                AudienceQuestions::moderate($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['questionId'], $req->body['status'], Audit::context($req));
                return Res::json(['message' => 'Updated.']);
            },
        );
        $router->delete(
            '/:id/sessions/:sessionId/questions/:questionId',
            Guards::auth(),
            static function (Req $req) {
                AudienceQuestions::assertCanModerate($req->user->id, $req->params['id'], $req->params['sessionId']);
                AudienceQuestions::moderate($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['questionId'], 'deleted', Audit::context($req));
                return Res::json(['message' => 'Question deleted.']);
            },
        );
        // Moderation tools (2026-12-15): highlight, room state and pre-moderation, history, report.
        $moderator = static function (Req $req, callable $next) {
            Guards::authenticate($req);
            AudienceQuestions::assertCanModerate($req->user->id, $req->params['id'], $req->params['sessionId']);
            return $next($req);
        };
        $router->patch(
            '/:id/sessions/:sessionId/questions/:questionId/highlight', $moderator,
            Validate::body(Z::object(['highlighted' => Z::boolean()])),
            static function (Req $req) {
                AudienceQuestions::highlight($req->user->id, $req->params['id'], $req->params['sessionId'], $req->params['questionId'], $req->body['highlighted'], Audit::context($req));
                return Res::json(['message' => 'Updated.']);
            },
        );
        $router->put(
            '/:id/sessions/:sessionId/qa-settings', $moderator,
            Validate::body(Z::object(['qa_state' => Z::enum(['scheduled', 'open', 'closed'])->optional(), 'qa_premoderation' => Z::boolean()->optional()])),
            static function (Req $req) {
                $changes = array_filter($req->bodyArray(), static fn ($v) => !\App\Core\Json::isUndef($v));
                $settings = \App\Modules\Live\SessionLiveSettings::update($req->user->id, $req->params['id'], $req->params['sessionId'], $changes, 'qa.room_settings', Audit::context($req));
                return Res::json(['settings' => ['qa_state' => $settings['qa_state'], 'qa_premoderation' => $settings['qa_premoderation']]]);
            },
        );
        $router->get('/:id/sessions/:sessionId/questions/history', $moderator, static fn (Req $req) =>
            Res::json(['history' => AudienceQuestions::history($req->params['id'], $req->params['sessionId'])], 200, ['Cache-Control' => 'no-store']));
        $router->get('/:id/sessions/:sessionId/questions/export.csv', $moderator, static fn (Req $req) =>
            Res::send(AudienceQuestions::exportCsv($req->params['id'], $req->params['sessionId']), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="session-questions.csv"',
                'Cache-Control' => 'no-store',
            ]));
        $comment = Z::string()->nullable()->optional()->transform(static function (mixed $value): ?string {
            if (!is_string($value)) return null;
            $text = ArchiveService::plainText($value);
            return $text === '' ? null : $text;
        })->pipe(Z::string()->max(1000, 'Comment must be 1000 characters or fewer.')->nullable());
        $rating = Z::coerceNumber()->int('Choose 1 to 5 stars.')->min(1, 'Choose 1 to 5 stars.')->max(5, 'Choose 1 to 5 stars.');
        $conferenceFeedback = Z::object(['rating'=>$rating,'liked'=>$comment,'improve'=>$comment,'comments'=>$comment,'is_anonymous'=>Z::boolean()->default(false)]);
        $sessionRating = Z::object(['rating'=>$rating,'comment'=>$comment,'is_anonymous'=>Z::boolean()->default(false)]);
        $router->get('/:id/audience/feedback', Guards::permission('audience.give_feedback'), static fn (Req $req) => Res::json(AudienceFeedback::mine($req->params['id'], $req->user->id)));
        $router->put('/:id/audience/feedback', Guards::permission('audience.give_feedback'), Validate::body($conferenceFeedback), static function (Req $req) {
            $created = AudienceFeedback::saveConference($req->params['id'], $req->user->id, $req->body);
            return Res::json(['message'=>$created?'Thank you for your feedback.':'Your feedback has been updated.'], $created ? 201 : 200);
        });
        $router->put('/:id/audience/sessions/:sessionId/rating', Guards::permission('audience.give_feedback'), Validate::body($sessionRating), static function (Req $req) {
            $created = AudienceFeedback::saveSessionRating($req->params['id'], $req->params['sessionId'], $req->user->id, $req->body);
            return Res::json(['message'=>$created?'Thanks for rating this session.':'Your rating has been updated.'], $created ? 201 : 200);
        });
        $materialTitle = Z::string()->transform(static fn (string $v) => ArchiveService::plainText($v))->pipe(Z::string()->min(2,'Give the file a title (at least 2 characters).')->max(200,'Keep the title to 200 characters or fewer.'));
        $materialDescription = Z::string()->nullable()->optional()->transform(static function (mixed $v): ?string { if(!is_string($v))return null;$t=ArchiveService::plainText($v);return $t===''?null:$t; })->pipe(Z::string()->max(1000,'Keep the description to 1000 characters or fewer.')->nullable());
        $router->get('/:id/materials', $manage, static fn (Req $req) =>
            Res::json(['materials' => AudienceMaterials::listForOrganiser($req->params['id'])]));
        $materialUpdate = Z::object([
            'title' => $materialTitle->optional(),
            'description' => $materialDescription,
            'is_visible' => Z::boolean()->optional(),
            'display_order' => Z::coerceNumber()->int()->min(0)->max(1000)->optional(),
        ]);
        $router->patch('/:id/materials/:materialId', $manage, Validate::body($materialUpdate), static function (Req $req) {
            AudienceMaterials::update($req->user->id, $req->params['id'], $req->params['materialId'], $req->body, Audit::context($req));
            return Res::json(['message' => 'Saved.']);
        });
        $router->get('/:id/materials/:materialId/download', $manage, static fn (Req $req) =>
            AudienceMaterials::sendForOrganiser($req->params['id'], $req->params['materialId']));
        $router->post('/:id/materials', Guards::permission('conference.manage'), RateLimit::upload(), static function (Req $req) use ($materialTitle,$materialDescription) {
            $fields=Z::parseOrFail(Z::object(['title'=>$materialTitle,'description'=>$materialDescription]),$req->postFields);
            $upload=$req->files['file']??null;
            if(!$upload instanceof \Symfony\Component\HttpFoundation\File\UploadedFile||!$upload->isValid())throw new \App\Core\BadRequestError('Choose a file to upload.');
            $file=new \App\Http\UploadedFile('file',$upload->getClientOriginalName(),$upload->getClientMimeType(),$upload->getContent());
            return Res::json(AudienceMaterials::create($req->user->id,$req->params['id'],$fields,$file,Audit::context($req)),201);
        });
        $router->delete('/:id/materials/:materialId', Guards::permission('conference.manage'), static function (Req $req) {
            AudienceMaterials::delete($req->user->id,$req->params['id'],$req->params['materialId'],Audit::context($req));
            return Res::json(['message'=>'File deleted.']);
        });
        $router->get('/:id/audience/materials', Guards::permission('audience.download_materials'), static fn (Req $req) => Res::json(AudienceMaterials::listForAudience($req->params['id'])));
        $router->get('/:id/audience/materials/:kind/:itemId/download', Guards::permission('audience.download_materials'), static fn (Req $req) => AudienceMaterials::send($req->params['id'],$req->user->id,$req->params['kind'],$req->params['itemId']));
        $router->get('/:id/submissions/:submissionId/audience-consent', Guards::auth(), static fn (Req $req) =>
            Res::json(AudienceMaterials::readConsent($req->user->id, $req->params['id'], $req->params['submissionId'])));
        $consent = Z::object(['slides_allowed' => Z::boolean(), 'paper_allowed' => Z::boolean()]);
        $router->put('/:id/submissions/:submissionId/audience-consent', Guards::auth(), Validate::body($consent), static function (Req $req) {
            $user = $req->user->id;
            $conference = $req->params['id'];
            $submission = $req->params['submissionId'];
            AudienceMaterials::saveConsent($user, $conference, $submission, $req->body, Audit::context($req));
            return Res::json(['message' => 'Saved.'] + AudienceMaterials::readConsent($user, $conference, $submission));
        });
        return $router;
    }
}

/** Port of the audience organiser summary read path; mutations remain in their own module work. */
final class AudienceFeedback
{
    public static function moderate(string $actor, string $conference, string $kind, string $id, string $status, array $context): void
    {
        $table = match ($kind) {
            'session' => 'session_ratings',
            'conference' => 'conference_feedback',
            default => throw new NotFoundError('Not found.'),
        };
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $kind, $id, $status, $context, $table): void {
            $row = $conn->first("SELECT status FROM $table WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE", [$id, $conference]);
            if ($row === null || $row['status'] === 'deleted') {
                throw new NotFoundError('This feedback does not exist.');
            }
            if ($row['status'] === $status) {
                return;
            }
            if ($kind === 'session') {
                $conn->run('UPDATE session_ratings SET status = ?, moderated_by = ?, moderated_at = NOW(3) WHERE id = ?', [$status, $actor, $id]);
            } else {
                $conn->run('UPDATE conference_feedback SET status = ? WHERE id = ?', [$status, $id]);
            }
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conference, 'entityType' => $table, 'entityId' => $id,
                'action' => $status === 'deleted' ? 'feedback.deleted' : 'feedback.moderated',
                'oldValues' => ['status' => $row['status']], 'newValues' => ['status' => $status],
            ] + $context);
        });
    }

    private static function closesAt(string $conferenceId): mixed
    {
        return Db::pool()->first('SELECT audience_feedback_closes_at FROM conference_settings WHERE conference_id=? LIMIT 1',[$conferenceId])['audience_feedback_closes_at'] ?? null;
    }

    private static function assertOpen(string $conferenceId): void
    {
        $closes = self::closesAt($conferenceId);
        if ($closes !== null) {
            $end = $closes instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($closes) : new \DateTimeImmutable((string)$closes,new \DateTimeZone('UTC'));
            if (new \DateTimeImmutable('now',new \DateTimeZone('UTC')) > $end) throw new ForbiddenError('Feedback for this conference is closed.');
        }
    }

    public static function mine(string $conferenceId,string $userId): array
    {
        \App\Auth\SessionScope::assertConferenceInSession($conferenceId);
        $conference=Db::pool()->first('SELECT rating,liked,improve,comments,is_anonymous,updated_at FROM conference_feedback WHERE conference_id=? AND audience_user_id=? AND status<>\'deleted\' LIMIT 1',[$conferenceId,$userId]);
        if($conference){$conference['rating']=(int)$conference['rating'];$conference['is_anonymous']=(bool)$conference['is_anonymous'];$conference['updated_at']=self::iso($conference['updated_at']);}
        $ratings=Db::query('SELECT session_id,rating,comment,is_anonymous,updated_at FROM session_ratings WHERE conference_id=? AND user_id=? AND status<>\'deleted\'',[$conferenceId,$userId]);
        foreach($ratings as &$rating){$rating['rating']=(int)$rating['rating'];$rating['is_anonymous']=(bool)$rating['is_anonymous'];$rating['updated_at']=self::iso($rating['updated_at']);}unset($rating);
        return ['closes_at'=>self::iso(self::closesAt($conferenceId)),'conference'=>$conference,'ratings'=>$ratings];
    }

    public static function saveConference(string $conferenceId,string $userId,array $input): bool
    {
        \App\Auth\SessionScope::assertConferenceInSession($conferenceId); self::assertOpen($conferenceId);
        return Db::tx($userId,static function($conn)use($conferenceId,$userId,$input):bool{
            $existing=$conn->first('SELECT id,status FROM conference_feedback WHERE conference_id=? AND audience_user_id=? LIMIT 1 FOR UPDATE',[$conferenceId,$userId]);
            if(($existing['status']??null)==='deleted')throw new ForbiddenError('Your feedback was removed by the organisers and can no longer be changed.');
            if($existing){$conn->run('UPDATE conference_feedback SET rating=?,liked=?,improve=?,comments=?,is_anonymous=? WHERE id=?',[$input['rating'],$input['liked']??null,$input['improve']??null,$input['comments']??null,$input['is_anonymous'],$existing['id']]);return false;}
            $conn->run("INSERT INTO conference_feedback (conference_id,rating,liked,improve,comments,participant_type,user_id,audience_user_id,source,is_anonymous) VALUES (?,?,?, ?,?,'attendee',?,?,'audience',?)",[$conferenceId,$input['rating'],$input['liked']??null,$input['improve']??null,$input['comments']??null,$userId,$userId,$input['is_anonymous']]);return true;
        });
    }

    public static function saveSessionRating(string $conferenceId,string $sessionId,string $userId,array $input): bool
    {
        \App\Auth\SessionScope::assertConferenceInSession($conferenceId);
        $registration=Db::pool()->first("SELECT id FROM registrations WHERE conference_id=? AND user_id=? AND status='confirmed' LIMIT 1",[$conferenceId,$userId]);
        if(!$registration)throw new ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        $session=Db::pool()->first('SELECT status,starts_at FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1',[$sessionId,$conferenceId]);
        if(!$session||$session['status']==='draft')throw new NotFoundError('This session does not exist.');
        if($session['status']==='cancelled')throw new ForbiddenError('This session was cancelled.');
        $start=$session['starts_at'] instanceof \DateTimeInterface?\DateTimeImmutable::createFromInterface($session['starts_at']):new \DateTimeImmutable((string)$session['starts_at'],new \DateTimeZone('UTC'));
        $now=new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        if($now<$start)throw new ForbiddenError('You can rate a session once it has started.');
        self::assertOpen($conferenceId);
        return Db::tx($userId,static function($conn)use($sessionId,$userId,$conferenceId,$input):bool{
            $existing=$conn->first('SELECT id,status FROM session_ratings WHERE session_id=? AND user_id=? LIMIT 1 FOR UPDATE',[$sessionId,$userId]);
            if(($existing['status']??null)==='deleted')throw new ForbiddenError('Your rating was removed by the organisers and can no longer be changed.');
            if($existing){$conn->run('UPDATE session_ratings SET rating=?,comment=?,is_anonymous=? WHERE id=?',[$input['rating'],$input['comment']??null,$input['is_anonymous'],$existing['id']]);return false;}
            $conn->run('INSERT INTO session_ratings (conference_id,session_id,user_id,rating,comment,is_anonymous) VALUES (?,?,?,?,?,?)',[$conferenceId,$sessionId,$userId,$input['rating'],$input['comment']??null,$input['is_anonymous']]);return true;
        });
    }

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
