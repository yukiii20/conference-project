<?php

declare(strict_types=1);

namespace App\Modules\Live;

use App\Core\AppError;
use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\ForbiddenError;
use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;
use App\Support\Csv;
use App\Support\LiveCache;

/**
 * Session polls: draft -> open -> closed (never reopened, options frozen once opened; database triggers enforce
 * both). One ballot per person per poll (primary key); a changed vote replaces the ballot's options only when the
 * poll allows it. Voting order: poll row FOR SHARE (a concurrent close waits for, or is waited on by, the vote),
 * then the ballot row. Results are per-option totals only; who voted for what is never returned.
 */
final class PollService
{
    private const COLUMNS = 'p.id, p.conference_id, p.session_id, p.question, p.allow_multiple, p.max_choices, p.allow_vote_change, p.results_visibility, p.status, p.opened_at, p.closed_at, p.created_at';

    private static function load(Connection $conn, string $conferenceId, string $sessionId, string $pollId, string $lock = ''): array
    {
        $poll = $conn->first('SELECT ' . self::COLUMNS . ' FROM session_polls p WHERE p.id = ? AND p.conference_id = ? AND p.session_id = ? LIMIT 1' . $lock, [$pollId, $conferenceId, $sessionId]);
        if ($poll === null) {
            throw new NotFoundError('This poll does not exist.');
        }
        return $poll;
    }

    /** @param list<string> $options */
    private static function validate(array $in): void
    {
        $labels = array_map(static fn ($o) => trim((string) $o), $in['options']);
        if (count(array_unique(array_map('mb_strtolower', $labels))) !== count($labels)) {
            throw new BadRequestError('Each answer option must be different.', ['options' => 'Each answer option must be different.']);
        }
        if (!$in['allow_multiple'] && ($in['max_choices'] ?? null) !== null) {
            throw new BadRequestError('A limit on choices needs multiple choice.', ['max_choices' => 'A limit on choices needs multiple choice.']);
        }
        if (($in['max_choices'] ?? null) !== null && $in['max_choices'] > count($labels)) {
            throw new BadRequestError('The limit is higher than the number of options.', ['max_choices' => 'The limit is higher than the number of options.']);
        }
    }

