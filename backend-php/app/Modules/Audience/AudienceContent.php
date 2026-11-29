<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Db\Db;

/** Read-only audience content queries ported from audience/programme.ts. */
final class AudienceContent
{
    public static function speakers(string $conferenceId): array
    {
        $speakers = Db::query(
            'SELECT id, full_name, designation, affiliation, bio, research_topics, photo_path, speaker_type
             FROM conference_speakers WHERE conference_id = ? AND is_public = TRUE ORDER BY display_order, full_name',
            [$conferenceId],
        );
        if ($speakers === []) {
            return [];
        }
        $sessions = Db::query(
            "SELECT DISTINCT p.speaker_id, s.id, s.title, s.starts_at, s.ends_at, s.status
             FROM presentations p JOIN conference_sessions s ON s.id = p.session_id
             WHERE p.conference_id = ? AND p.speaker_id IN (?) AND p.status <> 'cancelled' AND s.status IN ('published', 'cancelled')
             ORDER BY s.starts_at",
            [$conferenceId, array_column($speakers, 'id')],
        );
        $bySpeaker = [];
        foreach ($sessions as $session) {
            $id = (string) $session['speaker_id'];
            unset($session['speaker_id']);
            $bySpeaker[$id][] = $session;
        }
        foreach ($speakers as &$speaker) {
            $speaker['sessions'] = $bySpeaker[(string) $speaker['id']] ?? [];
        }
        unset($speaker);
        return $speakers;
    }
}
