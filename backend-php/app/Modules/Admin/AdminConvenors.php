<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\Env;
use App\Core\ConflictError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Email\InlineEmail;
use App\Http\Res;
use App\Support\Audit;
use App\Support\Crypto;

final class AdminConvenors
{
    public static function appoint(string $actor, string $conference, array $input, bool $allowInvite, array $context): array
    {
        $emailLogId = null;
        $result = Db::tx($actor, static function (Connection $conn) use ($actor, $conference, $input, $allowInvite, $context, &$emailLogId): array {
            $row = $conn->first(
                'SELECT id, name, slug FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE',
                [$conference],
            );
            if ($row === null) {
                throw new NotFoundError('This conference does not exist.');
            }
            $user = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$input['email']]);
            $invited = $user === null;
            if ($invited && !$allowInvite) {
                throw new NotFoundError('No account exists for that email yet.');
            }
            if ($user === null) {
                [$target, $emailLogId] = self::invite($conn, $actor, $row, $input);
            } else {
                $target = $user['id'];
            }
            $conn->run(
                "UPDATE conference_members SET status = 'removed'
                 WHERE conference_id = ? AND role_code = 'convenor' AND status = 'active'",
                [$conference],
            );
            $activation = $conn->run(
                "UPDATE conference_members SET status = 'active' WHERE conference_id = ? AND user_id = ? AND role_code = 'convenor'",
                [$conference, $target],
            );
            if ($activation->affectedRows === 0) {
                $conn->run(
                    "INSERT INTO conference_members (conference_id, user_id, role_code, added_by) VALUES (?, ?, 'convenor', ?)",
                    [$conference, $target, $actor],
                );
            }
            $new = ['email' => $input['email']];
            if ($allowInvite) {
                $new['invited'] = $invited;
            }
            Audit::insert($conn, [
                'actorUserId' => $actor, 'conferenceId' => $conference, 'entityType' => 'conference_members', 'entityId' => $target,
                'action' => $allowInvite ? 'conference.invite_convenor' : 'conference.appoint_convenor',
                'newValues' => $new,
            ] + $context);
            return ['invited' => $invited, 'appointed' => true];
        });
        if ($emailLogId !== null) {
            // Sent right away (like member invitations), so the administrator sees whether it really went out;
            // if the provider is unavailable it stays queued and the worker sends it later.
            $result['email'] = InlineEmail::sendQueued($emailLogId);
        }
        return $result;
    }

    /**
     * A new one-time set-password link for an invited convenor who never set a password (e.g. to retry an
     * invitation whose link was removed from the email log). Earlier unused links stop working.
     * @return string the new link
     */
    public static function reissueInvitation(Connection $conn, string $userId, string $conferenceId, string $actor): string
    {
        $user = $conn->first('SELECT id, password_hash, status FROM users WHERE id = ? LIMIT 1 FOR UPDATE', [$userId])
            ?? throw new NotFoundError('The invited account no longer exists.');
        if ($user['password_hash'] !== null) {
            throw new ConflictError('This person has already set a password. They can sign in, or use "Forgot password".');
        }
        if ($user['status'] !== 'active') {
            throw new ConflictError('This account is not active.');
        }
        $slug = $conn->first('SELECT slug FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId])['slug']
            ?? throw new NotFoundError('This conference does not exist.');
        $conn->run(
            "UPDATE auth_tokens SET expires_at = NOW(3) WHERE user_id = ? AND purpose = 'invitation' AND used_at IS NULL AND expires_at > NOW(3)",
            [$userId],
        );
        $token = Crypto::generateToken();
        $conn->run(
            "INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, created_by) VALUES (?, 'invitation', ?, ?, ?)",
            [$userId, Crypto::sha256($token), Crypto::now()->modify('+7 days'), $actor],
        );
        return Env::get('APP_URL') . '/set-password?token=' . $token . '&conference=' . Res::encodeURIComponent($slug);
    }

    /** @return array{0: string, 1: int} the new user id and the queued email */
    private static function invite(Connection $conn, string $actor, array $conference, array $input): array
    {
        $conn->run('INSERT INTO users (email, full_name, phone) VALUES (?, ?, ?)', [$input['email'], $input['full_name'], $input['phone']]);
        $target = $conn->first('SELECT id FROM users WHERE email = ? LIMIT 1', [$input['email']])['id'];
        $token = Crypto::generateToken();
        $conn->run(
            "INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, created_by) VALUES (?, 'invitation', ?, ?, ?)",
            [$target, Crypto::sha256($token), Crypto::now()->modify('+7 days'), $actor],
        );
        $template = $conn->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key = 'convenor_invitation' LIMIT 1");
        $url = Env::get('APP_URL') . '/set-password?token=' . $token . '&conference=' . Res::encodeURIComponent($conference['slug']);
        $data = ['full_name' => $input['full_name'], 'conference_name' => $conference['name'], 'invite_url' => $url];
        $emailLogId = EmailQueue::queue($conn, [
            'userId' => $target, 'conferenceId' => $conference['id'], 'recipientEmail' => $input['email'],
            'templateKey' => 'convenor_invitation', 'templateData' => $data,
            'subject' => $template ? EmailQueue::render($template['subject'], $data) : 'You have been appointed convenor of ' . $conference['name'],
        ]);
        return [$target, $emailLogId];
    }
}
