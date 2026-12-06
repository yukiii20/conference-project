<?php

declare(strict_types=1);

namespace App\Modules\Reviews;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Auth\SessionScope;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Support\Audit;
use App\Email\EmailQueue;
use App\Support\Notifications;
use App\Support\Log;
use DateTimeImmutable;
use DateTimeZone;

/** Review workflow port. Every public method mirrors one service operation in reviews/service.ts. */
final class ReviewService
{
    public static function listOverview(string $actor, string $conference, array $filters): array
    {
        Guards::assertConferencePermission($actor, $conference, 'submission.read_all');
        $where = ["s.conference_id = ?", "s.status <> 'draft'", 's.deleted_at IS NULL'];
        $params = [$conference];
        foreach (['status' => 's.status', 'track_id' => 's.track_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $where[] = "$column = ?";
                $params[] = $filters[$key];
            }
        }
        if (isset($filters['q']) && $filters['q'] !== '') {
            $where[] = 's.title LIKE ?';
            $params[] = '%' . $filters['q'] . '%';
        }
        // The review figures are computed once per conference and joined, instead of three subqueries per submission
        // (the list returns every submission; measured 14 ms -> 6.5 ms per call with 3,000 submissions and 1,200 reviews,
        // DATABASE_OPTIMIZATION_REPORT.md). Same results: review_assignments.conference_id always equals the submission's
        // (composite foreign key), and COUNT semantics are kept (cancelled assignments with a submitted review still count
        // as completed, exactly as before).
        $rows = Db::query(
            "SELECT s.id, s.submission_code, s.title, s.status, t.name AS track_name, s.submitted_at,
                COALESCE(agg.assignment_count, 0) AS assignment_count,
                COALESCE(agg.completed_count, 0) AS completed_count,
                agg.avg_score
             FROM submissions s JOIN conference_tracks t ON t.id = s.track_id
             LEFT JOIN (
                SELECT ra.submission_id,
                    CAST(SUM(ra.status <> 'cancelled') AS SIGNED) AS assignment_count,
                    CAST(SUM(r.status = 'submitted') AS SIGNED) AS completed_count,
                    AVG(CASE WHEN r.status = 'submitted' THEN r.overall_score END) AS avg_score
                FROM review_assignments ra LEFT JOIN reviews r ON r.assignment_id = ra.id
                WHERE ra.conference_id = ?
                GROUP BY ra.submission_id
             ) agg ON agg.submission_id = s.id
             WHERE " . implode(' AND ', $where) . ' ORDER BY s.updated_at DESC', [$conference, ...$params],
        );
        foreach ($rows as &$row) {
            $row['avg_score'] = $row['avg_score'] === null ? null : (float) $row['avg_score'];
        }
        unset($row);
        return $rows;
    }

    public static function overviewDetail(string $actor, string $conference, string $submission): array
    {
        Guards::assertConferencePermission($actor, $conference, 'submission.read_all');
        self::loadSubmissionInConference($submission, $conference);
        $canSeeReviews = self::hasPermission($actor, $conference, 'review.read_all');
        $core = Db::pool()->first(
            'SELECT id, submission_code, title, abstract, keywords, presentation_preference, status, current_round, submitted_at
             FROM submissions WHERE id = ? LIMIT 1', [$submission],
        );
        $authors = Db::query(
            'SELECT sa.id, sa.full_name, sa.email, sa.affiliation, sa.country, sa.is_corresponding, sa.user_id, u.photo_path
             FROM submission_authors sa LEFT JOIN users u ON u.id = sa.user_id
             WHERE sa.submission_id = ? ORDER BY sa.author_order', [$submission],
        );
        foreach ($authors as &$author) {
            $author['is_corresponding'] = (bool) $author['is_corresponding'];
        }
        unset($author);
        $files = Db::query(
            'SELECT id, file_kind, version, status, original_filename, mime_type, size_bytes, uploaded_at
             FROM submission_files WHERE submission_id = ? ORDER BY file_kind, version DESC', [$submission],
        );
        $fields = $canSeeReviews
            ? 'r.status AS review_status, r.originality, r.quality, r.relevance, r.methodology, r.overall_score, r.confidence,
               r.recommendation, r.comments_to_author, r.confidential_comments'
            : 'r.status AS review_status';
        $assignments = Db::query(
            "SELECT ra.id, ra.status, ra.due_at, ra.reviewer_id, u.full_name AS reviewer_name, u.email AS reviewer_email, $fields
             FROM review_assignments ra JOIN users u ON u.id = ra.reviewer_id
             LEFT JOIN reviews r ON r.assignment_id = ra.id WHERE ra.submission_id = ? ORDER BY ra.assigned_at", [$submission],
        );
        $decisions = Db::query(
            'SELECT id, stage, decision, comments_to_author, internal_notes, decided_at FROM submission_decisions
             WHERE submission_id = ? ORDER BY decided_at DESC', [$submission],
        );
        $history = Db::query(
            'SELECT id, from_status, to_status, reason, changed_at FROM submission_status_history WHERE submission_id = ? ORDER BY changed_at',
            [$submission],
        );
        return ['submission' => $core, 'authors' => $authors, 'files' => $files,
            'assignments' => $assignments, 'decisions' => $decisions, 'status_history' => $history];
    }

