<?php

declare(strict_types=1);

namespace App\Modules\Audience;

use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Db;
use App\Modules\Schedule\ScheduleService;

/** Read-only audience content queries ported from audience/programme.ts. */
final class AudienceContent
{
    private const ACCEPTED_STATUSES = ['accepted', 'full_paper_pending', 'full_paper_submitted', 'final_approved', 'scheduled', 'presented', 'completed'];

    /** Port of audience/programme.ts joinOnline; link disclosure and attendance share the same eligibility window. */
    public static function joinOnline(string $conferenceId, string $sessionId, string $userId): array
    {
        \App\Auth\SessionScope::assertConferenceInSession($conferenceId);
        $registration = Db::pool()->first("SELECT id FROM registrations WHERE conference_id=? AND user_id=? AND status='confirmed' LIMIT 1", [$conferenceId,$userId]);
        if ($registration === null) throw new ForbiddenError('You need a confirmed registration for this conference to do this. Open "My ticket" to register or check your payment.');
        $session = Db::pool()->first('SELECT id,status,delivery_mode,online_url,online_instructions,starts_at,ends_at FROM conference_sessions WHERE id=? AND conference_id=? LIMIT 1',[$sessionId,$conferenceId]);
        if ($session === null || $session['status'] === 'draft') throw new NotFoundError('This session does not exist.');
        if ($session['status'] === 'cancelled') throw new ForbiddenError('This session has been cancelled.');
        if ($session['delivery_mode'] === 'in_person' || !$session['online_url']) throw new ForbiddenError('This session is in person only - there is no online link.');
        $start = $session['starts_at'] instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($session['starts_at']) : new \DateTimeImmutable((string)$session['starts_at'], new \DateTimeZone('UTC'));
        $end = $session['ends_at'] instanceof \DateTimeInterface ? \DateTimeImmutable::createFromInterface($session['ends_at']) : new \DateTimeImmutable((string)$session['ends_at'], new \DateTimeZone('UTC'));
        $opens = $start->modify('-15 minutes');
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($now < $opens) throw new ForbiddenError('The online link opens 15 minutes before the session starts (' . $opens->format('Y-m-d H:i') . ' UTC).');
        if ($now > $end) throw new ForbiddenError('This session has ended, so the online link is closed.');
        $result = Db::run("INSERT IGNORE INTO session_attendance (conference_id,session_id,user_id,registration_id,method,recorded_by) VALUES (?,?,?,?,'online',?)",[$conferenceId,$sessionId,$userId,$registration['id'],$userId]);
        return ['online_url'=>$session['online_url'],'online_instructions'=>$session['online_instructions'],'recorded'=>$result->affectedRows > 0];
    }

