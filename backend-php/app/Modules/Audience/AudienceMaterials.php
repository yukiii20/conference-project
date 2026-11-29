<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\BadRequestError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Http\UploadedFile;
use App\Modules\Submissions\SubmissionService;
use App\Storage\FileSend;
use App\Storage\Storage;
use App\Support\Audit;
use App\Support\Crypto;
use Symfony\Component\HttpFoundation\Response;

/** Conference-file portion of audience/materials.ts; paper consent joins are maintained separately. */
final class AudienceMaterials
{
    private const MAX_BYTES = 26214400;

    private static function sniff(string $bytes): ?array
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $types = [
            'application/pdf'=>['pdf','application/pdf'],
            'image/png'=>['png','image/png'],
            'image/jpeg'=>['jpg','image/jpeg'],
        ];
        if (isset($types[$mime])) return $types[$mime];
        if ($mime === 'application/zip') {
            $tmp = tempnam(sys_get_temp_dir(), 'cms-material-');
            if ($tmp === false) return null;
            try {
                file_put_contents($tmp, $bytes);
                $zip = new \ZipArchive();
                if ($zip->open($tmp) !== true) return null;
                try {
                    $xml = $zip->getFromName('[Content_Types].xml') ?: '';
                    if (str_contains($xml, 'wordprocessingml.document.main+xml')) return ['docx','application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
                    if (str_contains($xml, 'presentationml.presentation.main+xml')) return ['pptx','application/vnd.openxmlformats-officedocument.presentationml.presentation'];
                } finally { $zip->close(); }
            } finally { @unlink($tmp); }
        }
        return null;
    }

    private static function filename(string $input, string $ext): string
    {
        $base = preg_replace('/\.[^.]+$/u', '', $input) ?? $input;
        $base = preg_replace('/[^\p{L}\p{N} ._-]/u', '', $base) ?? '';
        $base = mb_substr(trim($base), 0, 120);
        return ($base !== '' ? $base : 'file') . '.' . $ext;
    }

    public static function create(string $actor, string $conference, array $fields, ?UploadedFile $file, array $ctx): array
    {
        if ($file === null || $file->size() === 0) throw new BadRequestError('Choose a file to upload.', ['file'=>'Choose a file to upload.']);
        if ($file->size() > self::MAX_BYTES) throw new BadRequestError('The file must be 25 MB or smaller.', ['file'=>'The file must be 25 MB or smaller.']);
        $type = self::sniff($file->buffer);
        if ($type === null) throw new BadRequestError('Upload a PDF, Word, PowerPoint, PNG or JPG file.', ['file'=>'Upload a PDF, Word, PowerPoint, PNG or JPG file.']);
        [$ext,$mime] = $type;
        $key = 'conferences/' . $conference . '/materials/material-' . Crypto::uuid() . '.' . $ext;
        Storage::driver()->put('private',$key,$file->buffer,$mime);
        try {
            return Db::tx($actor,static function(Connection $c)use($actor,$conference,$fields,$file,$ctx,$key,$ext,$mime):array{
                $next=(int)($c->first('SELECT COALESCE(MAX(display_order),-1)+1 AS next FROM conference_materials WHERE conference_id=?',[$conference])['next']??0);
                $id=Crypto::uuid();
                $name=self::filename($file->originalname,$ext);
                $c->run('INSERT INTO conference_materials (id,conference_id,title,description,storage_path,original_filename,mime_type,size_bytes,display_order,uploaded_by) VALUES (?,?,?,?,?,?,?,?,?,?)',[$id,$conference,$fields['title'],$fields['description']??null,$key,$name,$mime,$file->size(),$next,$actor]);
                Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'material.create','entityType'=>'conference_materials','entityId'=>$id,'newValues'=>['title'=>$fields['title'],'size_bytes'=>$file->size(),'mime_type'=>$mime],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
                return ['id'=>$id,'message'=>'File uploaded.'];
            });
        } catch(\Throwable $e) { Storage::driver()->delete('private',$key); throw $e; }
    }