    public static function create(string $actor, string $conferenceId, string $sessionId, array $in, array $ctx): array
    {
        self::validate($in);
        return Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $in, $ctx): array {
            $id = Crypto::uuid();
            $conn->run(
                'INSERT INTO session_polls (id, conference_id, session_id, question, allow_multiple, max_choices, allow_vote_change, results_visibility, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $sessionId, $in['question'], $in['allow_multiple'] ? 1 : 0, $in['max_choices'] ?? null, $in['allow_vote_change'] ? 1 : 0, $in['results_visibility'], $actor],
            );
            self::writeOptions($conn, $id, $in['options']);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.create', 'entityType' => 'session_polls', 'entityId' => $id, 'newValues' => ['session_id' => $sessionId, 'question' => $in['question'], 'options' => count($in['options'])]] + $ctx);
            return ['id' => $id];
        });
    }

    /** Draft polls only; options are replaced as a whole (the trigger refuses this for an opened poll anyway). */
    public static function update(string $actor, string $conferenceId, string $sessionId, string $pollId, array $in, array $ctx): void
    {
        self::validate($in);
        Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $pollId, $in, $ctx): void {
            $poll = self::load($conn, $conferenceId, $sessionId, $pollId, ' FOR UPDATE');
            if ($poll['status'] !== 'draft') {
                throw new ConflictError('A poll cannot be edited after it has been opened.');
            }
            $conn->run(
                'UPDATE session_polls SET question = ?, allow_multiple = ?, max_choices = ?, allow_vote_change = ?, results_visibility = ? WHERE id = ?',
                [$in['question'], $in['allow_multiple'] ? 1 : 0, $in['max_choices'] ?? null, $in['allow_vote_change'] ? 1 : 0, $in['results_visibility'], $pollId],
            );
            $conn->run('DELETE FROM session_poll_options WHERE poll_id = ?', [$pollId]);
            self::writeOptions($conn, $pollId, $in['options']);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.update', 'entityType' => 'session_polls', 'entityId' => $pollId, 'newValues' => ['question' => $in['question'], 'options' => count($in['options'])]] + $ctx);
        });
        LiveCache::forget(LiveCache::pollKey($conferenceId, $pollId));
    }

    private static function writeOptions(Connection $conn, string $pollId, array $options): void
    {
        foreach (array_values($options) as $i => $label) {
            $conn->run('INSERT INTO session_poll_options (id, poll_id, label, position) VALUES (?, ?, ?, ?)', [Crypto::uuid(), $pollId, trim((string) $label), $i + 1]);
        }
    }

    public static function deleteDraft(string $actor, string $conferenceId, string $sessionId, string $pollId, array $ctx): void
    {
        Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $pollId, $ctx): void {
            $poll = self::load($conn, $conferenceId, $sessionId, $pollId, ' FOR UPDATE');
            if ($poll['status'] !== 'draft') {
                throw new ConflictError('Opened polls are kept as a record; close it instead.');
            }
            $conn->run('DELETE FROM session_polls WHERE id = ?', [$pollId]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.delete_draft', 'entityType' => 'session_polls', 'entityId' => $pollId, 'oldValues' => ['question' => $poll['question']]] + $ctx);
        });
        LiveCache::forget(LiveCache::pollKey($conferenceId, $pollId));
    }

    /** One open poll per session at a time keeps the audience screen unambiguous. */
    public static function open(string $actor, string $conferenceId, string $sessionId, string $pollId, array $ctx): void
    {
        Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $pollId, $ctx): void {
            $session = $conn->first('SELECT status FROM conference_sessions WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE', [$sessionId, $conferenceId]);
            if ($session === null) {
                throw new NotFoundError('This session does not exist.');
            }
            if ($session['status'] === 'cancelled') {
                throw new ConflictError('This session has been cancelled.');
            }
            $poll = self::load($conn, $conferenceId, $sessionId, $pollId, ' FOR UPDATE');
            if ($poll['status'] !== 'draft') {
                throw new ConflictError($poll['status'] === 'open' ? 'This poll is already open.' : 'A closed poll cannot be reopened.');
            }
            if ((int) ($conn->first('SELECT COUNT(*) n FROM session_poll_options WHERE poll_id = ?', [$pollId])['n'] ?? 0) < 2) {
                throw new BadRequestError('A poll needs at least two answer options.');
            }
            if ($conn->first("SELECT id FROM session_polls WHERE session_id = ? AND status = 'open' LIMIT 1", [$sessionId]) !== null) {
                throw new ConflictError('Another poll is open in this session. Close it first.');
            }
            $conn->run("UPDATE session_polls SET status = 'open', opened_at = NOW(3) WHERE id = ?", [$pollId]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.open', 'entityType' => 'session_polls', 'entityId' => $pollId] + $ctx);
        });
        LiveCache::forget(LiveCache::pollKey($conferenceId, $pollId));
    }

    public static function close(string $actor, string $conferenceId, string $sessionId, string $pollId, array $ctx): void
    {
        Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $pollId, $ctx): void {
            $poll = self::load($conn, $conferenceId, $sessionId, $pollId, ' FOR UPDATE');
            if ($poll['status'] !== 'open') {
                throw new ConflictError($poll['status'] === 'draft' ? 'This poll has not been opened.' : 'This poll is already closed.');
            }
            $conn->run("UPDATE session_polls SET status = 'closed', closed_at = NOW(3) WHERE id = ?", [$pollId]);
            $ballots = (int) ($conn->first('SELECT COUNT(*) n FROM session_poll_ballots WHERE poll_id = ?', [$pollId])['n'] ?? 0);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.close', 'entityType' => 'session_polls', 'entityId' => $pollId, 'newValues' => ['ballots' => $ballots]] + $ctx);
        });
        // Final results are exact from the first read after closing.
        LiveCache::forget(LiveCache::pollKey($conferenceId, $pollId));
    }

    public static function setVisibility(string $actor, string $conferenceId, string $sessionId, string $pollId, string $visibility, array $ctx): void
    {
        Db::txRetry($actor, static function (Connection $conn) use ($actor, $conferenceId, $sessionId, $pollId, $visibility, $ctx): void {
            $poll = self::load($conn, $conferenceId, $sessionId, $pollId, ' FOR UPDATE');
            if ($poll['results_visibility'] === $visibility) return;
            $conn->run('UPDATE session_polls SET results_visibility = ? WHERE id = ?', [$visibility, $pollId]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conferenceId, 'action' => 'poll.visibility', 'entityType' => 'session_polls', 'entityId' => $pollId, 'oldValues' => ['results_visibility' => $poll['results_visibility']], 'newValues' => ['results_visibility' => $visibility]] + $ctx);
        });
        LiveCache::forget(LiveCache::pollKey($conferenceId, $pollId));
    }

    /**
     * Records a ballot. Eligibility: a confirmed registration for this conference (checked by the caller together
     * with the audience permission), the poll open by the server clock, a session that is not cancelled.
     * @param list<string> $optionIds
     */
    public static function vote(string $userId, string $conferenceId, string $pollId, array $optionIds): array
    {
        $optionIds = array_values(array_unique($optionIds));
        Db::txRetry($userId, static function (Connection $conn) use ($userId, $conferenceId, $pollId, $optionIds): void {
            $poll = $conn->first(
                'SELECT p.id, p.status, p.allow_multiple, p.max_choices, p.allow_vote_change, s.status AS session_status
                 FROM session_polls p JOIN conference_sessions s ON s.id = p.session_id
                 WHERE p.id = ? AND p.conference_id = ? LIMIT 1 FOR SHARE',
                [$pollId, $conferenceId],
            );
            if ($poll === null || $poll['status'] === 'draft') {
                throw new NotFoundError('This poll does not exist.');
            }
            if ($poll['status'] !== 'open' || $poll['session_status'] === 'cancelled') {
                throw new AppError(409, 'Voting on this poll has closed.', null, 'poll_closed');
            }
            if ($optionIds === []) {
                throw new BadRequestError('Choose an answer.');
            }
            if (!$poll['allow_multiple'] && count($optionIds) !== 1) {
                throw new BadRequestError('Choose one answer.');
            }
            if ($poll['max_choices'] !== null && count($optionIds) > (int) $poll['max_choices']) {
                throw new BadRequestError('Choose at most ' . (int) $poll['max_choices'] . ' answers.');
            }
            $placeholders = implode(',', array_fill(0, count($optionIds), '?'));
            $valid = (int) ($conn->first("SELECT COUNT(*) n FROM session_poll_options WHERE poll_id = ? AND id IN ({$placeholders})", [$pollId, ...$optionIds])['n'] ?? 0);
            if ($valid !== count($optionIds)) {
                throw new BadRequestError('Choose answers from this poll.');
            }
            // No locking read of a ballot that may not exist yet (that takes a gap lock, and two neighbouring voters'
            // gap locks deadlock on insert). The ballot's primary key decides "first vote" by itself.
            $first = true;
            try {
                $conn->run('INSERT INTO session_poll_ballots (poll_id, user_id) VALUES (?, ?)', [$pollId, $userId]);
            } catch (DbError $e) {
                if ($e->errno !== 1062) {
                    throw $e;
                }
                $first = false;
            }
            if ($first) {
                foreach ($optionIds as $optionId) {
                    $conn->run('INSERT INTO session_poll_votes (poll_id, user_id, option_id) VALUES (?, ?, ?)', [$pollId, $userId, $optionId]);
                }
                return;
            }
            if (!$poll['allow_vote_change']) {
                throw new AppError(409, 'You have already voted in this poll.', null, 'already_voted');
            }
            // A permitted change: the ballot row exists, so this lock is a plain record lock that serialises only this
            // person's changes. Only options that differ are touched, each by its exact key (no range, no gap lock).
            $conn->first('SELECT poll_id FROM session_poll_ballots WHERE poll_id = ? AND user_id = ? FOR UPDATE', [$pollId, $userId]);
            $old = array_column($conn->query('SELECT option_id FROM session_poll_votes WHERE poll_id = ? AND user_id = ?', [$pollId, $userId]), 'option_id');
            foreach (array_diff($old, $optionIds) as $optionId) {
                $conn->run('DELETE FROM session_poll_votes WHERE poll_id = ? AND user_id = ? AND option_id = ?', [$pollId, $userId, $optionId]);
            }
            foreach (array_diff($optionIds, $old) as $optionId) {
                $conn->run('INSERT INTO session_poll_votes (poll_id, user_id, option_id) VALUES (?, ?, ?)', [$pollId, $userId, $optionId]);
            }
            $conn->run('UPDATE session_poll_ballots SET updated_at = NOW(3) WHERE poll_id = ? AND user_id = ?', [$pollId, $userId]);
        });
        return ['message' => 'Your vote has been recorded.', 'my_choices' => $optionIds];
    }

    /** Per-option totals and the number of ballots. One indexed GROUP BY over this poll's rows. */
    public static function results(Connection $conn, string $pollId): array
    {
        $options = $conn->query(
            'SELECT o.id, o.label, o.position, COUNT(v.user_id) AS votes
             FROM session_poll_options o LEFT JOIN session_poll_votes v ON v.poll_id = o.poll_id AND v.option_id = o.id
             WHERE o.poll_id = ? GROUP BY o.id, o.label, o.position ORDER BY o.position',
            [$pollId],
        );
        $ballots = (int) ($conn->first('SELECT COUNT(*) n FROM session_poll_ballots WHERE poll_id = ?', [$pollId])['n'] ?? 0);
        return [
            'ballots' => $ballots,
            'options' => array_map(static fn (array $o): array => ['id' => $o['id'], 'label' => $o['label'], 'votes' => (int) $o['votes']], $options),
        ];
    }

    private static function shape(Connection $conn, array $poll, string $mode, ?string $userId): array
    {
        $out = [
            'id' => $poll['id'], 'question' => $poll['question'], 'status' => $poll['status'],
            'allow_multiple' => (bool) $poll['allow_multiple'], 'max_choices' => $poll['max_choices'] === null ? null : (int) $poll['max_choices'],
            'allow_vote_change' => (bool) $poll['allow_vote_change'], 'results_visibility' => $poll['results_visibility'],
            'opened_at' => $poll['opened_at'] === null ? null : Json::isoDate(self::utc($poll['opened_at'])),
            'closed_at' => $poll['closed_at'] === null ? null : Json::isoDate(self::utc($poll['closed_at'])),
        ];
        // Totals are shared by everyone watching: cached for 2 s (cleared when the poll opens, closes or changes).
        $results = LiveCache::remember(LiveCache::pollKey((string) $poll['conference_id'], (string) $poll['id']), 2000, static fn () => self::results($conn, (string) $poll['id']));
        $visible = $mode === 'moderator'
            || $poll['results_visibility'] === 'live'
            || ($poll['results_visibility'] === 'after_close' && $poll['status'] === 'closed');
        $out['options'] = array_map(static fn (array $o): array => ['id' => $o['id'], 'label' => $o['label']] + ($visible ? ['votes' => $o['votes']] : []), $results['options']);
        $out['ballots'] = $results['ballots'];
        $out['results_visible'] = $visible;
        if ($mode === 'audience' && $userId !== null) {
            $out['my_choices'] = array_column($conn->query('SELECT option_id FROM session_poll_votes WHERE poll_id = ? AND user_id = ?', [$poll['id'], $userId]), 'option_id');
        }
        return $out;
    }

    /** All polls of a session for its moderators (newest first), with results. */
    public static function forModerator(string $conferenceId, string $sessionId): array
    {
        $conn = Db::pool();
        $polls = $conn->query('SELECT ' . self::COLUMNS . ' FROM session_polls p WHERE p.conference_id = ? AND p.session_id = ? ORDER BY p.created_at DESC LIMIT 100', [$conferenceId, $sessionId]);
        return array_map(static fn (array $p): array => self::shape($conn, $p, 'moderator', null), $polls);
    }

    /** The open poll, else the most recent closed one (last 3 hours), for the audience and the projector. */
    public static function current(string $conferenceId, string $sessionId, string $mode, ?string $userId): ?array
    {
        $conn = Db::pool();
        $poll = $conn->first(
            'SELECT ' . self::COLUMNS . " FROM session_polls p WHERE p.conference_id = ? AND p.session_id = ?
               AND (p.status = 'open' OR (p.status = 'closed' AND p.closed_at > NOW(3) - INTERVAL 3 HOUR))
             ORDER BY p.status = 'open' DESC, p.closed_at DESC LIMIT 1",
            [$conferenceId, $sessionId],
        );
        return $poll === null ? null : self::shape($conn, $poll, $mode, $userId);
    }

    /** Aggregate results only (no ballots, no names). */
    public static function exportCsv(string $conferenceId, string $sessionId, string $pollId): string
    {
        $conn = Db::pool();
        $poll = self::load($conn, $conferenceId, $sessionId, $pollId);
        if ($poll['status'] === 'draft') {
            throw new ForbiddenError('A draft poll has no results.');
        }
        $results = self::results($conn, $pollId);
        $out = "\xEF\xBB\xBF" . Csv::row(['Poll', (string) $poll['question']]) . "\r\n" . Csv::row(['Ballots', $results['ballots']]) . "\r\n" . Csv::row(['Option', 'Votes', 'Share of ballots']) . "\r\n";
        foreach ($results['options'] as $o) {
            $out .= Csv::row([(string) $o['label'], $o['votes'], $results['ballots'] === 0 ? '0%' : round($o['votes'] * 100 / $results['ballots'], 1) . '%']) . "\r\n";
        }
        return $out;
    }

    private static function utc(mixed $value): \DateTimeImmutable
    {
        return $value instanceof \DateTimeInterface
            ? \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))
            : new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC'));
    }
}
