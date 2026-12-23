<?php

declare(strict_types=1);

namespace App\Modules\Seo;

/**
 * Every address the React application answers (src/App.tsx), classified for search engines. The same titles and
 * descriptions are in src/lib/seoRoutes.ts for client-side navigation; tests compare both with App.tsx.
 *
 * Kinds:
 *  - index:      public content, indexable in production, listed in the sitemap
 *  - conference: /c/<slug>, indexable only while the conference is published (looked up in the database)
 *  - private:    works for visitors but is never indexed (sign-in, accounts, dashboards, tokens, verification)
 *  - redirect:   permanent move (old single-role addresses)
 *  - notfound:   no such page (HTTP 404)
 */
final class SeoRouteTable
{
    public const HOME_TITLE = 'Conference Management System | Academic Conferences';
    public const HOME_DESCRIPTION = 'Discover academic conferences, submit research, take part in double-blind peer review, register and receive your certificate — every stage of the conference journey in one place.';

    /** Indexable static pages: canonical path => [title, description]. */
    public const PAGES = [
        '/' => [self::HOME_TITLE, self::HOME_DESCRIPTION],
        '/privacy' => ['Privacy policy | Conference Management System', 'How the Conference Management System collects, uses, shares and protects the personal information of authors, reviewers, organisers and attendees.'],
        '/terms' => ['Terms of use | Conference Management System', 'The terms that apply when you create an account, submit research, review or organise a conference on the Conference Management System.'],
        '/SYPN' => ['SYPN | The team behind Conference Management System', 'Meet SYPN, the team that designed and built the Conference Management System.'],
    ];

    /** Old single-role addresses (src/pages/portal/sidebarConfig.ts OLD_PORTAL_REDIRECTS). */
    public const REDIRECTS = [
        '/author' => '/portal/author',
        '/reviewer' => '/portal/reviewer',
        '/staff' => '/portal/staff',
        '/session-chair' => '/portal/session-chair',
    ];

    /** Exact private paths (lower case) and their titles. */
    private const PRIVATE_EXACT = [
        '/signup' => 'Create an account',
        '/login' => 'Sign in',
        '/forgot-password' => 'Forgot password',
        '/reset-password' => 'Reset password',
        '/verify-email' => 'Verify your email',
        '/invitations/accept' => 'Accept invitation',
        '/change-password' => 'Change password',
        '/set-password' => 'Set your password',
        '/profile' => 'Your profile',
        '/super-admin' => 'Administrator',
        '/super-admin/login' => 'Administrator sign in',
        '/convenor' => 'Convenor',
        '/manager' => 'Conference manager',
        '/portal' => 'Your portal',
        '/verify' => 'Verify a certificate',
    ];

    /** Private path patterns (case-insensitive, like React Router) and their titles. */
    private const PRIVATE_PATTERNS = [
        '#^/c/[^/]+/ticket$#i' => 'Your ticket',
        '#^/c/[^/]+/login$#i' => 'Sign in',
        '#^/c/[^/]+/signup$#i' => 'Create an account',
        '#^/c/[^/]+/forgot-password$#i' => 'Forgot password',
        '#^/c/[^/]+/reset-password$#i' => 'Reset password',
        '#^/super-admin/view-as/[^/]+(/.*)?$#i' => 'Administrator',
        '#^/convenor/.+$#i' => 'Convenor',
        '#^/manager/.+$#i' => 'Conference manager',
        '#^/portal/.+$#i' => 'Your portal',
        '#^/moderate/[^/]+/[^/]+$#i' => 'Moderate questions',
        '#^/display/[^/]+/[^/]+$#i' => 'Live display',
        '#^/timer/[^/]+/[^/]+$#i' => 'Session timer',
        '#^/verify/[^/]+$#i' => 'Verify a certificate',
    ];

    /**
     * @return array{kind: string, path: string, title?: string, description?: string, slug?: string, segment?: string, location?: string}
     */
    public static function classify(string $path): array
    {
        $path = '/' . ltrim($path, '/');
        // A trailing slash is a duplicate address: move it (but never "//evil.example", see below).
        if ($path !== '/' && str_ends_with($path, '/')) {
            $trimmed = rtrim($path, '/');
            $target = self::classify($trimmed === '' ? '/' : $trimmed);
            if ($target['kind'] === 'notfound') {
                return $target;
            }
            return ['kind' => 'redirect', 'path' => $path, 'location' => $target['kind'] === 'redirect' ? $target['location'] : $target['path']];
        }
        foreach (self::PAGES as $canonical => [$title, $description]) {
            if (strcasecmp($path, $canonical) === 0) {
                return $path === $canonical
                    ? ['kind' => 'index', 'path' => $canonical, 'title' => $title, 'description' => $description]
                    : ['kind' => 'redirect', 'path' => $path, 'location' => $canonical];
            }
        }
        foreach (self::REDIRECTS as $old => $new) {
            if (strcasecmp($path, $old) === 0) {
                return ['kind' => 'redirect', 'path' => $path, 'location' => $new];
            }
        }
        if (preg_match('#^/c/([^/]+)$#i', $path, $m) === 1) {
            return ['kind' => 'conference', 'path' => $path, 'slug' => rawurldecode($m[1]), 'segment' => $m[1]];
        }
        $lower = strtolower($path);
        if (isset(self::PRIVATE_EXACT[$lower])) {
            return ['kind' => 'private', 'path' => $path, 'title' => self::PRIVATE_EXACT[$lower]];
        }
        foreach (self::PRIVATE_PATTERNS as $pattern => $title) {
            if (preg_match($pattern, $path) === 1) {
                return ['kind' => 'private', 'path' => $path, 'title' => $title];
            }
        }
        return ['kind' => 'notfound', 'path' => $path];
    }

    /** Only same-site absolute paths are ever used as a redirect target. */
    public static function safeLocation(string $location, string $query): string
    {
        if (!str_starts_with($location, '/') || str_starts_with($location, '//') || str_contains($location, '\\')) {
            return '/';
        }
        return $query === '' ? $location : $location . '?' . $query;
    }
}