    public static function certificateProgress(string $conferenceId, string $userId): array
    {
        \App\Auth\SessionScope::assertConferenceInSession($conferenceId);
        $timezone = Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? LIMIT 1', [$conferenceId])['timezone'] ?? 'Asia/Kathmandu';
        $registration = Db::pool()->first(
            'SELECT r.id, EXISTS (SELECT 1 FROM conference_attendance ca WHERE ca.registration_id = r.id AND ca.voided_at IS NULL) AS checked_in
             FROM registrations r WHERE r.conference_id = ? AND r.user_id = ? AND r.status = ? LIMIT 1',
            [$conferenceId, $userId, 'confirmed'],
        );
        $minimum = Db::pool()->first('SELECT certificate_min_sessions FROM conference_settings WHERE conference_id = ? LIMIT 1', [$conferenceId])['certificate_min_sessions'] ?? null;
        $release = Db::pool()->first("SELECT opens_at, opens_at <= NOW(3) AS released FROM conference_deadlines WHERE conference_id = ? AND deadline_type = 'certificate_release' LIMIT 1", [$conferenceId]);
        $attendanceRows = Db::query('SELECT method, COUNT(*) AS n FROM session_attendance WHERE conference_id = ? AND user_id = ? AND voided_at IS NULL GROUP BY method', [$conferenceId, $userId]);
        $certificate = Db::pool()->first(
            "SELECT c.id, c.certificate_number, c.status FROM certificates c
             JOIN conference_deadlines cd ON cd.conference_id = c.conference_id AND cd.deadline_type = 'certificate_release' AND cd.opens_at <= NOW(3)
             WHERE c.conference_id = ? AND c.recipient_user_id = ? AND c.certificate_type = 'participation'
             ORDER BY c.issued_at DESC LIMIT 1",
            [$conferenceId, $userId],
        );

        $byMethod = ['qr' => 0, 'online' => 0, 'manual' => 0];
        foreach ($attendanceRows as $row) {
            $byMethod[$row['method']] = (int) $row['n'];
        }
        $attended = array_sum($byMethod);
        $registered = $registration !== null;
        $checkedIn = (bool) ($registration['checked_in'] ?? false);
        $enough = $minimum === null || $attended >= (int) $minimum;
        // Sessions a convenor marked as required for the certificate (none by default).
        $missingRequired = [];
        foreach (\App\Modules\Certificates\CertificateEligibility::participation(Db::pool(), $conferenceId, $userId)['checks'] as $check) {
            if (str_starts_with($check['key'], 'session:') && !$check['met']) {
                $missingRequired[] = $check['label'];
            }
        }
        $eligible = $registered && $checkedIn && $enough && $missingRequired === [];
        $released = (bool) ($release['released'] ?? false);
        $releaseAt = $release === null ? null : \App\Core\Json::isoDate($release['opens_at']);
        if (!$registered) {
            $message = 'You need a confirmed registration to get a certificate.';
        } elseif (!$checkedIn) {
            $message = 'You have not been checked in yet. Show your QR ticket at the registration desk.';
        } elseif (!$enough) {
            $need = (int) $minimum - $attended;
            $message = "You have attended {$attended} of the {$minimum} sessions needed. Attend {$need} more: scan your ticket at the session door, or use Join online.";
        } elseif ($missingRequired !== []) {
            $message = 'You still need to attend: ' . implode('; ', $missingRequired) . '.';
        } elseif (($certificate['status'] ?? null) === 'revoked') {
            $message = 'Your certificate was withdrawn by the organisers. Contact them if you think this is a mistake.';
        } elseif ($certificate !== null) {
            $message = 'Your certificate is ready to download.';
        } elseif (!$released) {
            $date = $releaseAt === null ? null : self::formatReleaseDate($releaseAt, (string) $timezone);
            $message = $date !== null ? "You qualify. Certificates are available from {$date}." : 'You qualify. Certificates will be available once the organisers release them.';
        } else {
            $message = 'You qualify. The organisers have not issued your certificate yet - check back soon.';
        }

        $result = [
            'registered' => $registered, 'checked_in' => $checkedIn, 'sessions_attended' => $attended,
            'sessions_by_method' => $byMethod, 'min_sessions' => $minimum === null ? null : (int) $minimum,
            'release_at' => $releaseAt, 'released' => $released, 'eligible' => $eligible,
            'certificate' => $certificate, 'message' => $message,
        ];
        if ($missingRequired !== []) {
            $result['missing_required_sessions'] = $missingRequired;
        }
        return $result;
    }

    private static function formatReleaseDate(string $iso, string $timezone): ?string
    {
        try {
            $date = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
            $formatter = new \IntlDateFormatter('en-GB', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $timezone, \IntlDateFormatter::GREGORIAN, 'd MMMM yyyy');
            $formatted = $formatter->format($date);
            return $formatted === false ? null : $formatted;
        } catch (\Throwable) {
            return substr($iso, 0, 10);
        }
    }

    private static function settings(string $conferenceId): array
    {
        return Db::pool()->first(
            'SELECT qa_minutes_after_end, audience_feedback_closes_at, schedule_change_emails, audience_abstracts_enabled, public_abstracts_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1',
            [$conferenceId],
        ) ?? ['qa_minutes_after_end' => 30, 'audience_feedback_closes_at' => null, 'schedule_change_emails' => 1, 'audience_abstracts_enabled' => 1, 'public_abstracts_enabled' => 0];
    }

    public static function assertAudienceAbstractsOn(string $conferenceId): void
    {
        if (!(bool) self::settings($conferenceId)['audience_abstracts_enabled']) {
            throw new ForbiddenError('The organisers have not published the accepted abstracts yet.');
        }
    }