    public static function reviewerCandidates(string $actor, string $conference, string $submission): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $sub = self::loadSubmissionInConference($submission, $conference);
        $reviewers = Db::query(
            "SELECT u.id AS user_id, u.full_name, u.email FROM conference_members cm JOIN users u ON u.id = cm.user_id
             WHERE cm.conference_id = ? AND cm.role_code = 'reviewer' AND cm.status = 'active'", [$conference],
        );
        if ($reviewers === []) return [];
        $conflicts = array_column(Db::query('SELECT user_id FROM conflicts_of_interest WHERE submission_id = ?', [$submission]), 'user_id');
        $assigned = array_column(Db::query(
            "SELECT reviewer_id FROM review_assignments WHERE submission_id = ? AND round = ? AND status <> 'cancelled'",
            [$submission, $sub['current_round']],
        ), 'reviewer_id');
        $authors = Db::query('SELECT user_id, email FROM submission_authors WHERE submission_id = ?', [$submission]);
        $authorIds = array_column(array_filter($authors, static fn ($a) => $a['user_id'] !== null), 'user_id');
        $authorEmails = array_map('strtolower', array_column($authors, 'email'));
        $tracks = array_column(Db::query('SELECT user_id FROM reviewer_tracks WHERE conference_id = ? AND track_id = ?',
            [$conference, $sub['track_id']]), 'user_id');
        $loads = [];
        foreach (Db::query("SELECT reviewer_id, COUNT(*) AS n FROM review_assignments
            WHERE conference_id = ? AND status IN ('assigned', 'in_progress') GROUP BY reviewer_id", [$conference]) as $row) {
            $loads[$row['reviewer_id']] = (int) $row['n'];
        }
        $bids = [];
        foreach (Db::query('SELECT reviewer_id, preference FROM review_bids WHERE submission_id = ?', [$submission]) as $row) {
            $bids[$row['reviewer_id']] = $row['preference'];
        }
        return array_map(static fn ($reviewer) => [
            ...$reviewer,
            'has_conflict' => in_array($reviewer['user_id'], $conflicts, true),
            'already_assigned' => in_array($reviewer['user_id'], $assigned, true),
            'is_author_of_submission' => in_array($reviewer['user_id'], $authorIds, true)
                || in_array(strtolower($reviewer['email']), $authorEmails, true) || $reviewer['user_id'] === $sub['created_by'],
            'track_match' => in_array($reviewer['user_id'], $tracks, true),
            'open_assignment_count' => $loads[$reviewer['user_id']] ?? 0,
            'bid' => $bids[$reviewer['user_id']] ?? null,
        ], $reviewers);
    }

