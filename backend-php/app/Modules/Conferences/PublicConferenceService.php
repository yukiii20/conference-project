<?php

declare(strict_types=1);

namespace App\Modules\Conferences;

use App\Db\Db;

final class PublicConferenceService
{
    private const COLUMNS = 'id, slug, code, name, short_name, tagline, theme, description, start_date, end_date,
        city, country, logo_path, banner_path, primary_color, venue_name, address,
        location_map_url, contact_email, contact_phone, website_url, status';

    public static function list(): array
    {
        return Db::query('SELECT ' . self::COLUMNS . " FROM conferences
            WHERE status <> 'draft' AND deleted_at IS NULL ORDER BY start_date ASC");
    }

    public static function find(string $slug): ?array
    {
        $db = Db::pool();
        $conference = $db->first('SELECT ' . self::COLUMNS . ", welcome_text, submission_guidelines FROM conferences
            WHERE slug = ? AND status <> 'draft' AND deleted_at IS NULL LIMIT 1", [$slug]);
        if ($conference === null) {
            return null;
        }

        $scope = [$conference['id']];
        $tracks = Db::query('SELECT id, name, description FROM conference_tracks
            WHERE conference_id = ? AND is_active = TRUE ORDER BY display_order', $scope);
        $deadlines = Db::query('SELECT deadline_type, opens_at, closes_at FROM conference_deadlines
            WHERE conference_id = ? AND is_public = TRUE', $scope);
        $supporters = Db::query('SELECT id, name, tier, logo_path, website_url FROM conference_supporters
            WHERE conference_id = ? AND is_active = TRUE ORDER BY display_order', $scope);
        $committees = Db::query('SELECT id, name, committee_type, description, display_order FROM committees
            WHERE conference_id = ? AND is_public = TRUE ORDER BY display_order', $scope);
        $speakers = Db::query("SELECT id, full_name, designation, affiliation, bio, photo_path, speaker_type, display_order
            FROM conference_speakers WHERE conference_id = ? AND is_public = TRUE
            ORDER BY FIELD(speaker_type, 'keynote', 'invited', 'panelist', 'guest'), display_order", $scope);
        $announcements = Db::query("SELECT id, title, body, publish_at, created_at FROM announcements
            WHERE conference_id = ? AND status = 'published' AND JSON_CONTAINS(audience, '\"all\"')
            ORDER BY COALESCE(publish_at, created_at) DESC LIMIT 10", $scope);
        $settings = $db->first('SELECT public_abstracts_enabled FROM conference_settings WHERE conference_id = ? LIMIT 1', $scope);

        if ($committees !== []) {
            $ids = array_column($committees, 'id');
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $members = Db::query(
                "SELECT cm.committee_id, COALESCE(u.full_name, cm.display_name) AS member_name,
                    cm.affiliation, cm.country, cm.member_role, cm.display_order
                FROM committee_members cm LEFT JOIN users u ON u.id = cm.user_id
                WHERE cm.committee_id IN ($placeholders) ORDER BY cm.display_order",
                $ids,
            );
            $byCommittee = [];
            foreach ($members as $member) {
                $id = $member['committee_id'];
                unset($member['committee_id']);
                $byCommittee[$id][] = $member;
            }
            foreach ($committees as $index => $committee) {
                $committees[$index]['members'] = $byCommittee[$committee['id']] ?? [];
            }
        }

        return [
            'conference' => $conference,
            'tracks' => $tracks,
            'deadlines' => $deadlines,
            'supporters' => $supporters,
            'committees' => $committees,
            'speakers' => $speakers,
            'announcements' => $announcements,
            'public_abstracts_enabled' => (bool) ($settings['public_abstracts_enabled'] ?? false),
        ];
    }
}