    public static function assertPublicAbstractsOn(string $conferenceId): void
    {
        $conference = Db::pool()->first('SELECT status FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId]);
        if ($conference === null || $conference['status'] === 'draft') {
            throw new NotFoundError('This conference does not exist.');
        }
        if (!(bool) self::settings($conferenceId)['public_abstracts_enabled']) {
            throw new NotFoundError('Not found.');
        }
    }

    public static function acceptedAbstracts(string $conferenceId, array $query): array
    {
        $where = ['s.conference_id = ?', 's.deleted_at IS NULL', 's.status IN (?)'];
        $params = [$conferenceId, self::ACCEPTED_STATUSES];
        $trackId = $query['track_id'] ?? null;
        if (is_string($trackId) && preg_match('/^[0-9a-f-]{36}$/i', $trackId)) {
            $where[] = 's.track_id = ?';
            $params[] = $trackId;
        }
        $q = is_string($query['q'] ?? null) && trim($query['q']) !== '' ? mb_substr(trim($query['q']), 0, 100) : null;
        if ($q !== null) {
            $like = '%' . strtr($q, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            $where[] = '(s.title LIKE ? OR s.abstract LIKE ? OR s.submission_code LIKE ? OR EXISTS (SELECT 1 FROM submission_authors sa WHERE sa.submission_id = s.id AND sa.full_name LIKE ?))';
            array_push($params, $like, $like, $like, $like);
        }
        $rows = Db::query(
            'SELECT s.id, s.submission_code, s.title, s.abstract, s.keywords, s.presentation_preference, t.id AS track_id, t.name AS track_name
             FROM submissions s JOIN conference_tracks t ON t.id = s.track_id WHERE ' . implode(' AND ', $where) . ' ORDER BY t.name, s.submission_code, s.title',
            $params,
        );
        $authors = [];
        if ($rows !== []) {
            foreach (Db::query('SELECT submission_id, full_name, affiliation FROM submission_authors WHERE submission_id IN (?) ORDER BY submission_id, author_order', [array_column($rows, 'id')]) as $author) {
                $authors[(string) $author['submission_id']][] = ['full_name' => $author['full_name'], 'affiliation' => $author['affiliation']];
            }
        }
        $tracks = Db::query(
            'SELECT DISTINCT t.id, t.name FROM submissions s JOIN conference_tracks t ON t.id = s.track_id WHERE s.conference_id = ? AND s.deleted_at IS NULL AND s.status IN (?) ORDER BY t.name',
            [$conferenceId, self::ACCEPTED_STATUSES],
        );
        $abstracts = [];
        foreach ($rows as $row) {
            $keywords = is_array($row['keywords']) ? $row['keywords'] : (json_decode((string) $row['keywords'], true) ?? []);
            $abstracts[] = [
                'id' => $row['id'], 'submission_code' => $row['submission_code'], 'title' => $row['title'], 'abstract' => $row['abstract'],
                'keywords' => array_map('strval', $keywords), 'presentation_preference' => $row['presentation_preference'],
                'track' => ['id' => $row['track_id'], 'name' => $row['track_name']], 'authors' => $authors[(string) $row['id']] ?? [],
            ];
        }
        return ['tracks' => $tracks, 'abstracts' => $abstracts];
    }

    public static function programme(string $conferenceId, string $userId): array
    {
        $conference = Db::pool()->first('SELECT timezone FROM conferences WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$conferenceId]);
        if ($conference === null) {
            throw new NotFoundError('This conference does not exist.');
        }
        $sessions = ScheduleService::getAudienceSchedule($conferenceId);
        $registration = Db::pool()->first("SELECT id FROM registrations WHERE conference_id = ? AND user_id = ? AND status = 'confirmed' LIMIT 1", [$conferenceId, $userId]);
        $stars = array_fill_keys(array_column(Db::query('SELECT session_id FROM agenda_items WHERE conference_id = ? AND user_id = ?', [$conferenceId, $userId]), 'session_id'), true);
        $attendance = array_fill_keys(array_column(Db::query('SELECT session_id FROM session_attendance WHERE conference_id = ? AND user_id = ? AND voided_at IS NULL', [$conferenceId, $userId]), 'session_id'), true);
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
