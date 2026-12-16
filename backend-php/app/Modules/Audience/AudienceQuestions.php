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
use App\Support\Csv;
use App\Support\LiveCache;

/**
 * Session Q&A. Questions are plain text (stored as typed, rendered as text by the client; never HTML).
 * Room state: a session without live settings is open from its start until qa_minutes_after_end after its end
 * (unchanged); a moderator can open or close it explicitly and can require approval before questions are shown.
 * user_id is always kept, also for "anonymous" questions: moderators and the system know who asked.
 */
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

    /** Session row + its Q&A room settings (404 for drafts and other conferences). */
    public static function session(string $conferenceId, string $sessionId): array
    {
        $session = Db::pool()->first(
            'SELECT s.id, s.title, s.status, s.starts_at, s.ends_at, l.qa_state, l.qa_premoderation
             FROM conference_sessions s LEFT JOIN session_live_settings l ON l.session_id = s.id
             WHERE s.id = ? AND s.conference_id = ? LIMIT 1',
            [$sessionId, $conferenceId],
        );
        if ($session === null || $session['status'] === 'draft') {
            throw new NotFoundError('This session does not exist.');
        }
        return $session;
    }

    /** Whether questions and votes are accepted now, by the server clock. */
    public static function room(string $conferenceId, array $session): array
    {
        $settings = Db::pool()->first('SELECT qa_minutes_after_end FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId]);
        $minutes = $settings === null ? 30 : (int) $settings['qa_minutes_after_end'];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $opens = self::date($session['starts_at']);
        $closes = self::date($session['ends_at'])->modify('+' . $minutes . ' minutes');
        $state = (string) ($session['qa_state'] ?? 'scheduled');
        $open = match ($state) {
            'open' => true,
            'closed' => false,
            default => $now >= $opens && $now <= $closes,
        };
        if ($session['status'] === 'cancelled') {
            $open = false;
        }
        return [
            'state' => $state, 'open' => $open, 'premoderation' => (bool) ($session['qa_premoderation'] ?? false),
            'opens_at' => Json::isoDate($opens), 'closes_at' => Json::isoDate($closes), 'before_start' => $state === 'scheduled' && $now < $opens,
        ];
    }

    private static function assertRoomOpen(string $conferenceId, array $session): array
    {
        $room = self::room($conferenceId, $session);
        if ($session['status'] === 'cancelled') throw new \App\Core\ForbiddenError('This session has been cancelled.');
        if (!$room['open']) {
            throw new \App\Core\ForbiddenError($room['before_start'] ? 'Questions open when the session starts.' : 'Questions for this session are closed.');
        }
        return $room;
    }

    private static function assertConfirmed(string $conferenceId, string $userId): void
    {
        $registration = Db::pool()->first(
            "SELECT id FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1",
            [$conferenceId, $userId],
        );
        if ($registration === null) {
            throw new \App\Core\ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        }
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
        Db::txRetry($actorUserId, static function (\App\Db\Connection $conn) use ($actorUserId, $conferenceId, $sessionId, $questionId, $status, $question, $ctx): void {
            $conn->run(
                'UPDATE session_questions SET status = ?, moderated_by = ?, moderated_at = NOW(3), answered_at = IF(? = \'answered\', NOW(3), answered_at) WHERE id = ?',
                [$status, $actorUserId, $status, $questionId],
            );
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
        LiveCache::forget(...LiveCache::questionKeys($conferenceId, $sessionId));
    }

    public static function highlight(string $actorUserId, string $conferenceId, string $sessionId, string $questionId, bool $on, array $ctx = []): void
    {
        Db::txRetry($actorUserId, static function (\App\Db\Connection $conn) use ($actorUserId, $conferenceId, $sessionId, $questionId, $on, $ctx): void {
            $question = $conn->first('SELECT id, status, is_highlighted FROM session_questions WHERE id = ? AND conference_id = ? AND session_id = ? LIMIT 1 FOR UPDATE', [$questionId, $conferenceId, $sessionId]);
            if ($question === null || $question['status'] === 'deleted') {
                throw new NotFoundError('This question does not exist.');
            }
            if ($on && in_array($question['status'], ['hidden', 'pending'], true)) {
                throw new BadRequestError('Approve the question before highlighting it.');
            }
            if ((bool) $question['is_highlighted'] === $on) return;
            $conn->run('UPDATE session_questions SET is_highlighted = ?, moderated_by = ?, moderated_at = NOW(3) WHERE id = ?', [$on ? 1 : 0, $actorUserId, $questionId]);
            Audit::insert($conn, [
                'actorUserId' => $actorUserId, 'conferenceId' => $conferenceId, 'action' => 'qa.question_highlighted',
                'entityType' => 'session_questions', 'entityId' => $questionId, 'newValues' => ['highlighted' => $on, 'session_id' => $sessionId],
                'ipAddress' => $ctx['ipAddress'] ?? null, 'userAgent' => $ctx['userAgent'] ?? null,
            ]);
        });
        LiveCache::forget(...LiveCache::questionKeys($conferenceId, $sessionId));
    }

    public static function setVote(string $conferenceId, string $questionId, string $userId, bool $vote): array
    {
        self::assertConfirmed($conferenceId, $userId);
        $question = Db::pool()->first(
            'SELECT id, conference_id, session_id, user_id, status FROM session_questions WHERE id = ? AND conference_id = ? LIMIT 1',
            [$questionId, $conferenceId],
        );
        if ($question === null || in_array($question['status'], ['deleted', 'hidden', 'pending'], true)) {
            throw new NotFoundError('This question does not exist.');
        }
        if ((string) $question['user_id'] === $userId) {
            throw new BadRequestError("You can't vote for your own question.");
        }
        self::assertRoomOpen($conferenceId, self::session($conferenceId, (string) $question['session_id']));

        $result = Db::txRetry($userId, static function (\App\Db\Connection $conn) use ($questionId, $userId, $vote): array {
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
        // Votes clear the shared list too, so a voter never sees their own vote missing on the next refresh.
        LiveCache::forget(...LiveCache::questionKeys($conferenceId, (string) $question['session_id']));
        return $result;
    }

    /** @return array{id:string,status:string} */
    public static function ask(string $conferenceId, string $sessionId, string $userId, array $input): array
    {
        self::assertConfirmed($conferenceId, $userId);
        $session = self::session($conferenceId, $sessionId);
        $room = self::assertRoomOpen($conferenceId, $session);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $presentationId = $input['presentation_id'] ?? null;
        if ($presentationId !== null && Db::pool()->first('SELECT 1 AS allowed FROM presentations WHERE id = ? AND session_id = ? LIMIT 1', [$presentationId, $sessionId]) === null) {
            throw new BadRequestError('Choose a talk from this session.', ['presentation_id' => 'Choose a talk from this session.']);
        }
        $status = $room['premoderation'] ? 'pending' : 'visible';

        $id = (string) Db::txRetry($userId, static function (\App\Db\Connection $conn) use ($conferenceId, $sessionId, $userId, $input, $now, $status): string {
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
            // The same text twice in one session is almost always a double submission.
            if ($conn->first("SELECT 1 AS present FROM session_questions WHERE session_id = ? AND user_id = ? AND body = ? AND status <> 'deleted' LIMIT 1", [$sessionId, $userId, $input['body']]) !== null) {
                throw new ConflictError('You have already asked this question.');
            }
            $id = (string) ($conn->first('SELECT UUID() AS id')['id'] ?? '');
            if ($id === '') throw new \RuntimeException('Could not allocate a question id.');
            $conn->run(
                'INSERT INTO session_questions (id, conference_id, session_id, presentation_id, user_id, body, is_anonymous, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $sessionId, $input['presentation_id'] ?? null, $userId, $input['body'], $input['is_anonymous'] ?? false, $status],
            );
            return $id;
        });
        LiveCache::forget(...LiveCache::questionKeys($conferenceId, $sessionId));
        return ['id' => $id, 'status' => $status];
    }

    public static function listForAudience(string $conferenceId, string $sessionId, string $userId, mixed $sort): array
    {
        $session = self::session($conferenceId, $sessionId);
        $room = self::room($conferenceId, $session);
        $window = ['opens_at' => $room['opens_at'], 'closes_at' => $room['closes_at'], 'open' => $room['open']];

        $ordering = $sort === 'recent' ? 'q.created_at DESC' : 'q.vote_count DESC, q.created_at ASC';
        $rows = Db::query(
            "SELECT q.id, q.body, q.is_anonymous, q.user_id, q.status, q.vote_count, q.presentation_id, q.created_at,
                    u.full_name,
                    EXISTS (SELECT 1 FROM session_question_votes v WHERE v.question_id = q.id AND v.user_id = ?) AS voted_by_me
             FROM session_questions q JOIN users u ON u.id = q.user_id
             WHERE q.conference_id = ? AND q.session_id = ?
               AND (q.status IN ('visible', 'answered') OR (q.status IN ('hidden', 'pending') AND q.user_id = ?))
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
        self::assertCanModerate($userId, $conferenceId, $sessionId);
        $session = self::session($conferenceId, $sessionId);
        $room = self::room($conferenceId, $session);
        $window = ['opens_at' => $room['opens_at'], 'closes_at' => $room['closes_at'], 'open' => $room['open']];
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
                'starts_at' => Json::isoDate(self::date($session['starts_at'])),
                'ends_at' => Json::isoDate(self::date($session['ends_at'])),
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

    /**
     * Questions for the live views (2026-12-15). $mode: 'audience' (approved + the viewer's own), 'moderator'
     * (everything but deleted, with the asker's name even when anonymous is chosen: moderators are told this),
     * 'display' (approved only, never any name: a projector is public).
     * The approved list is the same for everyone in the session, so it comes from LiveCache (2 s, cleared after
     * every question change and vote); the viewer's own questions and votes always come from MySQL.
     */
    public static function live(string $conferenceId, string $sessionId, string $userId, string $mode, string $sort): array
    {
        $sort = $sort === 'recent' ? 'recent' : 'votes';
        if ($mode === 'moderator') {
            $rows = Db::query(
                "SELECT q.id, q.body, q.is_anonymous, q.status, q.vote_count, q.is_highlighted, q.created_at, q.answered_at, u.full_name
                 FROM session_questions q JOIN users u ON u.id = q.user_id
                 WHERE q.conference_id = ? AND q.session_id = ? AND q.status <> 'deleted'
                 ORDER BY " . self::ordering($sort) . ' LIMIT 300',
                [$conferenceId, $sessionId],
            );
            return array_map(static fn (array $r): array => self::format($r) + ['is_anonymous' => (bool) $r['is_anonymous'], 'asked_by' => $r['full_name']], $rows);
        }
        $shared = LiveCache::remember(LiveCache::questionsKey($conferenceId, $sessionId, $sort), 2000, static fn (): array => array_map(
            self::format(...),
            Db::query(
                "SELECT q.id, q.body, q.is_anonymous, q.status, q.vote_count, q.is_highlighted, q.created_at, q.answered_at, u.full_name
                 FROM session_questions q JOIN users u ON u.id = q.user_id
                 WHERE q.conference_id = ? AND q.session_id = ? AND q.status IN ('visible', 'answered')
                 ORDER BY " . self::ordering($sort) . ' LIMIT 300',
                [$conferenceId, $sessionId],
            ),
        ));
        if ($mode === 'display') {
            return array_map(static function (array $q): array { unset($q['author_name']); return $q; }, $shared);
        }
        // The viewer's own questions (index user_id, session_id) and votes (index user_id): small, never cached.
        $own = Db::query(
            "SELECT q.id, q.body, q.is_anonymous, q.status, q.vote_count, q.is_highlighted, q.created_at, q.answered_at, u.full_name
             FROM session_questions q JOIN users u ON u.id = q.user_id
             WHERE q.user_id = ? AND q.session_id = ? AND q.conference_id = ? AND q.status <> 'deleted'",
            [$userId, $sessionId, $conferenceId],
        );
        $mine = array_fill_keys(array_column($own, 'id'), true);
        $voted = array_fill_keys(array_column(Db::query(
            'SELECT v.question_id FROM session_question_votes v JOIN session_questions q ON q.id = v.question_id WHERE v.user_id = ? AND q.session_id = ?',
            [$userId, $sessionId],
        ), 'question_id'), true);
        $list = [];
        foreach ($shared as $q) {
            $list[] = $q + ['is_mine' => isset($mine[$q['id']]), 'voted_by_me' => isset($voted[$q['id']])];
        }
        $extra = false;
        foreach ($own as $r) {
            if (in_array($r['status'], ['hidden', 'pending'], true)) {
                $list[] = json_decode(\App\Core\Json::encode(self::format($r)), true) + ['is_mine' => true, 'voted_by_me' => false];
                $extra = true;
            }
        }
        if ($extra) {
            usort($list, $sort === 'recent'
                ? static fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at'])
                : static fn (array $a, array $b): int => [$b['is_highlighted'], $b['vote_count'], $a['created_at']] <=> [$a['is_highlighted'], $a['vote_count'], $b['created_at']]);
        }
        return $list;
    }

    private static function ordering(string $sort): string
    {
        return $sort === 'recent' ? 'q.created_at DESC' : 'q.is_highlighted DESC, q.vote_count DESC, q.created_at ASC';
    }

    /** One question as the live views send it (no user id; the name only when the asker did not hide it). */
    private static function format(array $row): array
    {
        return [
            'id' => $row['id'], 'body' => $row['body'], 'status' => $row['status'], 'vote_count' => (int) $row['vote_count'],
            'is_highlighted' => (bool) $row['is_highlighted'],
            'created_at' => Json::isoDate(self::date($row['created_at'])),
            'answered_at' => $row['answered_at'] === null ? null : Json::isoDate(self::date($row['answered_at'])),
            'author_name' => (bool) $row['is_anonymous'] ? null : $row['full_name'],
        ];
    }

    /** Moderation history of one session: who approved, hid, answered, highlighted or deleted what. */
    public static function history(string $conferenceId, string $sessionId): array
    {
        return Db::query(
            "SELECT a.action, a.old_values, a.new_values, a.occurred_at, u.full_name AS moderator, q.body
             FROM audit_logs a JOIN session_questions q ON q.id = a.entity_id
             LEFT JOIN users u ON u.id = a.actor_user_id
             WHERE a.entity_type = 'session_questions' AND q.session_id = ? AND q.conference_id = ?
             ORDER BY a.occurred_at DESC LIMIT 200",
            [$sessionId, $conferenceId],
        );
    }

    /** Q&A report for organisers. Anonymous questions stay anonymous here; rejected and deleted are excluded. */
    public static function exportCsv(string $conferenceId, string $sessionId): string
    {
        $rows = Db::query(
            "SELECT q.body, q.is_anonymous, u.full_name, q.status, q.vote_count, q.is_highlighted, q.created_at, q.answered_at
             FROM session_questions q JOIN users u ON u.id = q.user_id
             WHERE q.conference_id = ? AND q.session_id = ? AND q.status IN ('visible', 'answered')
             ORDER BY q.vote_count DESC, q.created_at",
            [$conferenceId, $sessionId],
        );
        $out = "\xEF\xBB\xBF" . Csv::row(['Question', 'Asked by', 'Status', 'Votes', 'Highlighted', 'Asked at (UTC)', 'Answered at (UTC)']) . "\r\n";
        foreach ($rows as $r) {
            $out .= Csv::row([
                (string) $r['body'], (bool) $r['is_anonymous'] ? 'Anonymous' : (string) $r['full_name'], (string) $r['status'],
                (int) $r['vote_count'], $r['is_highlighted'] ? 'Yes' : 'No', self::date($r['created_at'])->format('Y-m-d H:i'),
                $r['answered_at'] === null ? '' : self::date($r['answered_at'])->format('Y-m-d H:i'),
            ]) . "\r\n";
        }
        return $out;
    }

    public static function date(mixed $value): \DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
