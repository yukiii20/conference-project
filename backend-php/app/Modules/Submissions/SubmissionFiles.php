<?php

declare(strict_types=1);

namespace App\Modules\Submissions;

use App\Core\BadRequestError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SubmissionFiles
{
    private const KINDS = ['abstract', 'full_paper', 'camera_ready', 'supplementary', 'slides'];

    public static function upload(string $user, string $submission, string $kind, array $files): array
    {
        if (array_diff_key($files, ['file' => true]) || is_array($files['file'] ?? null)) {
            throw new BadRequestError('Could not read the uploaded file.');
        }
        $file = $files['file'] ?? null;
        if ($file instanceof UploadedFile) {
            if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new BadRequestError('This file is too large.');
            }
            if (!$file->isValid()) {
                throw new BadRequestError('Could not read the uploaded file.');
            }
            if ($file->getSize() > 100 * 1024 * 1024) {
                throw new BadRequestError('This file is too large.');
            }
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new BadRequestError('Unknown file kind.');
        }
        if (!$file instanceof UploadedFile) {
            throw new BadRequestError('Choose a file to upload.');
        }
        $sub = SubmissionService::forAuthor($submission, $user);
        self::assertOpen($sub, $kind);
        $limit = SubmissionService::settings($sub['conference_id'])['max_file_size_mb'];
        if ($file->getSize() > $limit * 1024 * 1024) {
            throw new BadRequestError("File must be $limit MB or smaller.");
        }
        $source = $file->getPathname();
        $bytes = file_get_contents($source);
        if ($bytes === false || $bytes === '') {
            throw new BadRequestError('The uploaded file is empty.');
        }
        $extension = SubmissionFileTypes::extension($bytes, $kind, $source);
        $clean = DocumentMetadata::strip($bytes, $source, $extension);
        $mime = SubmissionFileTypes::MIME[$extension];
        $clientName = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = substr(preg_replace('/[^A-Za-z0-9 ._-]/', '_', $clientName), 0, 200) ?: 'file';
        $originalSize = strlen($bytes);
        unset($bytes);
        $storage = Storage::driver();
        $key = null;

        try {
            return Db::tx($user, static function (Connection $conn) use ($user, $submission, $kind, $extension,
                $mime, $name, $clean, $originalSize, $storage, &$key): array {
                $sub = SubmissionService::forAuthor($submission, $user, $conn);
                self::assertOpen($sub, $kind);
                $conferenceId = $sub['conference_id'];
                $version = ($conn->first(
                    'SELECT MAX(version) AS max_version FROM submission_files WHERE submission_id = ? AND file_kind = ? FOR UPDATE',
                    [$submission, $kind],
                )['max_version'] ?? 0) + 1;
                $conn->run(
                    "UPDATE submission_files SET status = 'superseded' WHERE submission_id = ? AND file_kind = ? AND status = 'active'",
                    [$submission, $kind],
                );
                $key = "submissions/$conferenceId/$submission/$kind-v$version-" . substr(Crypto::uuid(), 0, 8) . ".$extension";
                $storage->put('private', $key, $clean);
                $id = Crypto::uuid();
                $conn->run(
                    "INSERT INTO submission_files
                        (id, submission_id, file_kind, version, storage_path, original_filename, mime_type,
                            size_bytes, checksum_sha256, status, uploaded_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?)",
                    [$id, $submission, $kind, $version, $key, $name, $mime, strlen($clean), hash('sha256', $clean), $user],
                );
                $row = $conn->first('SELECT uploaded_at FROM submission_files WHERE id = ?', [$id]);
                if ($kind === 'full_paper' && in_array($sub['status'], ['accepted', 'full_paper_pending'], true)) {
                    $conn->run("UPDATE submissions SET status = 'full_paper_submitted' WHERE id = ?", [$submission]);
                }
                Audit::insert($conn, [
                    'actorUserId' => $user, 'conferenceId' => $conferenceId,
                    'action' => 'submission.file.upload', 'entityType' => 'submission_files', 'entityId' => $id,
                    'newValues' => ['file_kind' => $kind, 'version' => $version, 'original_filename' => $name, 'size_bytes' => $originalSize],
                ]);
                return [
                    'id' => $id, 'file_kind' => $kind, 'version' => $version, 'status' => 'active',
                    'original_filename' => $name, 'mime_type' => $mime, 'size_bytes' => $originalSize, 'uploaded_at' => $row['uploaded_at'],
                ];
            });
        } catch (\Throwable $error) {
            if ($key !== null) {
                $storage->delete('private', $key);
            }
            throw $error;
        }
    }

    public static function download(string $user, string $submission, string $id): array
    {
        $sub = SubmissionService::core($submission);
        $file = Db::pool()->first(
            'SELECT storage_path, original_filename, mime_type, file_kind, version FROM submission_files
            WHERE id = ? AND submission_id = ? LIMIT 1', [$id, $submission],
        ) ?? throw new NotFoundError('This file does not exist.');
        $filename = $file['original_filename'];
        if (!SubmissionService::isAuthor($submission, $user, $sub['created_by'])) {
            try {
                Guards::assertConferencePermission($user, $sub['conference_id'], 'submission.read_all');
            } catch (ForbiddenError) {
                $assignment = Db::pool()->first(
                    "SELECT 1 FROM review_assignments WHERE submission_id = ? AND reviewer_id = ?
                        AND status IN ('assigned', 'in_progress', 'completed') LIMIT 1",
                    [$submission, $user],
                );
                if ($assignment === null) {
                    throw new ForbiddenError('You do not have permission to download this file.');
                }
                if (SubmissionService::settings($sub['conference_id'])['review_mode'] !== 'open') {
                    $code = preg_replace('/[^A-Za-z0-9_-]/', '', $sub['submission_code'] ?? 'paper') ?: 'paper';
                    $parts = explode('.', strtolower($filename));
                    $ext = end($parts);
                    $filename = "$code-{$file['file_kind']}-v{$file['version']}.$ext";
                }
            }
        }
        return ['path' => $file['storage_path'], 'name' => $filename, 'mime' => $file['mime_type']];
    }

    private static function assertOpen(array $sub, string $kind): void
    {
        $status = $sub['status'];
        $conference = $sub['conference_id'];
        $open = match ($kind) {
            'abstract', 'supplementary' => in_array($status, SubmissionService::ABSTRACT_UPLOAD, true),
            'full_paper', 'slides' => in_array($status, SubmissionService::FULL_PAPER_UPLOAD, true)
                && DeadlineWindow::isOpen(DeadlineWindow::load($conference, 'full_paper')),
            'camera_ready' => $status === 'final_approved'
                && DeadlineWindow::isOpen(DeadlineWindow::load($conference, 'final_paper')),
        };
        if (!$open) {
            throw new BadRequestError('You cannot upload this kind of file right now.');
        }
    }
}
