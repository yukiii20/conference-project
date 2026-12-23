<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/**
 * Builds the <head> tags of a page and the conference's structured data. Every value that can come from a convenor
 * (names, descriptions, addresses, image paths) is escaped for its context: htmlspecialchars for attributes and text,
 * JSON with <, >, &, ' and " as \u escapes inside <script type="application/ld+json">.
 */
final class SeoHead
{
    public const DESCRIPTION_LENGTH = 160;
    public const FALLBACK_IMAGE = '/og-image.png';
    public const FALLBACK_IMAGE_ALT = 'Conference Management System: calls for papers, peer review, programmes and certificates';

    /**
     * @param array{title: string, description?: ?string, canonical?: ?string, robots: string, image?: ?string,
     *   imageAlt?: ?string, imageSize?: ?array{0:int,1:int}, type?: string, jsonLd?: ?array<mixed>} $meta
     */
    public static function render(array $meta): string
    {
        $t = [];
        $t[] = '<title data-seo="1">' . self::e($meta['title']) . '</title>';
        if (($meta['description'] ?? null) !== null && $meta['description'] !== '') {
            $t[] = self::meta('name', 'description', $meta['description']);
        }
        $t[] = self::meta('name', 'robots', $meta['robots']);
        if (($meta['canonical'] ?? null) !== null) {
            $t[] = '<link rel="canonical" href="' . self::e($meta['canonical']) . '" data-seo="1" />';
            // Link previews (Facebook, LinkedIn, WhatsApp, Messenger, X, Slack, Teams...) read these without running the app.
            $t[] = self::meta('property', 'og:type', $meta['type'] ?? 'website');
            $t[] = self::meta('property', 'og:site_name', SeoConfig::SITE_NAME);
            $t[] = self::meta('property', 'og:title', $meta['title']);
            if (($meta['description'] ?? null) !== null && $meta['description'] !== '') {
                $t[] = self::meta('property', 'og:description', $meta['description']);
            }
            $t[] = self::meta('property', 'og:url', $meta['canonical']);
            $image = $meta['image'] ?? null;
            if ($image !== null) {
                $t[] = self::meta('property', 'og:image', $image);
                if (isset($meta['imageSize'])) {
                    $t[] = self::meta('property', 'og:image:width', (string) $meta['imageSize'][0]);
                    $t[] = self::meta('property', 'og:image:height', (string) $meta['imageSize'][1]);
                }
                $t[] = self::meta('property', 'og:image:alt', $meta['imageAlt'] ?? $meta['title']);
            }
            $t[] = self::meta('name', 'twitter:card', $image !== null ? 'summary_large_image' : 'summary');
            $t[] = self::meta('name', 'twitter:title', $meta['title']);
            if (($meta['description'] ?? null) !== null && $meta['description'] !== '') {
                $t[] = self::meta('name', 'twitter:description', $meta['description']);
            }
            if ($image !== null) {
                $t[] = self::meta('name', 'twitter:image', $image);
                $t[] = self::meta('name', 'twitter:image:alt', $meta['imageAlt'] ?? $meta['title']);
            }
        }
        if (($meta['jsonLd'] ?? null) !== null) {
            $t[] = '<script type="application/ld+json" data-seo="1">' . self::jsonLd($meta['jsonLd']) . '</script>';
        }
        return implode("\n    ", $t);
    }

