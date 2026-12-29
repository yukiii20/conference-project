<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Auth\SessionScope;
use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\ForbiddenError;
use App\Core\JsString;
use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\ConferenceEnded;
use App\Support\Crypto;
use App\Support\Notifications;

final class SubmissionService
{
    private const CORE = 'id, conference_id, track_id, submission_code, title, abstract, keywords, presentation_preference,
        status, current_round, created_by, submitted_at, withdrawn_at';
    private const DEFAULT_SETTINGS = [
        'max_abstract_words' => 300, 'max_file_size_mb' => 20, 'max_submissions_per_author' => null,
        'review_mode' => 'double_blind', 'authors_see_review_comments' => true, 'reviews_required' => 3,
    ];
    private const MISSING = 'This submission does not exist.';
    public const EDITABLE = ['draft', 'revision_required'];
    private const WITHDRAWABLE = ['draft', 'submitted', 'under_review', 'revision_required', 'accepted',
        'full_paper_pending', 'full_paper_submitted', 'final_approved', 'scheduled'];
    public const ABSTRACT_UPLOAD = ['draft', 'submitted', 'revision_required'];
    public const FULL_PAPER_UPLOAD = ['accepted', 'full_paper_pending', 'full_paper_submitted'];

    public static function settings(string $conferenceId): array
    {
        return Db::pool()->first(
            'SELECT max_abstract_words, max_file_size_mb, max_submissions_per_author, review_mode,
                authors_see_review_comments, reviews_required FROM conference_settings WHERE conference_id = ? LIMIT 1',
            [$conferenceId],
        ) ?? self::DEFAULT_SETTINGS;
    }

    private static function assertMember(string $user, string $conferenceId, bool $author = false): void
    {
        SessionScope::assertConferenceInSession($conferenceId);
        $filter = $author ? "AND role_code = 'author'" : '';
        if (Db::pool()->first(
            "SELECT 1 FROM conference_members WHERE user_id = ? AND conference_id = ? AND status = 'active' $filter LIMIT 1",
            [$user, $conferenceId],
        ) === null) {
            throw new ForbiddenError($author ? 'You are not an active author of this conference.' : 'You are not an active member of this conference.');
        }
    }

    public static function form(string $user, string $conferenceId): array
    {
        self::assertMember($user, $conferenceId);
        $tracks = Db::query('SELECT id, name FROM conference_tracks WHERE conference_id = ? AND is_active = TRUE ORDER BY display_order, name',
            [$conferenceId]);
        $settings = self::settings($conferenceId);
        $guidelines = Db::pool()->first('SELECT submission_guidelines FROM conferences WHERE id = ? LIMIT 1',
            [$conferenceId])['submission_guidelines'] ?? null;
        $ended = ConferenceEnded::hasEnded(Db::pool(), $conferenceId);
        $windows = [];
        foreach (['abstract_submission', 'full_paper', 'final_paper'] as $type) {
            $window = DeadlineWindow::load($conferenceId, $type);
            $windows[$type] = [
                'opens_at' => $window['opens_at'] ?? null,
                'closes_at' => $window['closes_at'] ?? null,
                'is_open' => !$ended && DeadlineWindow::isOpen($window),
            ];
        }
        return [
            'tracks' => $tracks,
            'settings' => array_intersect_key($settings, array_flip(['max_abstract_words', 'max_file_size_mb', 'max_submissions_per_author', 'review_mode'])),
            'windows' => $windows,
            'submission_guidelines' => $guidelines,
        ];
    }

    public static function mine(string $user, string $conferenceId): array
    {
        self::assertMember($user, $conferenceId, true);
        $rows = Db::query(
            'SELECT s.id, s.submission_code, s.title, s.status, t.name AS track_name, s.updated_at,
                COALESCE(sp.is_published, FALSE) AS is_published, sp.published_in, sp.doi_or_link, sp.publication_date
            FROM (
                SELECT id FROM submissions WHERE created_by = ?
                UNION SELECT submission_id FROM submission_authors WHERE user_id = ?
            ) own JOIN submissions s ON s.id = own.id JOIN conference_tracks t ON t.id = s.track_id
            LEFT JOIN submission_publications sp ON sp.submission_id = s.id
            WHERE s.conference_id = ? AND s.deleted_at IS NULL ORDER BY s.updated_at DESC',
            [$user, $user, $conferenceId],
        );
        foreach ($rows as &$row) {
            $row['is_published'] = (bool) $row['is_published'];
        }
        return $rows;
    }

