<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\Json;
use App\Core\NotFoundError;
use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\AppError;
use App\Auth\SessionScope;
use App\Db\Db;
use App\Modules\Auth\AuthService;
use App\Support\Audit;

final class AudienceQuestions
{
    public static function assertCanModerate(string $userId, string $conferenceId, string $sessionId): void
    {
        SessionScope::assertConferenceInSession($conferenceId);
        $session = Db::pool()->first(
            'SELECT id, status FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }
        if (AuthService::isPlatformAdmin($userId)) return;
        if (isset(AuthService::getConferencePermissions($userId, $conferenceId)['audience.moderate'])) return;
        if (Db::pool()->first('SELECT 1 AS allowed FROM session_chairs WHERE session_id = ? AND user_id = ? LIMIT 1', [$sessionId, $userId]) !== null) return;
        throw new \App\Core\ForbiddenError('Only the session chair or the organisers can moderate these questions.');
    }

    public static function moderate(string $actorUserId, string $conferenceId, string $sessionId, string $questionId, string $status, array $ctx = []): void
    {
        $question = Db::pool()->first(
            'SELECT id, conference_id, session_id, user_id, status FROM session_questions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$questionId, $conferenceId],
        );
        if ($question === null || $question['status'] === 'deleted' || (string) $question['session_id'] !== $sessionId) {
            throw new NotFoundError('This question does not exist.');
        }
        if ($question['status'] === $status) return;
        Db::tx($actorUserId, static function (\App\Db\Connection $conn) use ($actorUserId, $conferenceId, $sessionId, $questionId, $status, $question, $ctx): void {
            $conn->run('UPDATE session_questions SET status = ?, moderated_by = ?, moderated_at = NOW(3) WHERE id = ?', [$status, $actorUserId, $questionId]);
            Audit::insert($conn, [
                'actorUserId' => $actorUserId,
                'conferenceId' => $conferenceId,
                'action' => $status === 'deleted' ? 'qa.question_deleted' : 'qa.question_moderated',
                'entityType' => 'session_questions',
                'entityId' => $questionId,
                'oldValues' => ['status' => $question['status']],
                'newValues' => ['status' => $status, 'session_id' => $sessionId],
                'ipAddress' => $ctx['ipAddress'] ?? null,
                'userAgent' => $ctx['userAgent'] ?? null,
            ]);
        });
    }

    public static function setVote(string $conferenceId, string $questionId, string $userId, bool $vote): array
    {
        $registration = Db::pool()->first(
            "SELECT id FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1",
            [$conferenceId, $userId],
        );
        if ($registration === null) {
            throw new \App\Core\ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        }
        $question = Db::pool()->first(
            'SELECT id, conference_id, session_id, user_id, status FROM session_questions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$questionId, $conferenceId],
        );
        if ($question === null || $question['status'] === 'deleted' || $question['status'] === 'hidden') {
            throw new NotFoundError('This question does not exist.');
        }
        if ((string) $question['user_id'] === $userId) {
            throw new BadRequestError("You can't vote for your own question.");
        }
        $session = Db::pool()->first(
            'SELECT id, title, status, starts_at, ends_at FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$question['session_id'], $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }
        $settings = Db::pool()->first('SELECT qa_minutes_after_end FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $minutes = $settings === null ? 30 : (int) $settings['qa_minutes_after_end'];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $opens = self::date($session['starts_at']);
        $closes = self::date($session['ends_at'])->modify('+' . $minutes . ' minutes');
        if ($session['status'] === 'cancelled') throw new \App\Core\ForbiddenError('This session has been cancelled.');
        if ($now < $opens) throw new \App\Core\ForbiddenError('Questions open when the session starts.');
        if ($now > $closes) throw new \App\Core\ForbiddenError('Questions for this session are closed.');

        return Db::tx($userId, static function (\App\Db\Connection $conn) use ($questionId, $userId, $vote): array {
            $conn->first('SELECT id FROM session_questions WHERE id = ? FOR UPDATE', [$questionId]);
            if ($vote) {
                $changed = $conn->run('INSERT IGNORE INTO session_question_votes (question_id, user_id) VALUES (?, ?)', [$questionId, $userId])->affectedRows > 0;
                if ($changed) $conn->run('UPDATE session_questions SET vote_count = vote_count + 1 WHERE id = ?', [$questionId]);
            } else {
                $changed = $conn->run('DELETE FROM session_question_votes WHERE question_id = ? AND user_id = ?', [$questionId, $userId])->affectedRows > 0;
                if ($changed) $conn->run('UPDATE session_questions SET vote_count = GREATEST(vote_count - 1, 0) WHERE id = ?', [$questionId]);
            }
            $count = $conn->first('SELECT vote_count FROM session_questions WHERE id = ?', [$questionId]);
            return ['vote_count' => (int) ($count['vote_count'] ?? 0)];
        });
    }

    public static function ask(string $conferenceId, string $sessionId, string $userId, array $input): string
    {
        $registration = Db::pool()->first(
            "SELECT id FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1",
            [$conferenceId, $userId],
        );
        if ($registration === null) {
            throw new \App\Core\ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        }
        $session = Db::pool()->first(
            'SELECT id, title, status, starts_at, ends_at FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }
        $settings = Db::pool()->first('SELECT qa_minutes_after_end FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $minutes = $settings === null ? 30 : (int) $settings['qa_minutes_after_end'];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $opens = self::date($session['starts_at']);
        $closes = self::date($session['ends_at'])->modify('+' . $minutes . ' minutes');
        if ($session['status'] === 'cancelled') {
            throw new \App\Core\ForbiddenError('This session has been cancelled.');
        }
        if ($now < $opens) {
            throw new \App\Core\ForbiddenError('Questions open when the session starts.');
        }
        if ($now > $closes) {
            throw new \App\Core\ForbiddenError('Questions for this session are closed.');
        }

        $presentationId = $input['presentation_id'] ?? null;
        if ($presentationId !== null && Db::pool()->first('SELECT 1 AS allowed FROM presentations WHERE id = ? AND session_id = ? LIMIT 1', [$presentationId, $sessionId]) === null) {
            throw new BadRequestError('Choose a talk from this session.', ['presentation_id' => 'Choose a talk from this session.']);
        }

        return (string) Db::tx($userId, static function (\App\Db\Connection $conn) use ($conferenceId, $sessionId, $userId, $input, $now): string {
            $conn->first('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $count = $conn->first('SELECT COUNT(*) AS n FROM session_questions WHERE session_id = ? AND user_id = ?', [$sessionId, $userId]);
            if ((int) ($count['n'] ?? 0) >= 5) {
                throw new ConflictError('You can ask up to 5 questions in one session.');
            }
            $recent = $conn->first(
                'SELECT 1 AS present FROM session_questions WHERE conference_id = ? AND user_id = ? AND created_at > ? LIMIT 1',
                [$conferenceId, $userId, $now->modify('-15 seconds')],
            );
            if ($recent !== null) {
                throw new AppError(429, 'Please wait 15 seconds between questions.');
            }
            $id = (string) ($conn->first('SELECT UUID() AS id')['id'] ?? '');
            if ($id === '') throw new \RuntimeException('Could not allocate a question id.');
            $conn->run(
                'INSERT INTO session_questions (id, conference_id, session_id, presentation_id, user_id, body, is_anonymous) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $sessionId, $input['presentation_id'] ?? null, $userId, $input['body'], $input['is_anonymous'] ?? false],
            );
            return $id;
        });
    }

    public static function listForAudience(string $conferenceId, string $sessionId, string $userId, mixed $sort): array
    {
        $session = Db::pool()->first(
            'SELECT id, title, status, starts_at, ends_at FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }

        $settings = Db::pool()->first('SELECT qa_minutes_after_end FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $minutes = $settings === null ? 30 : (int) $settings['qa_minutes_after_end'];
        $opens = self::date($session['starts_at']);
        $ends = self::date($session['ends_at']);
        $closes = $ends->modify('+' . $minutes . ' minutes');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $window = [
            'opens_at' => Json::isoDate($opens),
            'closes_at' => Json::isoDate($closes),
            'open' => $now >= $opens && $now <= $closes,
        ];

        $ordering = $sort === 'recent' ? 'q.created_at DESC' : 'q.vote_count DESC, q.created_at ASC';
        $rows = Db::query(
            "SELECT q.id, q.body, q.is_anonymous, q.user_id, q.status, q.vote_count, q.presentation_id, q.created_at,
                    u.full_name,
                    EXISTS (SELECT 1 FROM session_question_votes v WHERE v.question_id = q.id AND v.user_id = ?) AS voted_by_me
             FROM session_questions q JOIN users u ON u.id = q.user_id
             WHERE q.conference_id = ? AND q.session_id = ?
               AND (q.status IN ('visible', 'answered') OR (q.status = 'hidden' AND q.user_id = ?))
             ORDER BY {$ordering}",
            [$userId, $conferenceId, $sessionId, $userId],
        );
        $count = Db::pool()->first(
            'SELECT COUNT(*) AS n FROM session_questions WHERE session_id = ? AND user_id = ?',
            [$sessionId, $userId],
        );

        return [
            'session' => ['id' => $session['id'], 'title' => $session['title']],
            'window' => $window,
            'my_count' => (int) ($count['n'] ?? 0),
            'limit' => 5,
            'questions' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'body' => $row['body'],
                'author_name' => (bool) $row['is_anonymous'] ? null : $row['full_name'],
                'is_mine' => (string) $row['user_id'] === $userId,
                'status' => $row['status'],
                'vote_count' => (int) $row['vote_count'],
                'voted_by_me' => (bool) $row['voted_by_me'],
                'presentation_id' => $row['presentation_id'],
                'created_at' => Json::isoDate(self::date($row['created_at'])),
            ], $rows),
        ];
    }

    public static function listForModerator(string $conferenceId, string $sessionId, string $userId, mixed $sort, ?string $status): array
    {
        SessionScope::assertConferenceInSession($conferenceId);
        $session = Db::pool()->first(
            'SELECT id, title, status, starts_at, ends_at FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }

        if (!AuthService::isPlatformAdmin($userId)) {
            $permissions = AuthService::getConferencePermissions($userId, $conferenceId);
            $canModerate = isset($permissions['audience.moderate']);
            if (!$canModerate) {
                $chair = Db::pool()->first('SELECT 1 AS allowed FROM session_chairs WHERE session_id = ? AND user_id = ? LIMIT 1', [$sessionId, $userId]);
                if ($chair === null) {
                    throw new \App\Core\ForbiddenError('Only the session chair or the organisers can moderate these questions.');
                }
            }
        }

        $settings = Db::pool()->first('SELECT qa_minutes_after_end FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $minutes = $settings === null ? 30 : (int) $settings['qa_minutes_after_end'];
        $opens = self::date($session['starts_at']);
        $ends = self::date($session['ends_at']);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $window = [
            'opens_at' => Json::isoDate($opens),
            'closes_at' => Json::isoDate($ends->modify('+' . $minutes . ' minutes')),
            'open' => $now >= $opens && $now <= $ends->modify('+' . $minutes . ' minutes'),
        ];
        $ordering = $sort === 'recent' ? 'q.created_at DESC' : 'q.vote_count DESC, q.created_at ASC';
        $sql = "SELECT q.id, q.body, q.is_anonymous, q.status, q.vote_count, q.presentation_id, q.created_at, q.moderated_at, u.full_name
                FROM session_questions q JOIN users u ON u.id = q.user_id
                WHERE q.conference_id = ? AND q.session_id = ? AND q.status <> 'deleted'";
        $params = [$conferenceId, $sessionId];
        if ($status !== null) {
            $sql .= ' AND q.status = ?';
            $params[] = $status;
        }
        $rows = Db::query($sql . ' ORDER BY ' . $ordering, $params);

        return [
            'session' => [
                'id' => $session['id'],
                'title' => $session['title'],
                'starts_at' => Json::isoDate($opens),
                'ends_at' => Json::isoDate($ends),
            ],
            'window' => $window,
            'questions' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'body' => $row['body'],
                'author_name' => (bool) $row['is_anonymous'] ? null : $row['full_name'],
                'status' => $row['status'],
                'vote_count' => (int) $row['vote_count'],
                'presentation_id' => $row['presentation_id'],
                'created_at' => Json::isoDate(self::date($row['created_at'])),
                'moderated_at' => $row['moderated_at'] === null ? null : Json::isoDate(self::date($row['moderated_at'])),
            ], $rows),
        ];
    }

    private static function date(mixed $value): \DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}