    public static function listForAudience(string $conference): array
    {
        $rows=Db::query('SELECT id,title,description,original_filename,mime_type,size_bytes FROM conference_materials WHERE conference_id=? AND is_visible=TRUE ORDER BY display_order,created_at',[$conference]);
        $materials = array_map(static fn (array $row): array => [
            'kind' => 'material', 'id' => $row['id'], 'title' => $row['title'], 'description' => $row['description'],
            'authors' => [], 'filename' => $row['original_filename'], 'mime_type' => $row['mime_type'],
            'size_bytes' => (int) $row['size_bytes'],
        ], $rows);
        $files = self::consentedFiles($conference);
        $authors = [];
        if ($files !== []) {
            $ids = array_values(array_unique(array_column($files, 'submission_id')));
            foreach (Db::query('SELECT submission_id, full_name FROM submission_authors WHERE submission_id IN (?)
                ORDER BY submission_id, author_order', [$ids]) as $author) {
                $authors[$author['submission_id']][] = $author['full_name'];
            }
        }
        foreach ($files as $file) {
            $materials[] = [
                'kind' => $file['file_kind'] === 'slides' ? 'slides' : 'paper', 'id' => $file['submission_id'],
                'title' => $file['title'], 'description' => null, 'authors' => $authors[$file['submission_id']] ?? [],
                'filename' => $file['original_filename'], 'mime_type' => $file['mime_type'], 'size_bytes' => (int) $file['size_bytes'],
            ];
        }
        return ['materials' => $materials];
    }

    private static function consentedFiles(string $conference, ?string $submission = null): array
    {
        $params = [$conference];
        $scope = '';
        if ($submission !== null) {
            $scope = 'AND s.id = ?';
            $params[] = $submission;
        }
        $rows = Db::query(
            "SELECT s.id AS submission_id, s.title, f.file_kind, f.storage_path, f.original_filename, f.mime_type, f.size_bytes
             FROM submissions s JOIN submission_files f ON f.submission_id = s.id AND f.status = 'active'
             WHERE s.conference_id = ? AND s.deleted_at IS NULL AND s.status IN ('final_approved', 'scheduled', 'presented') $scope
               AND ((f.file_kind = 'slides' AND s.audience_slides_allowed = TRUE)
                    OR (f.file_kind IN ('camera_ready', 'full_paper') AND f.is_final = TRUE AND s.audience_paper_allowed = TRUE))
             ORDER BY s.title, f.file_kind, f.version DESC",
            $params,
        );
        $submissions = [];
        foreach ($rows as $row) {
            $submissions[$row['submission_id']][$row['file_kind']] ??= $row;
        }
        $files = [];
        foreach ($submissions as $versions) {
            if (isset($versions['slides'])) {
                $files[] = $versions['slides'];
            }
            $paper = $versions['camera_ready'] ?? $versions['full_paper'] ?? null;
            if ($paper !== null) {
                $files[] = $paper;
            }
        }
        return $files;
    }

    private static function requireAuthor(string $user, string $conference, string $submission): void
    {
        $paper = SubmissionService::core($submission);
        if ($paper['conference_id'] !== $conference || !SubmissionService::isAuthor($submission, $user, $paper['created_by'])) {
            throw new NotFoundError('This submission does not exist.');
        }
    }

    public static function readConsent(string $user, string $conference, string $submission): array
    {
        self::requireAuthor($user, $conference, $submission);
        return self::consentValues(Db::pool(), $submission);
    }

    private static function consentValues(Connection $conn, string $submission, bool $lock = false): array
    {
        $sql = 'SELECT audience_slides_allowed, audience_paper_allowed FROM submissions WHERE id = ?';
        $row = $conn->first($lock ? $sql . ' FOR UPDATE' : $sql, [$submission]);
        if ($row === null) {
            throw new NotFoundError('This submission does not exist.');
        }
        return ['slides_allowed' => (bool) $row['audience_slides_allowed'], 'paper_allowed' => (bool) $row['audience_paper_allowed']];
    }

    public static function saveConsent(string $user, string $conference, string $submission, array $input, array $context): void
    {
        self::requireAuthor($user, $conference, $submission);
        Db::tx($user, static function (Connection $conn) use ($user, $conference, $submission, $input, $context): void {
            $old = self::consentValues($conn, $submission, true);
            $conn->run('UPDATE submissions SET audience_slides_allowed = ?, audience_paper_allowed = ? WHERE id = ?',
                [$input['slides_allowed'], $input['paper_allowed'], $submission]);
            Audit::insert($conn, [
                'actorUserId' => $user, 'conferenceId' => $conference, 'action' => 'submission.audience_consent',
                'entityType' => 'submissions', 'entityId' => $submission, 'oldValues' => $old, 'newValues' => $input,
            ] + $context);
        });
    }

    public static function listForOrganiser(string $conference): array
    {
        $rows = Db::query(
            'SELECT id, title, description, original_filename, mime_type, size_bytes, is_visible, display_order, created_at
             FROM conference_materials WHERE conference_id = ? ORDER BY display_order, created_at',
            [$conference],
        );
        foreach ($rows as &$row) {
            $row['size_bytes'] = (int) $row['size_bytes'];
            $row['is_visible'] = (bool) $row['is_visible'];
        }
        return $rows;
    }

    public static function update(string $actor, string $conference, string $id, array $input, array $context): void
    {
        $changes = array_intersect_key($input, array_flip(['title', 'description', 'is_visible', 'display_order']));
        Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $id, $changes, $context): void {
            $current = $conn->first(
                'SELECT title, description, is_visible, display_order
                 FROM conference_materials WHERE id = ? AND conference_id = ? FOR UPDATE',
                [$id, $conference],
            );
            if ($current === null) {
                throw new NotFoundError('This file does not exist.');
            }
            if ($changes === []) {
                return;
            }
            $assignments = implode(', ', array_map(static fn (string $key): string => "$key = ?", array_keys($changes)));
            $conn->run("UPDATE conference_materials SET $assignments WHERE id = ?", [...array_values($changes), $id]);
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conference, 'action' => 'material.update',
                'entityType' => 'conference_materials', 'entityId' => $id, 'oldValues' => $current, 'newValues' => $changes,
            ] + $context);
        });
    }

    public static function sendForOrganiser(string $conference, string $id): Response
    {
        $row = Db::pool()->first(
            'SELECT storage_path, original_filename, mime_type FROM conference_materials WHERE id = ? AND conference_id = ? LIMIT 1',
            [$id, $conference],
        );
        if ($row === null) {
            throw new NotFoundError('This file does not exist.');
        }
        return FileSend::sendPrivateFile($row['storage_path'], $row['original_filename'], $row['mime_type']);
    }

    public static function delete(string $actor,string $conference,string $id,array $ctx): void
    {
        $key=Db::tx($actor,static function(Connection $c)use($actor,$conference,$id,$ctx):string{
            $row=$c->first('SELECT title,storage_path FROM conference_materials WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
            if(!$row)throw new NotFoundError('This file does not exist.');
            $c->run('DELETE FROM conference_materials WHERE id=?',[$id]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'material.delete','entityType'=>'conference_materials','entityId'=>$id,'oldValues'=>['title'=>$row['title']],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
            return $row['storage_path'];
        });
        Storage::driver()->delete('private',$key);
    }

    public static function send(string $conference,string $user,string $kind,string $id): \Symfony\Component\HttpFoundation\Response
    {
        if (!in_array($kind, ['material', 'slides', 'paper'], true)) {
            throw new NotFoundError('This file does not exist.');
        }
        \App\Auth\SessionScope::assertConferenceInSession($conference);
        $registration=Db::pool()->first("SELECT id FROM registrations WHERE conference_id=? AND user_id=? AND status='confirmed' LIMIT 1",[$conference,$user]);
        if(!$registration) throw new \App\Core\ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        if ($kind !== 'material') {
            foreach (self::consentedFiles($conference, $id) as $file) {
                if (($kind === 'slides') === ($file['file_kind'] === 'slides')) {
                    return FileSend::sendPrivateFile($file['storage_path'], $file['original_filename'], $file['mime_type']);
                }
            }
            throw new NotFoundError('This file is not available to download.');
        }
        $row=Db::pool()->first('SELECT storage_path,original_filename,mime_type FROM conference_materials WHERE id=? AND conference_id=? AND is_visible=TRUE LIMIT 1',[$id,$conference]);
        if(!$row) throw new NotFoundError('This file does not exist.');
        return FileSend::sendPrivateFile($row['storage_path'],$row['original_filename'],$row['mime_type']);
    }
}
