<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\NotFoundError;
use App\Db\Db;
use App\Modules\Schedule\ScheduleService;

/** Read-only audience content queries ported from audience/programme.ts. */
final class AudienceContent
{
    public static function programme(string $conferenceId, string $userId): array
    {
        $conference = Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId]);
        if ($conference === null) {
            throw new NotFoundError('This conference does not exist.');
        }
        $sessions = ScheduleService::getAudienceSchedule($conferenceId);
        $registration = Db::pool()->first("SELECT id FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1", [$conferenceId, $userId]);
        $stars = array_fill_keys(array_column(Db::query('SELECT session_id FROM agenda_items WHERE conference_id = ? AND user_id = ?', [$conferenceId, $userId]), 'session_id'), true);
        $attendance = array_fill_keys(array_column(Db::query('SELECT session_id FROM session_attendance WHERE conference_id = ? AND user_id = ?', [$conferenceId, $userId]), 'session_id'), true);
        $latest = Db::query(
            'SELECT sc.session_id, sc.created_at, sc.summary, sc.change_kinds FROM schedule_changes sc
             JOIN (SELECT session_id, MAX(id) AS id FROM schedule_changes WHERE conference_id = ? GROUP BY session_id) recent ON recent.id = sc.id',
            [$conferenceId],
        );
        $changes = [];
        foreach ($latest as $row) {
            $kinds = is_array($row['change_kinds']) ? $row['change_kinds'] : (json_decode((string) $row['change_kinds'], true) ?? []);
            $changes[(string) $row['session_id']] = ['at' => $row['created_at'], 'summary' => $row['summary'], 'kinds' => $kinds];
        }

        $tracks = [];
        $rooms = [];
        foreach ($sessions as $session) {
            if ($session['track'] !== null) $tracks[(string) $session['track']['id']] = $session['track'];
            if ($session['room'] !== null) $rooms[(string) $session['room']['id']] = ['id' => $session['room']['id'], 'name' => $session['room']['name']];
        }
        $sortByName = static function (array &$rows): void {
            usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));
        };
        $tracks = array_values($tracks);
        $rooms = array_values($rooms);
        $sortByName($tracks);
        $sortByName($rooms);

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach ($sessions as &$session) {
            $session['starred'] = isset($stars[$session['id']]);
            $session['attended'] = isset($attendance[$session['id']]);
            $session['schedule_change'] = $changes[(string) $session['id']] ?? null;
            $session['online_window'] = $session['delivery_mode'] === 'in_person' || $session['status'] === 'cancelled'
                ? null
                : self::onlineWindow($session['starts_at'], $session['ends_at'], $now);
        }
        unset($session);
        return ['timezone' => $conference['timezone'], 'registered' => $registration !== null, 'sessions' => $sessions, 'tracks' => $tracks, 'rooms' => $rooms];
    }

    private static function onlineWindow(mixed $startsAt, mixed $endsAt, \DateTimeImmutable $now): array
    {
        $start = $startsAt instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($startsAt) : new \DateTimeImmutable((string) $startsAt, new \DateTimeZone('UTC'));
        $end = $endsAt instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($endsAt) : new \DateTimeImmutable((string) $endsAt, new \DateTimeZone('UTC'));
        $opens = $start->modify('-15 minutes');
        return ['opens_at' => \App\Core\Json::isoDate($opens), 'closes_at' => \App\Core\Json::isoDate($end), 'open' => $now >= $opens && $now <= $end];
    }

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