    /** JSON for an inline script element: cannot close the element or start a comment, still parses to the same value. */
    public static function jsonLd(array $value): string
    {
        return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function meta(string $attr, string $key, string $content): string
    {
        return '<meta ' . $attr . '="' . $key . '" content="' . self::e($content) . '" data-seo="1" />';
    }

    /** Plain text from convenor-written Markdown/HTML, cut at a word boundary. */
    public static function plainText(?string $text, int $max = self::DESCRIPTION_LENGTH): string
    {
        if ($text === null) {
            return '';
        }
        $s = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $text) ?? '';         // images
        $s = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $s) ?? '';          // links keep their text
        $s = strip_tags($s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('/(^|\s)[#>*_`~-]+(?=\s|$)|[*_`~]+/u', ' ', $s) ?? '';   // markdown markers
        $s = trim(preg_replace(['/\s+/u', '/ ([,.;:!?])/u'], [' ', '$1'], $s) ?? '');
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $max / 2) {
            $cut = mb_substr($cut, 0, $space);
        }
        return rtrim($cut, " ,.;:-–—") . '…';
    }

    /** "12–14 March 2027", "30 March – 2 April 2027", "30 December 2026 – 2 January 2027" (dates as stored). */
    public static function dateRange(string $start, string $end): string
    {
        $a = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($start, 0, 10));
        $b = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($end, 0, 10));
        if ($a === false || $b === false) {
            return '';
        }
        if ($a == $b) {
            return $a->format('j F Y');
        }
        if ($a->format('Y-m') === $b->format('Y-m')) {
            return $a->format('j') . '–' . $b->format('j F Y');
        }
        if ($a->format('Y') === $b->format('Y')) {
            return $a->format('j F') . ' – ' . $b->format('j F Y');
        }
        return $a->format('j F Y') . ' – ' . $b->format('j F Y');
    }

    /** @param array<string, mixed> $c */
    public static function conferencePlace(array $c): string
    {
        $parts = array_values(array_filter([
            self::str($c['venue_name'] ?? null),
            self::str($c['city'] ?? null),
            self::countryName(self::str($c['country'] ?? null)),
        ], static fn (string $s) => $s !== ''));
        return implode(', ', array_unique($parts));
    }

    /** @param array<string, mixed> $c */
    public static function conferenceDescription(array $c): string
    {
        $lead = self::plainText(self::str($c['tagline'] ?? null) ?: self::str($c['theme'] ?? null), 120);
        $facts = trim(self::dateRange((string) $c['start_date'], (string) $c['end_date']) . (self::conferencePlace($c) !== '' ? ', ' . self::conferencePlace($c) : ''), ', ');
        $text = $lead !== '' ? rtrim($lead, '.…') . '. ' . $facts . '.' : 'Academic conference, ' . $facts . '.';
        $about = self::plainText(self::str($c['description'] ?? null), 400);
        if ($about !== '' && mb_strlen($text) + 1 + mb_strlen($about) > self::DESCRIPTION_LENGTH) {
            $room = self::DESCRIPTION_LENGTH - mb_strlen($text) - 1;
            $about = $room >= 40 ? self::plainText($about, $room) : '';
        }
        return self::plainText(trim($text . ' ' . $about), self::DESCRIPTION_LENGTH);
    }

    /**
     * schema.org Event for a published conference. Only facts the page shows are used; Google requires a location,
     * so a conference without a venue, address or city gets no Event (an online location is not recorded in this
     * system, and none is invented). No price, rating, status or attendance mode beyond what the data supports.
     *
     * @param array<string, mixed> $c
     * @return array<string, mixed>|null
     */
    public static function eventJsonLd(array $c, string $url, string $description, ?string $image): ?array
    {
        $venue = self::str($c['venue_name'] ?? null);
        $address = self::str($c['address'] ?? null);
        $city = self::str($c['city'] ?? null);
        $country = self::str($c['country'] ?? null);
        if ($venue === '' && $address === '' && $city === '') {
            return null;
        }
        $postal = array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => $address,
            'addressLocality' => $city,
            'addressCountry' => $country,
        ], static fn ($v) => $v !== '');
        $event = [
            '@type' => 'Event',
            'name' => (string) $c['name'],
            'url' => $url,
            'startDate' => substr((string) $c['start_date'], 0, 10),
            'endDate' => substr((string) $c['end_date'], 0, 10),
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location' => ['@type' => 'Place', 'name' => $venue !== '' ? $venue : ($city !== '' ? $city : $address), 'address' => $postal],
        ];
        if ($description !== '') {
            $event['description'] = $description;
        }
        if ($image !== null) {
            $event['image'] = [$image];
        }
        $organizers = [];
        foreach ($c['organizers'] ?? [] as $o) {
            $name = self::str($o['name'] ?? null);
            if ($name === '') {
                continue;
            }
            $org = ['@type' => 'Organization', 'name' => $name];
            $site = self::str($o['website_url'] ?? null);
            if (preg_match('#^https?://#i', $site) === 1) {
                $org['url'] = $site;
            }
            $organizers[] = $org;
        }
        if ($organizers !== []) {
            $event['organizer'] = count($organizers) === 1 ? $organizers[0] : $organizers;
        }
        $keynotes = array_values(array_filter(array_map(self::str(...), $c['keynotes'] ?? []), static fn (string $s) => $s !== ''));
        if ($keynotes !== []) {
            $event['performer'] = array_map(static fn (string $n) => ['@type' => 'Person', 'name' => $n], $keynotes);
        }
        return $event;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? trim($v) : '';
    }

    /** English country name for an ISO code, as the page shows it (falls back to the code). */
    public static function countryName(string $code): string
    {
        if ($code === '') {
            return '';
        }
        if (class_exists(\Locale::class)) {
            $name = \Locale::getDisplayRegion('-' . $code, 'en');
            if (is_string($name) && $name !== '' && $name !== $code) {
                return $name;
            }
        }
        return $code;
    }
}