    public static function assign(string $actor, string $conference, string $submission, array $input): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $dueAt = self::parseDueAt($input['due_at']);
        return Db::tx($actor, static fn (Connection $conn) => self::insertAssignment(
            $conn, $actor, $conference, $submission, $input['reviewer_id'], $dueAt,
        ));
    }

    private static function insertAssignment(Connection $conn, string $actor, string $conference,
        string $submission, string $reviewerId, DateTimeImmutable $dueAt): array
    {
        $sub = $conn->first(
            'SELECT id, status, current_round, created_by FROM submissions
             WHERE id = ? AND conference_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE', [$submission, $conference],
        ) ?? throw new NotFoundError('This submission does not exist.');
        $reviewer = $conn->first(
            "SELECT u.full_name, u.email FROM conference_members cm JOIN users u ON u.id = cm.user_id
             WHERE cm.conference_id = ? AND cm.user_id = ? AND cm.role_code = 'reviewer' AND cm.status = 'active' LIMIT 1",
            [$conference, $reviewerId],
        ) ?? throw new BadRequestError('This person is not an active reviewer of this conference.');
        $authors = $conn->query('SELECT user_id, email FROM submission_authors WHERE submission_id = ?', [$submission]);
        $isAuthor = $sub['created_by'] === $reviewerId;
        foreach ($authors as $author) {
            if ($author['user_id'] === $reviewerId || strtolower($author['email']) === strtolower($reviewer['email'])) {
                $isAuthor = true;
                break;
            }
        }
        if ($isAuthor) {
            throw new BadRequestError('This person is an author of this submission and cannot review it.');
        }
        if ($conn->first('SELECT 1 FROM conflicts_of_interest WHERE submission_id = ? AND user_id = ? LIMIT 1', [$submission, $reviewerId])) {
            throw new BadRequestError('This reviewer has a declared conflict of interest with this submission.');
        }
        try {
            $conn->run('INSERT INTO review_assignments (conference_id, submission_id, reviewer_id, round, assigned_by, due_at)
                VALUES (?, ?, ?, ?, ?, ?)', [$conference, $submission, $reviewerId, $sub['current_round'], $actor, $dueAt]);
        } catch (DbError $error) {
            if ($error->errno === 1062) throw new ConflictError('This reviewer is already assigned to this submission for this round.');
            throw $error;
        }
        $assignmentId = $conn->first('SELECT id FROM review_assignments WHERE submission_id = ? AND reviewer_id = ? AND round = ? LIMIT 1',
            [$submission, $reviewerId, $sub['current_round']])['id'];
        if ($sub['status'] === 'submitted') $conn->run("UPDATE submissions SET status = 'under_review' WHERE id = ?", [$submission]);
        $titleRow = $conn->first('SELECT title, submission_code FROM submissions WHERE id = ?', [$submission]);
        $data = ['full_name' => $reviewer['full_name'], 'due_at' => $dueAt->format('Y-m-d\TH:i:s.v\Z'),
            'submission_code' => $titleRow['submission_code'] ?? '', 'title' => $titleRow['title']];
        $template = $conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'review_assigned' LIMIT 1");
        $subject = $template ? EmailQueue::render($template['subject'], $data) : 'New review assignment';
        EmailQueue::queue($conn, ['userId' => $reviewerId, 'conferenceId' => $conference, 'recipientEmail' => $reviewer['email'],
            'templateKey' => 'review_assigned', 'subject' => $subject, 'templateData' => $data,
            'entityType' => 'review_assignments', 'entityId' => $assignmentId]);
        Notifications::notifyUser($conn, ['userId' => $reviewerId, 'conferenceId' => $conference, 'type' => 'review',
            'title' => 'New review assignment', 'body' => "You've been asked to review \"{$titleRow['title']}\" (" . ($titleRow['submission_code'] ?? '')
                . '), due ' . $dueAt->format('n/j/Y') . '.', 'linkPath' => '/portal/reviewer',
            'entityType' => 'review_assignments', 'entityId' => $assignmentId]);
        Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'review.assign',
            'entityType' => 'review_assignments', 'entityId' => $assignmentId,
            'newValues' => ['submission_id' => $submission, 'reviewer_id' => $reviewerId, 'due_at' => $data['due_at']]]);
        return ['id' => $assignmentId];
    }

    public static function cancel(string $actor, string $conference, string $assignment, string $reason): void
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $assignment, $reason): void {
            $row = $conn->first('SELECT id, status FROM review_assignments WHERE id = ? AND conference_id = ? LIMIT 1 FOR UPDATE',
                [$assignment, $conference]) ?? throw new NotFoundError('This assignment does not exist.');
            if ($row['status'] === 'completed') throw new ConflictError('Cannot cancel a completed review.');
            $conn->run("UPDATE review_assignments SET status = 'cancelled', cancel_reason = ? WHERE id = ?", [$reason, $assignment]);
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'review.cancel_assignment',
                'entityType' => 'review_assignments', 'entityId' => $assignment, 'newValues' => ['reason' => $reason]]);
        });
    }

    public static function addConflict(string $actor, string $conference, array $input): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        return Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $input): array {
            self::loadSubmissionInConference($input['submission_id'], $conference, $conn);
            try {
                $conn->run("INSERT INTO conflicts_of_interest (submission_id, user_id, source, reason, created_by)
                    VALUES (?, ?, 'manager_flagged', ?, ?)", [$input['submission_id'], $input['user_id'], $input['reason'] ?? null, $actor]);
            } catch (DbError $error) {
                if ($error->errno === 1062) throw new ConflictError('A conflict is already recorded for this person on this submission.');
                throw $error;
            }
            $id = $conn->first('SELECT id FROM conflicts_of_interest WHERE submission_id = ? AND user_id = ?',
                [$input['submission_id'], $input['user_id']])['id'];
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'review.conflict.add',
                'entityType' => 'conflicts_of_interest', 'entityId' => $id, 'newValues' => $input]);
            return ['id' => $id];
        });
    }

    public static function listBiddable(string $user, string $conference, array $filters): array
    {
        SessionScope::assertConferenceInSession($conference);
        self::assertActiveReviewer($user, $conference);
        $email = strtolower((string) (Db::pool()->first('SELECT email FROM users WHERE id = ?', [$user])['email'] ?? ''));
        $settings = Db::pool()->first('SELECT bidding_enabled, bidding_start_at, bidding_end_at FROM conference_settings WHERE conference_id = ?', [$conference]) ?? [];
        $base = ['s.conference_id = ?', 's.deleted_at IS NULL', "s.status IN ('submitted', 'under_review')", 's.created_by <> ?',
            'NOT EXISTS (SELECT 1 FROM submission_authors sa WHERE sa.submission_id = s.id AND (sa.user_id = ? OR LOWER(sa.email) = ?))'];
        $baseParams = [$conference, $user, $user, $email];
        $total = (int) (Db::pool()->first('SELECT COUNT(*) AS n FROM submissions s WHERE ' . implode(' AND ', $base), $baseParams)['n'] ?? 0);
        $bidCount = (int) (Db::pool()->first('SELECT COUNT(*) AS n FROM submissions s JOIN review_bids rb ON rb.submission_id = s.id AND rb.reviewer_id = ? WHERE '
            . implode(' AND ', $base), [$user, ...$baseParams])['n'] ?? 0);
        $where = $base;
        $params = $baseParams;
        if (!empty($filters['track_id'])) { $where[] = 's.track_id = ?'; $params[] = $filters['track_id']; }
        if (!empty($filters['q'])) { $where[] = 's.title LIKE ?'; $params[] = '%' . $filters['q'] . '%'; }
        $rows = Db::query('SELECT s.id, s.submission_code, s.title, s.abstract, s.keywords, s.track_id,
                t.name AS track_name, rb.preference AS bid FROM submissions s
             JOIN conference_tracks t ON t.id = s.track_id
             LEFT JOIN review_bids rb ON rb.submission_id = s.id AND rb.reviewer_id = ?
             WHERE ' . implode(' AND ', $where) . ' ORDER BY s.submission_code', [$user, ...$params]);
        $now = (int) floor(microtime(true) * 1000);
        $open = !empty($settings['bidding_enabled']) && $settings['bidding_start_at'] !== null && $settings['bidding_end_at'] !== null
            && self::dateMs($settings['bidding_start_at']) <= $now && $now <= self::dateMs($settings['bidding_end_at']);
        return ['bidding_open' => $open, 'bidding_start_at' => $settings['bidding_start_at'] ?? null,
            'bidding_end_at' => $settings['bidding_end_at'] ?? null, 'bid_count' => $bidCount, 'total_count' => $total, 'submissions' => $rows];
    }

    public static function saveBid(string $user, string $submission, array $input): void
    {
        $conference = Db::pool()->first('SELECT conference_id FROM submissions WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$submission])['conference_id'] ?? null;
        if (!$conference) throw new NotFoundError('This submission does not exist.');
        SessionScope::assertConferenceInSession($conference);
        self::assertActiveReviewer($user, $conference);
        $settings = Db::pool()->first('SELECT bidding_enabled, bidding_start_at, bidding_end_at FROM conference_settings WHERE conference_id = ?', [$conference]) ?? [];
        $now = (int) floor(microtime(true) * 1000);
        if (empty($settings['bidding_enabled']) || $settings['bidding_start_at'] === null || $settings['bidding_end_at'] === null
            || self::dateMs($settings['bidding_start_at']) > $now || $now > self::dateMs($settings['bidding_end_at'])) {
            throw new ConflictError('Bidding is not currently open.');
        }
        Db::tx($user, static function (Connection $conn) use ($user, $conference, $submission, $input): void {
            $sub = self::loadSubmissionInConference($submission, $conference, $conn);
            $email = strtolower((string) ($conn->first('SELECT email FROM users WHERE id = ?', [$user])['email'] ?? ''));
            if ($sub['created_by'] === $user || $conn->first('SELECT 1 FROM submission_authors WHERE submission_id = ? AND (user_id = ? OR LOWER(email) = ?) LIMIT 1',
                [$submission, $user, $email])) throw new BadRequestError('You cannot bid on your own submission.');
            $conn->run('INSERT INTO review_bids (conference_id, submission_id, reviewer_id, preference) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE preference = VALUES(preference)', [$conference, $submission, $user, $input['preference']]);
            if ($input['preference'] === 'conflict') {
                try {
                    $conn->run("INSERT INTO conflicts_of_interest (submission_id, user_id, source, reason, created_by)
                        VALUES (?, ?, 'reviewer_declared', 'Declared while bidding', ?)", [$submission, $user, $user]);
                } catch (DbError $error) { if ($error->errno !== 1062) throw $error; }
            }
            Audit::insert($conn, ['actorUserId' => $user, 'conferenceId' => $conference, 'action' => 'review.bid.set',
                'entityType' => 'review_bids', 'entityId' => $submission, 'newValues' => ['preference' => $input['preference']]]);
        });
    }

    public static function myAssignments(string $user, ?string $requestedConference): array
    {
        $conference = SessionScope::effectiveConferenceFilter($requestedConference);
        $params = [$user];
        $clause = '';
        if ($conference) { $clause = 'AND ra.conference_id = ?'; $params[] = $conference; }
        $rows = Db::query("SELECT ra.id, s.id AS submission_id, s.submission_code, s.title, t.name AS track_name,
                ra.due_at, ra.status, (ra.due_at < NOW(3) AND ra.status IN ('assigned', 'in_progress')) AS is_overdue
            FROM review_assignments ra JOIN submissions s ON s.id = ra.submission_id JOIN conference_tracks t ON t.id = s.track_id
            WHERE ra.reviewer_id = ? $clause ORDER BY ra.due_at", $params);
        foreach ($rows as &$row) $row['is_overdue'] = (bool) $row['is_overdue'];
        unset($row);
        return $rows;
    }

    public static function accept(string $user, string $assignment): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $assignment): void {
            $row = self::loadOwnAssignment($conn, $user, $assignment, true);
            if ($row['status'] !== 'assigned') throw new ConflictError('This assignment cannot be accepted from its current status.');
            $conn->run("UPDATE review_assignments SET status = 'in_progress', responded_at = NOW(3) WHERE id = ?", [$assignment]);
            Audit::insert($conn, ['actorUserId' => $user, 'action' => 'review.assignment.accept', 'entityType' => 'review_assignments', 'entityId' => $assignment]);
        });
    }

    public static function decline(string $user, string $assignment, ?string $reason): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $assignment, $reason): void {
            $row = self::loadOwnAssignment($conn, $user, $assignment, true);
            if (!in_array($row['status'], ['assigned', 'in_progress'], true)) throw new ConflictError('This assignment cannot be declined from its current status.');
            $conn->run("UPDATE review_assignments SET status = 'declined', cancel_reason = ?, responded_at = COALESCE(responded_at, NOW(3)) WHERE id = ?",
                [$reason, $assignment]);
            Audit::insert($conn, ['actorUserId' => $user, 'action' => 'review.assignment.decline', 'entityType' => 'review_assignments',
                'entityId' => $assignment, 'newValues' => ['reason' => $reason]]);
        });
    }

    public static function declareConflict(string $user, string $assignment, ?string $reason): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $assignment, $reason): void {
            $row = self::loadOwnAssignment($conn, $user, $assignment, true);
            if (!in_array($row['status'], ['assigned', 'in_progress'], true)) throw new ConflictError('This assignment cannot be declined from its current status.');
            try { $conn->run("INSERT INTO conflicts_of_interest (submission_id, user_id, source, reason, created_by)
                VALUES (?, ?, 'reviewer_declared', ?, ?)", [$row['submission_id'], $user, $reason, $user]); }
            catch (DbError $error) { if ($error->errno !== 1062) throw $error; }
            $conn->run("UPDATE review_assignments SET status = 'declined', cancel_reason = ?, responded_at = COALESCE(responded_at, NOW(3)) WHERE id = ?",
                [$reason ?? 'Conflict of interest declared.', $assignment]);
            Audit::insert($conn, ['actorUserId' => $user, 'action' => 'review.assignment.conflict', 'entityType' => 'review_assignments',
                'entityId' => $assignment, 'newValues' => ['reason' => $reason]]);
        });
    }

    public static function assignmentDetail(string $user, string $assignment): array
    {
        $ra = self::loadOwnAssignment(Db::pool(), $user, $assignment);
        $sub = Db::pool()->first('SELECT s.id, s.submission_code, s.title, s.abstract, s.keywords, s.track_id,
                t.name AS track_name, c.review_mode FROM submissions s JOIN conference_tracks t ON t.id = s.track_id
                JOIN conferences conf ON conf.id = s.conference_id LEFT JOIN conference_settings c ON c.conference_id = s.conference_id
                WHERE s.id = ? LIMIT 1', [$ra['submission_id']]) ?? throw new NotFoundError('This submission does not exist.');
        $mode = $sub['review_mode'] ?? 'double_blind';
        $files = Db::query("SELECT id, file_kind, version, original_filename, mime_type, size_bytes FROM submission_files
            WHERE submission_id = ? AND status = 'active' ORDER BY file_kind", [$ra['submission_id']]);
        $authors = $mode === 'open' ? Db::query('SELECT full_name, email, affiliation, country FROM submission_authors WHERE submission_id = ? ORDER BY author_order',
            [$ra['submission_id']]) : [];
        if ($mode !== 'open') foreach ($files as &$file) {
            $code = preg_replace('/[^A-Za-z0-9_-]/', '', $sub['submission_code'] ?? 'paper') ?: 'paper';
            $ext = strtolower(pathinfo($file['original_filename'], PATHINFO_EXTENSION));
            $file['original_filename'] = "$code-{$file['file_kind']}-v{$file['version']}.$ext";
        }
        unset($file);
        $review = Db::pool()->first('SELECT * FROM reviews WHERE assignment_id = ? LIMIT 1', [$assignment]);
        return ['assignment' => ['id' => $ra['id'], 'status' => $ra['status']],
            'submission' => ['id' => $sub['id'], 'title' => $sub['title'], 'abstract' => $sub['abstract'],
                'keywords' => $sub['keywords'], 'track_name' => $sub['track_name']],
            'review_mode' => $mode, 'authors' => $authors, 'files' => $files, 'review' => $review];
    }

    public static function saveDraft(string $user, string $assignment, array $input): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $assignment, $input): void {
            $ra = self::loadOwnAssignment($conn, $user, $assignment, true);
            if ($ra['status'] !== 'in_progress') throw new ConflictError('Accept this assignment before writing a review.');
            $sub = $conn->first('SELECT status FROM submissions WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$ra['submission_id']]);
            if (!$sub || $sub['status'] === 'withdrawn') throw new ConflictError('This submission is no longer available for review.');
            $conn->run("INSERT INTO reviews (assignment_id, originality, quality, relevance, methodology, overall_score, confidence,
                recommendation, comments_to_author, confidential_comments, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft') ON DUPLICATE KEY UPDATE
                originality=VALUES(originality), quality=VALUES(quality), relevance=VALUES(relevance), methodology=VALUES(methodology),
                overall_score=VALUES(overall_score), confidence=VALUES(confidence), recommendation=VALUES(recommendation),
                comments_to_author=VALUES(comments_to_author), confidential_comments=VALUES(confidential_comments)",
                [$assignment, $input['originality'] ?? null, $input['quality'] ?? null, $input['relevance'] ?? null,
                    $input['methodology'] ?? null, $input['overall_score'] ?? null, $input['confidence'] ?? null,
                    $input['recommendation'] ?? null, $input['comments_to_author'] ?? null, $input['confidential_comments'] ?? null]);
        });
    }

    public static function submitReview(string $user, string $assignment, array $input): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $assignment, $input): void {
            $ra = self::loadOwnAssignment($conn, $user, $assignment, true);
            if ($ra['status'] !== 'in_progress') throw new ConflictError('Accept this assignment before submitting a review.');
            $sub = $conn->first('SELECT status, conference_id, title, submission_code FROM submissions WHERE id = ? AND deleted_at IS NULL LIMIT 1',
                [$ra['submission_id']]);
            if (!$sub || $sub['status'] === 'withdrawn') throw new ConflictError('This submission is no longer available for review.');
            $conn->run("INSERT INTO reviews (assignment_id, originality, quality, relevance, methodology, overall_score, confidence,
                recommendation, comments_to_author, confidential_comments, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'submitted') ON DUPLICATE KEY UPDATE
                originality=VALUES(originality), quality=VALUES(quality), relevance=VALUES(relevance), methodology=VALUES(methodology),
                overall_score=VALUES(overall_score), confidence=VALUES(confidence), recommendation=VALUES(recommendation),
                comments_to_author=VALUES(comments_to_author), confidential_comments=VALUES(confidential_comments), status='submitted'",
                [$assignment, $input['originality'], $input['quality'], $input['relevance'], $input['methodology'],
                    $input['overall_score'], $input['confidence'], $input['recommendation'], $input['comments_to_author'], $input['confidential_comments'] ?? null]);
            $conn->run("UPDATE review_assignments SET status = 'completed', completed_at = NOW(3) WHERE id = ?", [$assignment]);
            $convenor = $conn->first("SELECT user_id FROM conference_members WHERE conference_id = ? AND role_code = 'convenor' AND status = 'active' LIMIT 1",
                [$sub['conference_id']]);
            if ($convenor) Notifications::notifyUser($conn, ['userId' => $convenor['user_id'], 'conferenceId' => $sub['conference_id'],
                'type' => 'review', 'title' => 'Review submitted', 'body' => 'A review was submitted for "' . $sub['title'] . '" (' . ($sub['submission_code'] ?? '') . ').',
                'linkPath' => '/convenor', 'entityType' => 'review_assignments', 'entityId' => $assignment]);
            Audit::insert($conn, ['actorUserId' => $user, 'action' => 'review.submit', 'entityType' => 'review_assignments', 'entityId' => $assignment]);
        });
    }

    public static function reviewersPending(string $actor, string $conference): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $rows = Db::query("SELECT u.id AS reviewer_id, u.full_name, u.email, COUNT(*) AS pending_count,
            SUM(ra.due_at < NOW(3)) AS overdue_count,
            (SELECT MAX(rr.sent_at) FROM review_reminders rr WHERE rr.assignment_id IN
                (SELECT ra2.id FROM review_assignments ra2 WHERE ra2.reviewer_id = u.id AND ra2.conference_id = ?)) AS last_reminded_at
            FROM review_assignments ra JOIN users u ON u.id = ra.reviewer_id
            WHERE ra.conference_id = ? AND ra.status IN ('assigned', 'in_progress')
            GROUP BY u.id, u.full_name, u.email ORDER BY overdue_count DESC, pending_count DESC", [$conference, $conference]);
        foreach ($rows as &$row) $row['overdue_count'] = (int) ($row['overdue_count'] ?? 0);
        unset($row);
        return $rows;
    }

    public static function previewAutoAssign(string $actor, string $conference, array $options): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $papers = Db::query("SELECT id,title,submission_code,track_id,created_by FROM submissions WHERE conference_id=? AND deleted_at IS NULL AND status IN ('submitted','under_review')", [$conference]);
        if ($papers === []) return ['papers_considered'=>0,'assignments'=>[],'reviewer_loads'=>[],'warnings'=>[]];
        $ids = array_column($papers, 'id'); $marks = implode(',', array_fill(0, count($ids), '?'));
        $authors = Db::query("SELECT submission_id,user_id,email FROM submission_authors WHERE submission_id IN ($marks)", $ids);
        $reviewers = Db::query("SELECT u.id AS user_id,u.full_name,u.email FROM conference_members cm JOIN users u ON u.id=cm.user_id WHERE cm.conference_id=? AND cm.role_code='reviewer' AND cm.status='active'", [$conference]);
        $assigned = Db::query("SELECT submission_id,reviewer_id FROM review_assignments WHERE conference_id=? AND status IN ('assigned','in_progress','completed')", [$conference]);
        $loads = Db::query("SELECT reviewer_id,COUNT(*) AS n FROM review_assignments WHERE conference_id=? AND status IN ('assigned','in_progress') GROUP BY reviewer_id", [$conference]);
        $tracks = Db::query('SELECT user_id,track_id FROM reviewer_tracks WHERE conference_id=?', [$conference]);
        $bids = Db::query('SELECT submission_id,reviewer_id,preference FROM review_bids WHERE conference_id=?', [$conference]);
        $conflicts = Db::query("SELECT submission_id,user_id FROM conflicts_of_interest WHERE submission_id IN ($marks)", $ids);
        $anyTracks = $tracks !== []; $assignmentRows=[]; $warningRows=[]; $loadMap=[];
        foreach ($loads as $l) $loadMap[$l['reviewer_id']]=(int)$l['n'];
        $initial = $loadMap;
        $trackMap=[]; foreach ($tracks as $t) $trackMap[$t['user_id']][]=$t['track_id'];
        $bidMap=[]; foreach ($bids as $b) $bidMap[$b['submission_id']][$b['reviewer_id']]=$b['preference'];
        $assignedMap=[]; foreach ($assigned as $a) $assignedMap[$a['submission_id']][]=$a['reviewer_id'];
        $conflictMap=[]; foreach ($conflicts as $c) $conflictMap[$c['submission_id']][]=$c['user_id'];
        usort($papers, static fn($a,$b)=>strcmp($a['id'],$b['id']));
        foreach ($papers as $paper) {
            $already=$assignedMap[$paper['id']] ?? []; if ($options['only_unassigned'] && $already !== []) continue;
            $need=max(0,$options['reviewers_per_paper']-count($already)); if (!$need) continue;
            $authorRows=array_values(array_filter($authors,static fn($a)=>$a['submission_id']===$paper['id']));
            $excluded=array_merge([$paper['created_by']],array_filter(array_column($authorRows,'user_id')), $conflictMap[$paper['id']] ?? [],$already);
            $authorEmails=array_map(static fn($a)=>strtolower($a['email']),$authorRows);
            $eligible=[];
            foreach ($reviewers as $rev) {
                $bid=$bidMap[$paper['id']][$rev['user_id']] ?? null;
                if (in_array($rev['user_id'],$excluded,true)||in_array(strtolower($rev['email']),$authorEmails,true)||$bid==='conflict'||($loadMap[$rev['user_id']]??0)>=$options['max_papers_per_reviewer']) continue;
                $trackMatch=in_array($paper['track_id'],$trackMap[$rev['user_id']]??[],true);
                $rank=['want'=>0,'can'=>1,null=>2,'not_interested'=>3][$bid] ?? 4;
                $eligible[]=['reviewer'=>$rev,'bid'=>$bid,'track'=>$trackMatch,'rank'=>$rank,'load'=>$loadMap[$rev['user_id']]??0];
            }
            usort($eligible,static fn($a,$b)=>($a['rank']<=>$b['rank'])||(($anyTracks?(int)$b['track']:0)<=>($anyTracks?(int)$a['track']:0))||($a['load']<=>$b['load'])||strcmp($a['reviewer']['user_id'],$b['reviewer']['user_id']));
            $chosen=array_slice($eligible,0,$need);
            foreach($chosen as $choice) {
                $rev=$choice['reviewer']; $bid=$choice['bid']; $reason=$bid==='want'?'Bid: wants to review':($bid==='can'?'Bid: can review':($bid==='not_interested'?'No other reviewer available (bid: not interested)':'No bid received'));
                if($anyTracks&&$choice['track']) $reason.=', track match';
                $assignmentRows[]=['submission_id'=>$paper['id'],'submission_title'=>$paper['title'],'submission_code'=>$paper['submission_code'],'reviewer_id'=>$rev['user_id'],'reviewer_name'=>$rev['full_name'],'reason'=>$reason];
                $loadMap[$rev['user_id']]=($loadMap[$rev['user_id']]??0)+1;
            }
            if(count($chosen)<$need)$warningRows[]=['submission_id'=>$paper['id'],'submission_title'=>$paper['title'],'submission_code'=>$paper['submission_code'],'message'=>"Needed $need more reviewer(s); only found ".count($chosen).'.'];
        }
        $reviewerLoads=[]; foreach($reviewers as $rev) $reviewerLoads[]=['reviewer_id'=>$rev['user_id'],'reviewer_name'=>$rev['full_name'],'assigned_count'=>($loadMap[$rev['user_id']]??0)-($initial[$rev['user_id']]??0),'total_load'=>$loadMap[$rev['user_id']]??0];
        // Derive assigned_count against the pre-preview load, including reviewers without a load row.
        return ['papers_considered'=>count($papers),'assignments'=>$assignmentRows,'reviewer_loads'=>$reviewerLoads,'warnings'=>$warningRows];
    }

    public static function confirmAutoAssign(string $actor, string $conference, array $input): array
    {
        Guards::assertConferencePermission($actor,$conference,'review.assign'); $due=self::parseDueAt($input['due_at']);
        return Db::tx($actor,static function(Connection $conn)use($actor,$conference,$input,$due):array{
            foreach($input['assignments'] as $a) self::insertAssignment($conn,$actor,$conference,$a['submission_id'],$a['reviewer_id'],$due);
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'review.auto_assign.confirm','entityType'=>'review_assignments',
                'newValues'=>['count'=>count($input['assignments']),'due_at'=>$due->format('Y-m-d\TH:i:s.v\Z')]]);
            return ['count'=>count($input['assignments'])];
        });
    }

    public static function remind(string $actor, string $conference, string $reviewer): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $rows = self::pendingReminderRows($conference, $reviewer);
        if ($rows === []) throw new NotFoundError('This reviewer has no pending reviews in this conference.');
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $reviewer, $rows): void {
            foreach ($rows as $row) { self::queueReminder($conn, $row); self::recordManualReminder($conn, $row['assignment_id'], $actor); }
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'review.reminder.send',
                'entityType' => 'users', 'entityId' => $reviewer, 'newValues' => ['assignment_count' => count($rows)]]);
        });
        return ['sent' => count($rows)];
    }

    public static function remindAll(string $actor, string $conference): array
    {
        Guards::assertConferencePermission($actor, $conference, 'review.assign');
        $rows = self::pendingReminderRows($conference);
        if ($rows === []) return ['reviewers_notified' => 0];
        $reviewers = array_unique(array_column($rows, 'reviewer_id'));
        $quota = \App\Email\EmailQuota::snapshot();
        $remaining = $quota['remaining'];
        if (count($reviewers) > $remaining) throw new BadRequestError("Reminding " . count($reviewers) . " reviewer(s) would exceed today's remaining email quota ($remaining of {$quota['limit']} left today). Try again tomorrow, or remind reviewers individually.");
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $rows, $reviewers): void {
            foreach ($rows as $row) { self::queueReminder($conn, $row); self::recordManualReminder($conn, $row['assignment_id'], $actor); }
            Audit::insert($conn, ['actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'review.reminder.send_all',
                'entityType' => 'conferences', 'entityId' => $conference,
                'newValues' => ['reviewer_count' => count($reviewers), 'assignment_count' => count($rows)]]);
        });
        return ['reviewers_notified' => count($reviewers)];
    }

    private static function pendingReminderRows(string $conference, ?string $reviewer = null): array
    {
        $sql = "SELECT ra.id AS assignment_id, ra.due_at, ra.reviewer_id, u.full_name, u.email, s.title, s.submission_code,
            s.conference_id, c.code AS conference_code FROM review_assignments ra JOIN users u ON u.id = ra.reviewer_id
            JOIN submissions s ON s.id = ra.submission_id JOIN conferences c ON c.id = s.conference_id
            WHERE ra.status IN ('assigned','in_progress') AND ra.conference_id = ?";
        $params = [$conference];
        if ($reviewer !== null) { $sql .= ' AND ra.reviewer_id = ?'; $params[] = $reviewer; }
        return Db::query($sql, $params);
    }

    public static function sendDueReminders(?string $conference = null): void
    {
        $filter = $conference === null ? '' : ' AND s.conference_id = ?';
        $rows = Db::query(
            "SELECT ra.id AS assignment_id, ra.due_at, ra.reviewer_id, u.full_name, u.email,
                    s.title, s.submission_code, s.conference_id, c.code AS conference_code,
                    cs.review_reminders_enabled, cs.review_reminder_days_before, cs.review_overdue_reminder_enabled
             FROM review_assignments ra JOIN users u ON u.id = ra.reviewer_id
             JOIN submissions s ON s.id = ra.submission_id
             JOIN conferences c ON c.id = s.conference_id
             JOIN conference_settings cs ON cs.conference_id = s.conference_id
             WHERE ra.status IN ('assigned', 'in_progress')$filter",
            $conference === null ? [] : [$conference],
        );
        $now = (int) floor(microtime(true) * 1000);
        foreach ($rows as $row) {
            if (!$row['review_reminders_enabled']) {
                continue;
            }
            $hours = (self::dateMs($row['due_at']) - $now) / 3600000;
            $kinds = [];
            if ($hours <= 0) {
                if ($row['review_overdue_reminder_enabled']) {
                    $kinds[] = 'overdue';
                }
            } else {
                foreach ($row['review_reminder_days_before'] ?? [] as $days) {
                    if ($hours <= $days * 24) {
                        $kinds[] = 'before_' . $days;
                    }
                }
            }
            foreach ($kinds as $kind) {
                try {
                    Db::tx(null, static function (Connection $conn) use ($row, $kind): void {
                        $result = $conn->run(
                            'INSERT IGNORE INTO review_reminders (assignment_id, kind) VALUES (?, ?)',
                            [$row['assignment_id'], $kind],
                        );
                        if ($result->affectedRows > 0) {
                            self::queueReminder($conn, $row, $kind === 'overdue');
                        }
                    });
                } catch (\Throwable) {
                    Log::error('Automatic review reminder failed for assignment ' . $row['assignment_id'] . '.');
                }
            }
        }
    }

    private static function queueReminder(Connection $conn, array $row, ?bool $overdue = null): void
    {
        $due = $row['due_at'] instanceof \DateTimeInterface
            ? DateTimeImmutable::createFromInterface($row['due_at'])->setTimezone(new DateTimeZone('UTC'))
            : new DateTimeImmutable((string) $row['due_at'], new DateTimeZone('UTC'));
        $overdue ??= self::dateMs($due) <= (int) floor(microtime(true) * 1000);
        $key = $overdue ? 'review_overdue' : 'review_reminder';
        $template = $conn->first('SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = ? LIMIT 1', [$key]);
        $data = ['full_name' => $row['full_name'], 'title' => $row['title'], 'submission_code' => $row['submission_code'] ?? '',
            'due_at' => $due->format('Y-m-d\TH:i:s.v\Z'),
            'conference_code' => $row['conference_code']];
        $subject = $template ? EmailQueue::render($template['subject'], $data) : ($overdue ? 'Overdue review' : 'Review reminder');
        EmailQueue::queue($conn, ['userId' => $row['reviewer_id'], 'conferenceId' => $row['conference_id'], 'recipientEmail' => $row['email'],
            'templateKey' => $key, 'subject' => $subject, 'templateData' => $data, 'entityType' => 'review_assignments', 'entityId' => $row['assignment_id']]);
    }

    private static function recordManualReminder(Connection $conn, string $assignment, string $actor): void
    {
        $conn->run("INSERT INTO review_reminders (assignment_id, kind, triggered_by) VALUES (?, 'manual', ?)
            ON DUPLICATE KEY UPDATE sent_at = NOW(3), triggered_by = VALUES(triggered_by)", [$assignment, $actor]);
    }

    public static function decision(string $actor, string $conference, string $submission, array $input): void
    {
        Guards::assertConferencePermission($actor, $conference, 'decision.make');
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $submission, $input): void {
            $sub = $conn->first('SELECT id,status,current_round,created_by FROM submissions WHERE id=? AND conference_id=? AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [$submission, $conference]) ?? throw new NotFoundError('This submission does not exist.');
            $allowed = ['abstract' => ['submitted','under_review'], 'full_paper' => ['full_paper_submitted'], 'final_approval' => ['full_paper_submitted']];
            if (!in_array($sub['status'], $allowed[$input['stage']] ?? [], true)) throw new ConflictError('A ' . str_replace('_', ' ', $input['stage']) . ' decision cannot be recorded from status "' . $sub['status'] . '".');
            try { $conn->run('INSERT INTO submission_decisions (submission_id,stage,round,decision,decided_by,comments_to_author,internal_notes) VALUES (?,?,?,?,?,?,?)',
                [$submission, $input['stage'], $sub['current_round'], $input['decision'], $actor, $input['comments_to_author'] ?? null, $input['internal_notes'] ?? null]); }
            catch (DbError $e) { if ($e->errno === 1062) throw new ConflictError('A decision for this stage and round has already been recorded.'); throw $e; }
            $id = $conn->first('SELECT id FROM submission_decisions WHERE submission_id=? AND stage=? AND round=? LIMIT 1', [$submission,$input['stage'],$sub['current_round']])['id'];
            $status = $input['decision'] === 'rejected' ? 'rejected' : ($input['decision'] === 'revision_required' ? 'revision_required' : ($input['stage'] === 'abstract' ? 'accepted' : 'final_approved'));
            $conn->run('UPDATE submissions SET status=? WHERE id=?', [$status,$submission]);
            if ($input['decision'] !== 'revision_required') $conn->run("UPDATE review_assignments SET status='cancelled',cancel_reason='Decision recorded' WHERE submission_id=? AND round=? AND status IN ('assigned','in_progress')", [$submission,$sub['current_round']]);
            $author = $conn->first('SELECT full_name,email,user_id FROM submission_authors WHERE submission_id=? AND is_corresponding=TRUE LIMIT 1', [$submission]);
            if ($author) {
                $key = ['accepted'=>'decision_accepted','rejected'=>'decision_rejected','revision_required'=>'decision_revision_required'][$input['decision']];
                $tpl = $conn->first('SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key=? LIMIT 1', [$key]);
                $title = $conn->first('SELECT title,submission_code FROM submissions WHERE id=?', [$submission]);
                $data = ['full_name'=>$author['full_name'],'title'=>$title['title'],'submission_code'=>$title['submission_code'] ?? ''];
                EmailQueue::queue($conn,['userId'=>$sub['created_by'],'conferenceId'=>$conference,'recipientEmail'=>$author['email'],'templateKey'=>$key,
                    'subject'=>$tpl ? EmailQueue::render($tpl['subject'],$data) : 'Decision on ' . $title['title'],'templateData'=>$data,'entityType'=>'submission_decisions','entityId'=>$id]);
                $conn->run('UPDATE submission_decisions SET notified_at=NOW(3) WHERE id=?',[$id]);
                if ($author['user_id']) { $label = ['accepted'=>'accepted','rejected'=>'rejected','revision_required'=>'sent back for revision'][$input['decision']];
                    Notifications::notifyUser($conn,['userId'=>$author['user_id'],'conferenceId'=>$conference,'type'=>$input['decision']==='accepted'?'acceptance':($input['decision']==='rejected'?'rejection':'review'),
                        'title'=>'Decision recorded','body'=>'"' . $title['title'] . '" (' . ($title['submission_code'] ?? '') . ') was ' . $label . '.',
                        'linkPath'=>'/portal/author','entityType'=>'submission_decisions','entityId'=>$id]); }
            }
            Audit::insert($conn,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'review.decision.record','entityType'=>'submission_decisions','entityId'=>$id,'newValues'=>$input]);
        });
    }

    private static function loadOwnAssignment(Connection $conn, string $user, string $assignment, bool $lock = false): array
    {
        $row = $conn->first('SELECT id, submission_id, reviewer_id, status, conference_id FROM review_assignments
            WHERE id = ? AND reviewer_id = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), [$assignment, $user])
            ?? throw new NotFoundError('This assignment does not exist.');
        SessionScope::assertConferenceInSession($row['conference_id']);
        return $row;
    }

    private static function assertActiveReviewer(string $user, string $conference): void
    {
        SessionScope::assertConferenceInSession($conference);
        if (!Db::pool()->first("SELECT 1 FROM conference_members WHERE conference_id = ? AND user_id = ? AND role_code = 'reviewer'
            AND status = 'active' LIMIT 1", [$conference, $user])) throw new ForbiddenError('You are not an active reviewer of this conference.');
    }

    private static function dateMs(mixed $value): int
    {
        if ($value instanceof \DateTimeInterface) return (int) floor((float) $value->format('U.u') * 1000);
        return (int) floor((float) strtotime((string) $value) * 1000);
    }

    private static function parseDueAt(string $value): DateTimeImmutable
    {
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            throw new BadRequestError('Choose a due date in the future.', ['due_at' => 'Choose a date in the future.']);
        }
        if ($date->getTimestamp() * 1000 <= (int) floor(microtime(true) * 1000)) {
            throw new BadRequestError('Choose a due date in the future.', ['due_at' => 'Choose a date in the future.']);
        }
        return $date->setTimezone(new DateTimeZone('UTC'));
    }

    private static function loadSubmissionInConference(string $id, string $conference, ?Connection $conn = null): array
    {
        return ($conn ?? Db::pool())->first('SELECT id, conference_id, track_id, status, current_round, created_by
            FROM submissions WHERE id = ? AND conference_id = ? AND deleted_at IS NULL LIMIT 1', [$id, $conference])
            ?? throw new NotFoundError('This submission does not exist.');
    }

    private static function hasPermission(string $user, string $conference, string $permission): bool
    {
        try { Guards::assertConferencePermission($user, $conference, $permission); return true; }
        catch (ForbiddenError) { return false; }
    }
}
