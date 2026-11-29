<?php

declare(strict_types=1);

namespace App\Modules\AbstractBook;

use App\Core\JsString;
use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
use Collator;
use IntlDateFormatter;
use Symfony\Component\HttpFoundation\Response;

final class AbstractBookService
{
    private const ACCEPTED = ['accepted', 'full_paper_pending', 'full_paper_submitted', 'final_approved', 'scheduled', 'presented', 'completed'];
    private const SUBMITTED = [...self::ACCEPTED, 'submitted', 'under_review', 'revision_required'];

    public static function status(string $conference): array
    {
        self::conference($conference, Db::pool());
        $book = self::book($conference, Db::pool());
        $counts = Db::pool()->first(
            'SELECT SUM(status IN (?)) AS accepted_count, SUM(status IN (?)) AS submitted_count
             FROM submissions WHERE conference_id = ? AND deleted_at IS NULL',
            [self::ACCEPTED, self::SUBMITTED, $conference],
        );
        return [
            'book' => self::withoutPath($book),
            'accepted_count' => (int) ($counts['accepted_count'] ?? 0),
            'submitted_count' => (int) ($counts['submitted_count'] ?? 0),
            'programme_published' => Db::pool()->first(
                "SELECT 1 FROM conference_sessions WHERE conference_id = ? AND status = 'published' LIMIT 1", [$conference],
            ) !== null,
        ];
    }

    public static function generate(string $actor, string $conference, array $options, array $context): array
    {
        $details = self::conference($conference, Db::pool());
        $groups = self::groups($conference, $options);
        $count = array_sum(array_map(static fn (array $group): int => count($group['abstracts']), $groups));
        [$bytes, $pages] = AbstractBookPdf::render($details, $groups);
        $storage = Storage::driver();
        $key = null;
        try {
            [$book, $replace] = Db::tx($actor, static function (Connection $conn) use (
                $actor, $conference, $options, $context, $bytes, $pages, $count, $storage, &$key,
            ): array {
                self::conference($conference, $conn, true);
                $previous = self::book($conference, $conn, true);
                $version = $previous === null ? 1 : 2;
                $key = "abstract-books/$conference/book-v$version-" . substr(Crypto::uuid(), 0, 8) . '.pdf';
                $storage->put('private', $key, $bytes, 'application/pdf');
                $conn->run(
                    'INSERT INTO abstract_books (conference_id, file_path, options, abstract_count, page_count, generated_at, generated_by)
                     VALUES (?, ?, ?, ?, ?, NOW(3), ?)
                     ON DUPLICATE KEY UPDATE file_path = VALUES(file_path), options = VALUES(options),
                         abstract_count = VALUES(abstract_count), page_count = VALUES(page_count),
                         generated_at = VALUES(generated_at), generated_by = VALUES(generated_by)',
                    [$conference, $key, Json::encode($options), $count, $pages, $actor],
                );
                self::audit($conn, $actor, $conference, 'generate', [
                    'newValues' => $options + ['abstract_count' => $count, 'page_count' => $pages],
                ] + $context);
                return [self::withoutPath(self::book($conference, $conn)), $previous['file_path'] ?? null];
            });
        } catch (\Throwable $exception) {
            if ($key !== null) {
                $storage->delete('private', $key);
            }
            throw $exception;
        }
        if ($replace !== null) {
            $storage->delete('private', $replace);
        }
        return $book;
    }

