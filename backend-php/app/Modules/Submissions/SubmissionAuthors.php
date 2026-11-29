<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\Json;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class SubmissionAuthors
{
    private const MISSING = 'This author does not exist on this submission.';

    public static function add(string $user, string $submission, array $input): string
    {
        return Db::tx($user, static function (Connection $conn) use ($user, $submission, $input): string {
            $sub = self::editable($conn, $submission, $user);
            $linked = self::link($conn, $input['email'], $input['is_corresponding']);
            if ($input['is_corresponding']) {
                $conn->run('UPDATE submission_authors SET is_corresponding = FALSE WHERE submission_id = ? AND is_corresponding = TRUE',
                    [$submission]);
            }
            $order = ($conn->first('SELECT MAX(author_order) AS max_order FROM submission_authors WHERE submission_id = ?',
                [$submission])['max_order'] ?? 0) + 1;
            $id = Crypto::uuid();
            try {
                $conn->run(
                    'INSERT INTO submission_authors (id, submission_id, user_id, author_order, full_name, email,
                        affiliation, department, country, orcid, is_corresponding) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $submission, $linked, $order, $input['full_name'], $input['email'], $input['affiliation'] ?? null,
                        $input['department'] ?? null, $input['country'] ?? null, $input['orcid'] ?? null, $input['is_corresponding']],
                );
            } catch (DbError $error) {
                if ($error->errno === 1062) {
                    throw new ConflictError('This email is already an author on this submission.');
                }
                throw $error;
            }
            self::audit($conn, $user, $sub['conference_id'], $id, 'add', $input);
            return $id;
        });
    }

    public static function update(string $user, string $submission, string $id, array $input): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $submission, $id, $input): void {
            $sub = self::editable($conn, $submission, $user);
            $author = $conn->first('SELECT id, author_order, email, is_corresponding FROM submission_authors
                WHERE id = ? AND submission_id = ? LIMIT 1 FOR UPDATE', [$id, $submission]) ?? throw new NotFoundError(self::MISSING);
            if (($input['is_corresponding'] ?? false) && !$author['is_corresponding']) {
                $linked = self::link($conn, $input['email'] ?? $author['email'], true);
                $conn->run('UPDATE submission_authors SET is_corresponding = FALSE
                    WHERE submission_id = ? AND is_corresponding = TRUE AND id <> ?', [$submission, $id]);
                $conn->run('UPDATE submission_authors SET user_id = ? WHERE id = ?', [$linked, $id]);
            }
            $fields = array_intersect_key($input, array_flip(['full_name', 'email', 'affiliation', 'department', 'country', 'orcid', 'is_corresponding']));
            if ($fields !== []) {
                $assignments = implode(', ', array_map(static fn ($field) => "$field = ?", array_keys($fields)));
                $conn->run("UPDATE submission_authors SET $assignments WHERE id = ?", [...array_values($fields), $id]);
            }
            if (isset($input['author_order'])) {
                self::reorder($conn, $submission, $id, $author['author_order'], $input['author_order']);
            }
            self::audit($conn, $user, $sub['conference_id'], $id, 'update', $input);
        });
    }

    public static function remove(string $user, string $submission, string $id): void
    {
        Db::tx($user, static function (Connection $conn) use ($user, $submission, $id): void {
            $sub = self::editable($conn, $submission, $user);
            $count = $conn->first('SELECT COUNT(*) AS n FROM submission_authors WHERE submission_id = ?', [$submission])['n'];
            if ($count <= 1) {
                throw new BadRequestError('A submission must have at least one author.');
            }
            $author = $conn->first('SELECT is_corresponding FROM submission_authors WHERE id = ? AND submission_id = ? LIMIT 1',
                [$id, $submission]) ?? throw new NotFoundError(self::MISSING);
            if ($author['is_corresponding']) {
                throw new BadRequestError('Make someone else the corresponding author first.');
            }
            $conn->run('DELETE FROM submission_authors WHERE id = ?', [$id]);
            self::audit($conn, $user, $sub['conference_id'], $id, 'delete');
        });
    }

    private static function editable(Connection $conn, string $id, string $user): array
    {
        $sub = SubmissionService::forAuthor($id, $user, $conn);
        if (!in_array($sub['status'], SubmissionService::EDITABLE, true)) {
            throw new ConflictError('Co-authors can only be changed while the submission is a draft or needs revision.');
        }
        return $sub;
    }

    private static function link(Connection $conn, string $email, bool $required): ?string
    {
        $linked = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$email])['id'] ?? null;
        if ($linked === null && $required) {
            throw new BadRequestError('The corresponding author must already have an account with this email.',
                ['email' => 'This person needs an account first.']);
        }
        return $linked;
    }

    private static function reorder(Connection $conn, string $submission, string $id, int $current, int $new): void
    {
        if ($current === $new) {
            return;
        }
        $conflict = $conn->first(
            'SELECT id FROM submission_authors WHERE submission_id = ? AND author_order = ? AND id <> ? LIMIT 1',
            [$submission, $new, $id],
        );
        if ($conflict !== null) {
            $used = array_fill_keys(array_column($conn->query(
                'SELECT author_order FROM submission_authors WHERE submission_id = ?', [$submission],
            ), 'author_order'), true);
            $temporary = 1;
            while (isset($used[$temporary])) {
                $temporary++;
            }
            if ($temporary > 50) {
                throw new ConflictError('Could not reorder authors.');
            }
            $conn->run('UPDATE submission_authors SET author_order = ? WHERE id = ?', [$temporary, $id]);
            $conn->run('UPDATE submission_authors SET author_order = ? WHERE id = ?', [$current, $conflict['id']]);
        }
        $conn->run('UPDATE submission_authors SET author_order = ? WHERE id = ?', [$new, $id]);
    }

    private static function audit(Connection $conn, string $user, string $conferenceId, string $id, string $action, ?array $data = null): void
    {
        Audit::insert($conn, [
            'actorUserId' => $user, 'conferenceId' => $conferenceId, 'action' => "submission.author.$action",
            'entityType' => 'submission_authors', 'entityId' => $id, 'newValues' => $data === [] ? Json::obj() : $data,
        ]);
    }
}
