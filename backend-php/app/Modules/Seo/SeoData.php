<?php

declare(strict_types=1);

namespace App\Modules\Seo;

use App\Db\Db;
use App\Support\SharedCache;

/**
 * The public conference facts used for page metadata and the sitemap. The visibility rule is exactly the public
 * API's (PublicConferenceService): not a draft and not deleted. Only fields the public conference page already
 * shows are read; no user, submission, review or registration data.
 */
final class SeoData
{
    /** Upper bound of one sitemap file (sitemaps.org); a sitemap index is only needed beyond this. */
    public const SITEMAP_LIMIT = 50000;

    /** @return array<string, mixed>|null */
    public static function conference(string $slug): ?array
    {
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/i', $slug) !== 1 || strlen($slug) > 80) {
            return null;   // cannot be a slug (conferences_slug_chk): no query
        }
        return SharedCache::remember('seo-conference:' . md5(strtolower($slug)), static function () use ($slug): ?array {
            $db = Db::pool();
            $row = $db->first("SELECT id, slug, name, short_name, tagline, theme, description, start_date, end_date,
                    venue_name, address, city, country, banner_path, logo_path, website_url, status, updated_at
                FROM conferences WHERE slug = ? AND status <> 'draft' AND deleted_at IS NULL LIMIT 1", [$slug]);
            if ($row === null) {
                return null;
            }
            $scope = [$row['id']];
            $row['organizers'] = Db::query("SELECT name, website_url FROM conference_supporters
                WHERE conference_id = ? AND is_active = TRUE AND tier = 'organizer' ORDER BY display_order LIMIT 10", $scope);
            $row['keynotes'] = array_column(Db::query("SELECT full_name FROM conference_speakers
                WHERE conference_id = ? AND is_public = TRUE AND speaker_type = 'keynote' ORDER BY display_order LIMIT 20", $scope), 'full_name');
            unset($row['id'], $row['updated_at']);   // plain values only: the same on a cache hit (JSON) and a miss
            return $row;
        });
    }

    /** DATETIME values arrive as DateTimeImmutable (UTC); the cache keeps them as text. */
    private static function utcText(mixed $v): ?string
    {
        if ($v instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($v)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * Published conferences for the sitemap, newest change first. lastmod is the later of the conference's own
     * update and its newest public announcement: both are changes a visitor can see on the page.
     *
     * @return list<array{slug: string, lastmod: ?string}>
     */
    public static function sitemapConferences(): array
    {
        return SharedCache::remember('seo-sitemap', static fn (): array => array_map(
            static fn (array $r): array => ['slug' => (string) $r['slug'], 'lastmod' => self::utcText($r['lastmod'])],
            Db::query("SELECT c.slug, GREATEST(c.updated_at, COALESCE((SELECT MAX(COALESCE(a.publish_at, a.created_at)) FROM announcements a
                    WHERE a.conference_id = c.id AND a.status = 'published' AND JSON_CONTAINS(a.audience, '\"all\"')
                      AND COALESCE(a.publish_at, a.created_at) <= NOW(3)), c.updated_at)) AS lastmod
                FROM conferences c WHERE c.status <> 'draft' AND c.deleted_at IS NULL
                ORDER BY lastmod DESC LIMIT " . self::SITEMAP_LIMIT),
        ));
    }
}