    public static function publish(string $actor, string $conference, bool $published, array $context): void
    {
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $published, $context): void {
            $book = self::book($conference, $conn, true);
            if ($book === null) {
                throw new NotFoundError('Generate the book of abstracts first.');
            }
            $conn->run('UPDATE abstract_books SET is_published = ? WHERE conference_id = ?', [$published, $conference]);
            self::audit($conn, $actor, $conference, $published ? 'publish' : 'unpublish', [
                'oldValues' => ['is_published' => $book['is_published']], 'newValues' => ['is_published' => $published],
            ] + $context);
        });
    }

    public static function publicInfo(string $conference): array
    {
        $book = self::book($conference, Db::pool());
        $published = $book['is_published'] ?? false;
        return ['available' => $published, 'generated_at' => $published ? $book['generated_at'] : null];
    }

    public static function download(string $conference, bool $public): Response
    {
        $book = self::book($conference, Db::pool());
        if ($book === null || ($public && !$book['is_published'])) {
            throw new NotFoundError('The book of abstracts is not available.');
        }
        return FileSend::sendPrivateFile($book['file_path'], 'book-of-abstracts.pdf', missingMessage: $public
            ? 'The book of abstracts is not available right now. Please ask the organisers to publish it again.'
            : 'This book of abstracts is missing from storage. Please generate it again.');
    }

    private static function conference(string $id, Connection $conn, bool $lock = false): array
    {
        $query = 'SELECT id, name, start_date, end_date, venue_name, city, logo_path FROM conferences
                  WHERE id = ? AND deleted_at IS NULL LIMIT 1';
        return $conn->first($lock ? $query . ' FOR UPDATE' : $query, [$id])
            ?? throw new NotFoundError('This conference does not exist.');
    }

    private static function book(string $conference, Connection $conn, bool $lock = false): ?array
    {
        $query = 'SELECT id, file_path, options, abstract_count, page_count, is_published, generated_at
                  FROM abstract_books WHERE conference_id = ? LIMIT 1';
        $row = $conn->first($lock ? $query . ' FOR UPDATE' : $query, [$conference]);
        if ($row === null) {
            return null;
        }
        $row['is_published'] = (bool) $row['is_published'];
        $row['abstract_count'] = (int) $row['abstract_count'];
        $row['page_count'] = (int) $row['page_count'];
        if (is_string($row['options'])) {
            $row['options'] = json_decode($row['options'], false, 512, JSON_THROW_ON_ERROR);
        }
        return $row;
    }

    private static function withoutPath(?array $row): ?array
    {
        unset($row['file_path']);
        return $row;
    }

    private static function audit(Connection $conn, string $actor, string $conference, string $action, array $context): void
    {
        Audit::insert($conn, [
            'actorUserId' => $actor, 'conferenceId' => $conference, 'action' => "abstract_book.$action",
            'entityType' => 'abstract_books', 'entityId' => $conference,
        ] + $context);
    }

    private static function groups(string $conference, array $options): array
    {
        $rows = Db::query(
            "SELECT s.id, s.submission_code, s.title, s.abstract, s.keywords, t.name AS track_name,
                    cs.id AS session_id, cs.title AS session_title, cs.starts_at AS session_starts_at,
                    p.presenter_user_id, p.presentation_order
             FROM submissions s JOIN conference_tracks t ON t.id = s.track_id
             LEFT JOIN presentations p ON p.submission_id = s.id AND p.status <> 'cancelled'
             LEFT JOIN conference_sessions cs ON cs.id = p.session_id AND cs.status = 'published'
             WHERE s.conference_id = ? AND s.deleted_at IS NULL AND s.status IN (?)",
            [$conference, $options['only_accepted'] ? self::ACCEPTED : self::SUBMITTED],
        );
        if ($rows === []) {
            return [];
        }
        $authors = [];
        foreach (Db::query(
            'SELECT submission_id, user_id, full_name, affiliation, is_corresponding
             FROM submission_authors WHERE submission_id IN (?) ORDER BY submission_id, author_order',
            [array_column($rows, 'id')],
        ) as $author) {
            $authors[$author['submission_id']][] = $author;
        }
        $collator = new Collator('en_US');
        $byTitle = static fn (array $a, array $b): int => (int) $collator->compare($a['title'], $b['title']);
        $map = static function (array $row) use ($authors): array {
            $people = $authors[$row['id']] ?? [];
            $presenter = $row['presenter_user_id'];
            if ($presenter === null) {
                foreach ($people as $person) {
                    if ($person['is_corresponding']) {
                        $presenter = $person['user_id'];
                        break;
                    }
                }
            }
            $keywords = is_string($row['keywords']) ? json_decode($row['keywords'], true) : $row['keywords'];
            return [
                'id' => $row['id'], 'submission_code' => $row['submission_code'], 'title' => $row['title'],
                'abstract' => $row['abstract'], 'keywords' => is_array($keywords) ? array_map(JsString::from(...), $keywords) : [],
                'authors' => array_map(static fn (array $person) => [
                    'full_name' => $person['full_name'], 'affiliation' => $person['affiliation'],
                    'presenting' => $presenter !== null && $person['user_id'] === $presenter,
                ], $people),
            ];
        };
        if ($options['order'] === 'title') {
            usort($rows, $byTitle);
            return [['heading' => 'Abstracts', 'abstracts' => array_map($map, $rows)]];
        }
        if ($options['order'] === 'track') {
            $tracks = [];
            foreach ($rows as $row) {
                $tracks[$row['track_name']][] = $row;
            }
            uksort($tracks, static fn ($a, $b): int => (int) $collator->compare((string) $a, (string) $b));
            $groups = [];
            foreach ($tracks as $heading => $papers) {
                usort($papers, $byTitle);
                $groups[] = ['heading' => (string) $heading, 'abstracts' => array_map($map, $papers)];
            }
            return $groups;
        }
        $sessions = [];
        $unscheduled = [];
        foreach ($rows as $row) {
            if ($row['session_id'] === null) {
                $unscheduled[] = $row;
            } else {
                $sessions[$row['session_id']][] = $row;
            }
        }
        $format = new IntlDateFormatter('en_GB', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'Asia/Kathmandu',
            IntlDateFormatter::GREGORIAN, "EEE d MMM, HH:mm");
        uasort($sessions, static fn (array $a, array $b): int => $a[0]['session_starts_at'] <=> $b[0]['session_starts_at']);
        $groups = [];
        foreach ($sessions as $papers) {
            usort($papers, static fn (array $a, array $b): int => (int) $a['presentation_order'] <=> (int) $b['presentation_order']);
            $groups[] = [
                'heading' => $papers[0]['session_title'], 'subheading' => $format->format($papers[0]['session_starts_at']),
                'abstracts' => array_map($map, $papers),
            ];
        }
        if ($unscheduled !== []) {
            usort($unscheduled, $byTitle);
            $groups[] = ['heading' => 'Not in the programme', 'abstracts' => array_map($map, $unscheduled)];
        }
        return $groups;
    }
}
