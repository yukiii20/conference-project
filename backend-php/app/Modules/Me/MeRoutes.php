<?php

declare(strict_types=1);

namespace App\Modules\Me;

use App\Core\NotFoundError;
use App\Db\Db;
use App\Http\Middleware\Guards;
use App\Http\Middleware\RateLimit;
use App\Http\Middleware\Validate;
use App\Http\Req;
use App\Http\Res;
use App\Http\Router;
use App\Modules\Auth\AuthService;
use App\Modules\Auth\AuthValidation;
use App\Storage\AvatarThumbnail;
use App\Storage\RasterImage;
use App\Support\Crypto;
use App\Validation\Z;

/** User-scoped profile, notification, chair-session and certificate endpoints. */
final class MeRoutes
{
    public static function router(): Router
    {
        $r = new Router();
        $auth = Guards::auth();
        $optionalText = static fn (int $max, string $label) => Z::string()->trim()->max($max, "$label must be $max characters or fewer.")->transform(static fn ($v) => $v === '' ? null : $v)->nullable()->optional();
        $profile = Z::object([
            'full_name' => AuthValidation::name()->optional(),
            'phone' => AuthValidation::phone()->optional(),
            'institution' => $optionalText(300, 'Institution'),
            'department' => $optionalText(300, 'Department'),
            'position' => $optionalText(200, 'Position'),
            'country' => Z::string()->trim()->transform(static fn ($v) => strtoupper($v))->refine(static fn ($v) => $v === '' || preg_match('/^[A-Z]{2}$/', $v), 'Use a 2-letter country code, e.g. NP.')->transform(static fn ($v) => $v === '' ? null : $v)->nullable()->optional(),
            'orcid' => Z::string()->trim()->refine(static fn ($v) => $v === '' || preg_match('/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/', $v), 'Use the format 0000-0000-0000-000X.')->transform(static fn ($v) => $v === '' ? null : $v)->nullable()->optional(),
            'bio' => $optionalText(1000, 'Bio'),
        ]);
        $r->get('/profile', $auth, static fn (Req $q) => Res::json(['user' => AuthService::getUserProfile($q->user->id)]));
        $r->patch('/profile', $auth, Validate::body($profile), static function (Req $q) {
            $input = $q->body;
            $current = AuthService::getUserProfile($q->user->id);
            if ($current !== null) {
                $fields = ['full_name','phone','institution','department','position','country','orcid','bio'];
                $old = $new = [];
                foreach ($fields as $field) if (array_key_exists($field, $input) && ($current[$field] ?? null) !== $input[$field]) { $old[$field] = $current[$field] ?? null; $new[$field] = $input[$field]; }
                AuthService::updateProfile($q->user->id, $input);
                if ($new) \App\Db\Db::tx($q->user->id, static fn ($c) => \App\Support\Audit::insert($c, ['actorUserId'=>$q->user->id,'action'=>'profile.update','entityType'=>'users','entityId'=>$q->user->id,'oldValues'=>$old,'newValues'=>$new]));
            }
            return Res::json(['user' => AuthService::getUserProfile($q->user->id)]);
        });
        $r->post('/photo', $auth, RateLimit::upload(), static function (Req $q) {
            $file = $q->files['file'] ?? null;
            if (array_diff_key($q->files, ['file' => true]) || is_array($file)) {
                throw new \App\Core\BadRequestError('Could not read the uploaded file.');
            }
            if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) throw new \App\Core\BadRequestError('Choose an image to upload.');
            $processed = RasterImage::process($file, 5 * 1024 * 1024, 512);
            $uuid = Crypto::uuid();
            $path = 'avatars/' . $q->user->id . '/' . $uuid . '.' . $processed['ext'];
            \App\Storage\Storage::driver()->put('public', $path, $processed['bytes']);
            try {
                // The small copy lists show; without it they fall back to the full photo, so it never blocks an upload.
                AvatarThumbnail::storeFor($path, $file);
            } catch (\Throwable $e) {
                \App\Support\Log::error('Profile photo thumbnail could not be written', $e);
            }
            $previous = AuthService::getUserProfile($q->user->id)['photo_path'] ?? null;
            AuthService::updateProfile($q->user->id, ['photo_path' => $path]);
            Db::tx($q->user->id, static fn ($c) => \App\Support\Audit::insert($c, ['actorUserId'=>$q->user->id,'action'=>'profile.photo_path','entityType'=>'users','entityId'=>$q->user->id,'oldValues'=>['photo_path'=>$previous],'newValues'=>['photo_path'=>$path]]));
            if (self::isOwnAvatar($q->user->id, $previous)) { \App\Storage\Storage::driver()->delete('public', $previous); AvatarThumbnail::deleteFor($previous); }
            return Res::json(['path'=>$path]);
        });
        $r->delete('/photo', $auth, static function (Req $q) {
            $old = AuthService::getUserProfile($q->user->id)['photo_path'] ?? null;
            AuthService::updateProfile($q->user->id, ['photo_path' => null]);
            Db::tx($q->user->id, static fn ($c) => \App\Support\Audit::insert($c, ['actorUserId'=>$q->user->id,'action'=>'profile.photo_path','entityType'=>'users','entityId'=>$q->user->id,'oldValues'=>['photo_path'=>$old],'newValues'=>['photo_path'=>null]]));
            if (self::isOwnAvatar($q->user->id, $old)) { \App\Storage\Storage::driver()->delete('public', $old); AvatarThumbnail::deleteFor($old); }
            return Res::json(['message'=>'Removed.']);
        });
        $r->get('/notifications', $auth, static function (Req $q) {
            $bound = \App\Auth\SessionScope::sessionConferenceId();
            $scope = $bound ? ' AND (conference_id IS NULL OR conference_id = ?)' : '';
            $unread = in_array($q->query['unread'] ?? null, ['1','true'], true) ? ' AND read_at IS NULL' : '';
            $rows = Db::query('SELECT id, conference_id, type, title, body, link_path, read_at, created_at FROM notifications WHERE user_id = ?'.$unread.$scope.' ORDER BY created_at DESC LIMIT 50', $bound ? [$q->user->id,$bound] : [$q->user->id]);
            return Res::json(['notifications'=>$rows]);
        });
        $r->post('/notifications/read-all', $auth, static function (Req $q) {
            $bound = \App\Auth\SessionScope::sessionConferenceId(); $scope = $bound ? ' AND (conference_id IS NULL OR conference_id = ?)' : '';
            Db::run('UPDATE notifications SET read_at = NOW(3) WHERE user_id = ? AND read_at IS NULL'.$scope, $bound ? [$q->user->id,$bound] : [$q->user->id]);
            return Res::json(['message'=>'All notifications marked read.']);
        });
        $r->post('/notifications/:id/read', $auth, static function (Req $q) {
            $bound = \App\Auth\SessionScope::sessionConferenceId(); $scope = $bound ? ' AND (conference_id IS NULL OR conference_id = ?)' : '';
            $params = [$q->params['id'],$q->user->id]; if ($bound) $params[] = $bound;
            $changed = Db::run('UPDATE notifications SET read_at = NOW(3) WHERE id = ? AND user_id = ? AND read_at IS NULL'.$scope, $params);
            if ($changed->affectedRows === 0) {
                $rows = Db::query('SELECT 1 FROM notifications WHERE id = ? AND user_id = ?'.$scope.' LIMIT 1', $params);
                if (!$rows) throw new NotFoundError('This notification does not exist.');
            }
            return Res::json(['message'=>'Marked read.']);
        });
        $r->get('/chair-sessions', $auth, static function (Req $q) {
            $rows = Db::query("SELECT s.conference_id, co.name AS conference_name, s.id AS session_id, s.title, r.name AS room_name, s.starts_at, s.ends_at FROM session_chairs c JOIN conference_sessions s ON s.id=c.session_id JOIN conferences co ON co.id=s.conference_id JOIN rooms r ON r.id=s.room_id WHERE c.user_id=? AND s.status <> 'cancelled' ORDER BY s.starts_at", [$q->user->id]);
            $bound = \App\Auth\SessionScope::sessionConferenceId(); if ($bound) $rows = array_values(array_filter($rows, static fn($x) => $x['conference_id'] === $bound));
            return Res::json(['sessions'=>$rows]);
        });
        $r->get('/certificates', $auth, static function (Req $q) {
            $rows = Db::query("SELECT c.id, c.recipient_name, c.certificate_type, c.certificate_number, c.issued_at, c.status, c.revoked_reason, c.verification_token, c.conference_id, co.name AS conference_name, co.slug AS conference_slug FROM certificates c JOIN conferences co ON co.id=c.conference_id LEFT JOIN conference_deadlines cd ON cd.conference_id=c.conference_id AND cd.deadline_type='certificate_release' AND cd.opens_at <= NOW(3) WHERE c.recipient_user_id=? AND (c.status='revoked' OR cd.id IS NOT NULL) ORDER BY c.issued_at DESC", [$q->user->id]);
            $bound = \App\Auth\SessionScope::sessionConferenceId(); if ($bound) $rows = array_values(array_filter($rows, static fn($x) => $x['conference_id'] === $bound));
            return Res::json(['certificates'=>$rows]);
        });
        return $r;
    }

    /**
     * Only a photo this route stored for this user may be deleted. photo_path can also be set through PATCH
     * /api/auth/profile (Node contract), so without this check a user could point it at any public key (a conference
     * logo, a speaker photo, someone else's avatar) and delete that file by replacing or removing "their" photo
     * (code review coverage audit, CR-2).
     */
    private static function isOwnAvatar(string $userId, mixed $path): bool
    {
        return is_string($path) && str_starts_with($path, 'avatars/' . $userId . '/') && !str_contains($path, '..');
    }
}
