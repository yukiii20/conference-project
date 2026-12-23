# SEO route inventory

Date 2026-12-23, branch `conference-features`. Source of truth: `src/App.tsx` (every route), classified by
`backend-php/app/Modules/Seo/SeoRouteTable.php` (server, first page load) and `src/lib/seoRoutes.ts` (client navigation).
Two tests keep them aligned: `src/lib/seoRoutes.test.ts` (Vitest) and `SeoTest::test_every_app_route_is_classified`
(PHPUnit) fail if a route in App.tsx is not classified or if the indexable pages' titles/descriptions differ.

**Every page is non-indexable today.** Indexing is switched on only by `SEO_INDEXING=true` on a production server with a
public `https://` `APP_URL` (not localhost, an IP address or a `.local/.test/.example/...` name). The operational copy
(`http://localhost:8080`) and the test copy can never be indexed, whatever the setting. The "Production" column below is
what applies once the owner approves public indexing on the real domain.

Status legend: **Indexable** · **Non-indexable** (works for visitors, `noindex, nofollow` in the page and in
`X-Robots-Tag`) · **Auth required** (sign-in enforced by the app and the API; also non-indexable) · **Excluded for privacy**
(tokens or personal data) · **Redirect** (301) · **Not found** (404) · **Pending public deployment** (indexable only after
SEO_INDEXING is approved on the real domain).

## Public content

| Route | HTTP | Production | Today | Title | In sitemap | Notes |
|---|---|---|---|---|---|---|
| `/` | 200 | Indexable | Pending public deployment | Conference Management System \| Academic Conferences | yes (no lastmod) | WebSite + Organization JSON-LD; conference list, FAQ, contact are sections of this page |
| `/c/<slug>` (published: status ≠ draft, not deleted) | 200 | Indexable | Pending public deployment | `<Conference name> \| Conference Details` | yes, lastmod = later of conference update and newest public announcement | WebPage + Event JSON-LD (Event only with a venue/address/city); call for papers, programme, speakers, registration, announcements, accepted abstracts, publications and archive are **sections of this page** (`#programme`, `#registration`, ...), not separate pages |
| `/c/<slug>` listed in `SEO_EXCLUDE_SLUGS` | 200 | Non-indexable | Non-indexable | as above | no | for demonstration/test conferences |
| `/c/<slug>` draft, deleted or unknown | **404** | Not found | Not found | Conference not found \| … | no | was a soft 404 (200) before 2026-12-23 |
| `/c/<Slug>` (other case), `/c/<slug>/`, percent-encoded slug | **301** → `/c/<slug>` | Redirect | Redirect | – | – | one hop; query string kept |
| `/c/<slug>` while the database is unavailable | **503** + `Retry-After: 120` | – | – | site name | – | temporary; the app still loads |
| `/privacy` | 200 | Indexable | Pending public deployment | Privacy policy \| Conference Management System | yes | template text, "not reviewed by a lawyer" notice in the source |
| `/terms` | 200 | Indexable | Pending public deployment | Terms of use \| Conference Management System | yes | same |
| `/SYPN` | 200 | Indexable | Pending public deployment | SYPN \| The team behind Conference Management System | yes | the team page (names the authors deliberately publish); owner may exclude it |

## Accounts, sign-in and tokens

| Route | HTTP | Status | Why |
|---|---|---|---|
| `/login`, `/signup`, `/forgot-password`, `/c/<slug>/login`, `/c/<slug>/signup`, `/c/<slug>/forgot-password` | 200 | Non-indexable | forms, no content |
| `/reset-password`, `/c/<slug>/reset-password`, `/set-password`, `/verify-email`, `/invitations/accept` | 200 | Excluded for privacy | carry secret tokens in the query string; noindex, and `Disallow` in production robots.txt so a leaked link is not fetched; the token is never echoed in the page head |
| `/change-password`, `/profile` | 200 | Auth required | |
| `/verify`, `/verify/<token>` | 200 | Excluded for privacy | public certificate check by design, but a certificate holder's name must not become searchable: `noindex, nofollow` (page and header; the API lookup also sends `X-Robots-Tag`). Crawling is **not** disallowed on purpose, so a crawler that finds a shared link can read the noindex |
| `/c/<slug>/ticket` | 200 | Auth required | personal QR ticket |

## Dashboards and live tools (sign-in required)

| Route | HTTP | Status |
|---|---|---|
| `/super-admin`, `/super-admin/login`, `/super-admin/view-as/<id>/*` | 200 | Auth required |
| `/convenor`, `/convenor/*`, `/manager`, `/manager/*` | 200 | Auth required |
| `/portal`, `/portal/*` (author, reviewer, staff, session chair, audience) | 200 | Auth required |
| `/moderate/<conf>/<session>`, `/display/<conf>/<session>`, `/timer/<conf>/<session>` | 200 | Auth required |
| `/author`, `/reviewer`, `/staff`, `/session-chair` | **301** → `/portal/<role>` (query kept) | Redirect (old bookmarks and stored notification links keep working) |

## Machine and non-page addresses

| Address | Status | Notes |
|---|---|---|
| `/api/*` | Non-indexable | `X-Robots-Tag: noindex` from the gateway on every answer. Crawlable on purpose: Google renders the public pages with the public API (conference, schedule, settings) |
| `/api/internal/*`, `/api/webhooks/*`, `/api/calendar/*` | Excluded | `Disallow` in production robots.txt (machine endpoints, private calendar tokens) |
| `/files/public/*` | indexable images | conference banners and logos (used for link previews); private files are only behind permission-checked `/api` routes |
| `/assets/*` | crawlable | fingerprinted JS/CSS, `immutable`; must stay crawlable so Google can render |
| `/robots.txt` | 200 | production: allow + Disallow list + `Sitemap:`; every other copy: `Disallow: /` |
| `/sitemap.xml` | 200 in production; 404 elsewhere | 503 if the database is unavailable (never a partial list) |
| `/index.html` | 200 | the static shell (no canonical); not linked anywhere |
| any other address | **404** | was a soft 404 (200) before 2026-12-23 |

## Not present (deliberately not created)

There are no separate pages for the call for papers, schedule, speakers, registration, announcements, proceedings,
abstracts, contact or FAQ: they are sections of `/` or `/c/<slug>` with their own anchors. Creating thin pages only to
target search terms would be low-value or doorway content. No search-result pages exist (the home page filter is
client-side), so none can be indexed. Monitoring dashboards (Grafana, Prometheus) are on separate, unpublished ports.

Old conference addresses (a slug changed by a convenor) cannot be redirected: the database keeps no slug history and the
schema must not be changed without approval. Changing a published conference's slug therefore breaks old links;
recommendation in SEO_PRODUCTION_CHECKLIST.md.