    public static function create(string $user, string $conferenceId, array $input): string
    {
        self::assertMember($user, $conferenceId, true);
        self::assertTrack($conferenceId, $input['track_id']);
        $settings = self::settings($conferenceId);
        self::assertWordLimit($input['abstract'], $settings['max_abstract_words']);
        return Db::tx($user, static function (Connection $conn) use ($user, $conferenceId, $input, $settings): string {
            // FOR UPDATE serialises one author's simultaneous creates, so the per-author limit counted below cannot be
            // passed by two requests at once (code review audit, CR-9). Other users are not affected.
            $account = $conn->first('SELECT full_name, email FROM users WHERE id = ? LIMIT 1 FOR UPDATE', [$user])
                ?? throw new NotFoundError('Your account could not be found.');
            // A repeated create (double-click, or a retry after the answer was lost) returns the draft the first
            // request made instead of a second identical draft that would also use up the per-author limit.
            // Read after the lock above, so a request that waited sees the committed draft of the one before it.
            $same = $conn->first(
                "SELECT id FROM submissions WHERE conference_id = ? AND created_by = ? AND status = 'draft' AND deleted_at IS NULL
                    AND track_id = ? AND title = ? AND abstract = ? AND created_at > NOW(3) - INTERVAL 10 MINUTE
                 ORDER BY created_at DESC LIMIT 1",
                [$conferenceId, $user, $input['track_id'], $input['title'], $input['abstract']],
            );
            if ($same !== null) {
                return (string) $same['id'];
            }
            $limit = $settings['max_submissions_per_author'];
            if ($limit !== null) {
                $count = $conn->first(
                    "SELECT COUNT(*) AS n FROM submissions WHERE conference_id = ? AND created_by = ?
                    AND deleted_at IS NULL AND status <> 'withdrawn'",
                    [$conferenceId, $user],
                )['n'];
                if ($count >= $limit) {
                    throw new ConflictError("You can have at most $limit active submission(s) in this conference.");
                }
            }
            $id = Crypto::uuid();
            $conn->run(
                'INSERT INTO submissions (id, conference_id, track_id, title, abstract, keywords, presentation_preference, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $conferenceId, $input['track_id'], $input['title'], $input['abstract'],
                    Json::encode($input['keywords']), $input['presentation_preference'], $user],
            );
            $conn->run(
                'INSERT INTO submission_authors (submission_id, user_id, author_order, full_name, email, is_corresponding)
                VALUES (?, ?, 1, ?, ?, TRUE)',
                [$id, $user, $account['full_name'], $account['email']],
            );
            self::audit($conn, $user, $conferenceId, $id, 'create', ['title' => $input['title'], 'track_id' => $input['track_id']]);
            return $id;
        });
    }

    public static function core(string $id, ?Connection $conn = null, bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $row = ($conn ?? Db::pool())->first(
            'SELECT ' . self::CORE . ' FROM submissions WHERE id = ? AND deleted_at IS NULL LIMIT 1' . $suffix,
            [$id],
        ) ?? throw new NotFoundError(self::MISSING);
        SessionScope::assertConferenceInSession($row['conference_id']);
        return $row;
    }

    public static function forAuthor(string $id, string $user, ?Connection $conn = null): array
    {
        $row = self::core($id, $conn, $conn !== null);
        if (!self::isAuthor($id, $user, $row['created_by'], $conn)) {
            throw new NotFoundError(self::MISSING);
        }
        return $row;
    }

    public static function isAuthor(string $id, string $user, string $creator, ?Connection $conn = null): bool
    {
        return $creator === $user || ($conn ?? Db::pool())->first(
            'SELECT 1 FROM submission_authors WHERE submission_id = ? AND user_id = ? LIMIT 1', [$id, $user],
        ) !== null;
    }

    public static function detail(string $user, string $id): array
    {
        $sub = self::forAuthor($id, $user);
        $authors = Db::query(
            'SELECT id, author_order, full_name, email, affiliation, department, country, orcid, is_corresponding, user_id
            FROM submission_authors WHERE submission_id = ? ORDER BY author_order', [$id],
        );
        foreach ($authors as &$author) {
            $author['is_corresponding'] = (bool) $author['is_corresponding'];
        }
        $files = Db::query(
            'SELECT id, file_kind, version, status, original_filename, mime_type, size_bytes, uploaded_at
            FROM submission_files WHERE submission_id = ? ORDER BY file_kind, version DESC', [$id],
        );
        $history = Db::query('SELECT id, from_status, to_status, reason, changed_at FROM submission_status_history
            WHERE submission_id = ? ORDER BY changed_at', [$id]);
        $conferenceId = $sub['conference_id'];
        $open = !ConferenceEnded::hasEnded(Db::pool(), $conferenceId);
        $status = $sub['status'];
        $fullPaper = $open && in_array($status, self::FULL_PAPER_UPLOAD, true)
            && DeadlineWindow::isOpen(DeadlineWindow::load($conferenceId, 'full_paper'));
        return [
            'id' => $sub['id'], 'submission_code' => $sub['submission_code'], 'title' => $sub['title'],
            'abstract' => $sub['abstract'], 'keywords' => $sub['keywords'], 'presentation_preference' => $sub['presentation_preference'],
            'track_id' => $sub['track_id'], 'status' => $status, 'submitted_at' => $sub['submitted_at'],
            'authors' => $authors, 'files' => $files, 'status_history' => $history,
            'feedback' => self::feedback($conferenceId, $id),
            'can_edit' => $open && in_array($status, self::EDITABLE, true),
            'can_delete' => $open && in_array($status, ['draft', 'submitted'], true) && !self::hasReview($id),
            'can_withdraw' => $open && in_array($status, self::WITHDRAWABLE, true),
            'can_upload' => [
                'abstract' => $open && in_array($status, self::ABSTRACT_UPLOAD, true),
                'full_paper' => $fullPaper, 'slides' => $fullPaper,
                'camera_ready' => $open && $status === 'final_approved'
                    && DeadlineWindow::isOpen(DeadlineWindow::load($conferenceId, 'final_paper')),
            ],
        ];
    }

    private static function feedback(string $conferenceId, string $id): array
    {
        $decisions = Db::query('SELECT stage, decision, comments_to_author, decided_at FROM submission_decisions
            WHERE submission_id = ? ORDER BY decided_at', [$id]);
        $settings = self::settings($conferenceId);
        $reviews = [];
        if ($settings['authors_see_review_comments']) {
            $rows = Db::query(
                "SELECT r.comments_to_author, r.overall_score, r.recommendation FROM reviews r
                JOIN review_assignments ra ON ra.id = r.assignment_id
                WHERE ra.submission_id = ? AND r.status = 'submitted' ORDER BY r.submitted_at", [$id],
            );
            $scores = $settings['review_mode'] === 'open';
            foreach ($rows as $index => $row) {
                $reviews[] = [
                    'review_number' => $index + 1,
                    'comments_to_author' => $row['comments_to_author'],
                    'overall_score' => $scores ? $row['overall_score'] : null,
                    'recommendation' => $scores ? $row['recommendation'] : null,
                ];
            }
        }
        return ['decisions' => $decisions, 'reviews' => $reviews];
    }

    public static function update(string $user, string $id, array $input): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $id, $input): void {
            $sub = self::forAuthor($id, $user, $conn);
            if (!in_array($sub['status'], self::EDITABLE, true)) {
                throw new ConflictError('This submission can no longer be edited.');
            }
            $conferenceId = $sub['conference_id'];
            if (isset($input['track_id'])) {
                self::assertTrack($conferenceId, $input['track_id']);
            }
            if (isset($input['abstract'])) {
                self::assertWordLimit($input['abstract'], self::settings($conferenceId)['max_abstract_words']);
            }
            if ($input === []) {
                return;
            }
            $columns = [];
            $values = [];
            foreach (['track_id', 'title', 'abstract', 'keywords', 'presentation_preference'] as $column) {
                if (array_key_exists($column, $input)) {
                    $columns[] = "$column = ?";
                    $values[] = $column === 'keywords' ? Json::encode($input[$column]) : $input[$column];
                }
            }
            $assignments = implode(', ', $columns);
            $conn->run("UPDATE submissions SET $assignments WHERE id = ?", [...$values, $id]);
            self::audit($conn, $user, $conferenceId, $id, 'update', $input);
        });
    }

    public static function submit(string $user, string $id): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $id): void {
            $sub = self::forAuthor($id, $user, $conn);
            if (!in_array($sub['status'], self::EDITABLE, true)) {
                throw new ConflictError('This submission cannot be submitted from its current status.');
            }
            $conferenceId = $sub['conference_id'];
            $first = $sub['status'] === 'draft';
            if ($first && !DeadlineWindow::isOpen(DeadlineWindow::load($conferenceId, 'abstract_submission'))) {
                throw new ConflictError('Abstract submission is not open right now.');
            }
            self::setStatus($conn, $id, 'submitted');
            if ($first) {
                self::firstSubmit($conn, $user, $sub);
            }
            self::audit($conn, $user, $conferenceId, $id, 'submit');
        });
    }

    private static function firstSubmit(Connection $conn, string $user, array $sub): void
    {
        $conferenceId = $sub['conference_id'];
        $id = $sub['id'];
        $conn->run(
            "INSERT INTO conference_counters (conference_id, counter_key, current_value) VALUES (?, 'submission', 0)
            ON DUPLICATE KEY UPDATE conference_id = conference_id", [$conferenceId],
        );
        $next = ($conn->first("SELECT current_value FROM conference_counters WHERE conference_id = ? AND counter_key = 'submission' FOR UPDATE",
            [$conferenceId])['current_value'] ?? 0) + 1;
        $conn->run("UPDATE conference_counters SET current_value = ? WHERE conference_id = ? AND counter_key = 'submission'",
            [$next, $conferenceId]);
        $conference = $conn->first('SELECT code FROM conferences WHERE id = ? LIMIT 1', [$conferenceId]);
        $code = ($conference['code'] ?? 'SUB') . '-' . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
        $conn->run('UPDATE submissions SET submission_code = ? WHERE id = ?', [$code, $id]);
        $corresponding = $conn->first(
            'SELECT full_name, email, user_id FROM submission_authors WHERE submission_id = ? AND is_corresponding = TRUE LIMIT 1', [$id],
        );
        if ($corresponding === null) {
            return;
        }
        $title = $sub['title'];
        $data = [
            'full_name' => $corresponding['full_name'], 'title' => $title, 'submission_code' => $code,
            'conference_code' => $conference['code'] ?? '',
        ];
        $template = $conn->first(
            "SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'submission_received' LIMIT 1",
        );
        EmailQueue::queue($conn, [
            'userId' => $user, 'conferenceId' => $conferenceId, 'recipientEmail' => $corresponding['email'],
            'templateKey' => 'submission_received',
            'subject' => $template === null ? "Submission $code received" : EmailQueue::render($template['subject'], $data),
            'templateData' => $data, 'entityType' => 'submissions', 'entityId' => $id,
        ]);
        if ($corresponding['user_id'] !== null) {
            Notifications::notifyUser($conn, [
                'userId' => $corresponding['user_id'], 'conferenceId' => $conferenceId, 'type' => 'submission',
                'title' => 'Submission received', 'body' => "\"$title\" ($code) was received.", 'linkPath' => '/portal/author',
                'entityType' => 'submissions', 'entityId' => $id,
            ]);
        }
    }

    public static function withdraw(string $user, string $id, ?string $reason): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $id, $reason): void {
            $sub = self::forAuthor($id, $user, $conn);
            if (!in_array($sub['status'], self::WITHDRAWABLE, true)) {
                throw new ConflictError('This submission cannot be withdrawn from its current status.');
            }
            self::setStatus($conn, $id, 'withdrawn', $reason);
            self::audit($conn, $user, $sub['conference_id'], $id, 'withdraw', ['reason' => $reason]);
        });
    }

    public static function remove(string $user, string $id): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $id): void {
            $sub = self::forAuthor($id, $user, $conn);
            if (!in_array($sub['status'], ['draft', 'submitted'], true) || self::hasReview($id)) {
                throw new ConflictError('Already under review.');
            }
            if ($sub['status'] === 'submitted') {
                self::setStatus($conn, $id, 'withdrawn', 'Deleted by author');
            }
            $conn->run('UPDATE submissions SET deleted_at = NOW(3) WHERE id = ?', [$id]);
            self::audit($conn, $user, $sub['conference_id'], $id, 'delete');
        });
    }

    private static function hasReview(string $id): bool
    {
        return Db::pool()->first(
            "SELECT 1 FROM review_assignments WHERE submission_id = ? AND status IN ('in_progress', 'completed') LIMIT 1", [$id],
        ) !== null;
    }

    private static function setStatus(Connection $conn, string $id, string $status, ?string $reason = null): void
    {
        $conn->run('SET @app_reason = ?', [$reason]);
        try {
            $conn->run('UPDATE submissions SET status = ? WHERE id = ?', [$status, $id]);
        } catch (DbError $error) {
            if ($error->isSignal()) {
                throw new ConflictError($error->sqlMessage);
            }
            throw $error;
        } finally {
            $conn->run('SET @app_reason = NULL');
        }
    }

    private static function assertTrack(string $conferenceId, string $trackId): void
    {
        if (Db::pool()->first('SELECT 1 FROM conference_tracks WHERE id = ? AND conference_id = ? AND is_active = TRUE LIMIT 1',
            [$trackId, $conferenceId]) === null) {
            throw new BadRequestError('Choose a valid, active track in this conference.', ['track_id' => 'Choose a valid track.']);
        }
    }

    private static function assertWordLimit(string $abstract, int $limit): void
    {
        $words = count(preg_split('/[\s\x{FEFF}]+/u', JsString::trim($abstract), -1, PREG_SPLIT_NO_EMPTY));
        if ($words > $limit) {
            throw new BadRequestError("Abstract must be $limit words or fewer (currently $words).",
                ['abstract' => "Abstract must be $limit words or fewer."]);
        }
    }

    private static function audit(Connection $conn, string $user, string $conferenceId, string $id, string $action, ?array $data = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $user, 'conferenceId' => $conferenceId, 'action' => "submission.$action",
            'entityType' => 'submissions', 'entityId' => $id, 'newValues' => $data,
        ]);
    }
}
