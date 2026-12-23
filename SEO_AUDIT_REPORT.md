# SEO audit report

Date 2026-12-23 · branch `conference-features` · against Google Search Essentials and Search Central guidance
(JavaScript SEO, robots meta / X-Robots-Tag, canonicalization, sitemaps, structured data for Event, soft 404s, Core Web
Vitals). Rankings are not promised and cannot be: this work removes technical obstacles and states facts accurately.

Status words: **Implemented** (code committed) · **Verified** (test evidence below) · **Partially verified** ·
**Blocked by resources** (memory < 4 GB) · **Requires physical devices** · **Requires owner approval** ·
**Requires public hosting**.

## 1. Existing implementation (before 2026-12-23)

| Area | Found |
|---|---|
| Initial HTML | one static `index.html` for **every** address (nginx `try_files $uri /index.html`), HTTP 200 |
| Titles / descriptions | home set by HomePage; conference page set only `document.title = name` and a description; legal pages a title; everything else the home title |
| Canonical / OG | home page only, built from `window.location.origin`; `og:image` hard-coded to `https://conference-project-eta.vercel.app/og-image.png` (retired Node deployment) |
| robots | static `public/robots.txt` (Allow /, Disallow 7 dashboard prefixes) identical on every copy; noindex only on `/verify` and super-admin pages, added as **extra** tags (two robots metas on the admin sign-in page during navigation) |
| Sitemap | none |
| Structured data | React-rendered JSON-LD in the home page body: WebSite, Organization and up to 10 `Event`s, each claimed as "offline" and "scheduled" with no data behind either |
| Status codes | unknown pages and unpublished/unknown conferences: 200 (**soft 404**) |
| Client navigation | pages restored the *previous* title in a passive-effect clean-up, which React runs after the next page's layout effects: a stale title could survive navigation; canonical and OG tags of the home page stayed on every later page |
| Escaping | `serializeJsonLd` was correct (unit-tested) |

## 2. Findings and what was done

### Technical / rendering

| # | Finding | Severity | Action | Status |
|---|---|---|---|---|
| T1 | Link-preview crawlers (Facebook, LinkedIn, WhatsApp, X, Slack, Teams) do not run JavaScript: every conference shared as the generic home card with an image on a dead domain | high | PHP fills the head per address from `APP_URL` | Implemented, Verified |
| T2 | Soft 404s for unknown pages and unpublished conferences | high | real 404 (page still renders its own message) | Implemented, Verified |
| T3 | No environment-specific indexing: a test copy reachable by a crawler would be indexable | high | `SEO_INDEXING` + production + public https required; otherwise `Disallow: /` and noindex everywhere | Implemented, Verified |
| T4 | Duplicate URLs: React Router matches case-insensitively (`/C/My-Conf` rendered the page), trailing slashes, percent-encoded slugs, tracking parameters | medium | 301 to the stored slug / canonical path; canonical never includes the query | Implemented, Verified |
| T5 | Old role URLs (`/author`, …) only redirected in the browser | low | server 301 (query kept, one hop) | Implemented, Verified |
| T6 | API JSON indexable if linked | low | `X-Robots-Tag: noindex` on `/api` at the gateway (crawlable so Google can render) | Implemented, Verified |
| T7 | Googlebot renders JavaScript: conference content appears after rendering (public API, no sign-in) | info | kept; server head and `<noscript>` summary give non-rendering crawlers the essentials; raw and rendered tags identical on first load (tested) | Verified (Playwright rendering); Google's own rendering **requires public hosting** (URL Inspection) |
| T8 | Public pages during an API/database outage | medium | 503 + `Retry-After` (not indexed as empty); app still loads and shows its retry message; if PHP is unreachable nginx serves the plain shell with 503 | Implemented, Verified |
| T9 | Old conference slugs cannot redirect (no slug history in the schema) | low | documented; schema change not made (needs approval) | Requires owner approval |

### Indexing and privacy

| # | Finding | Action | Status |
|---|---|---|---|
| P1 | Certificate verification shows a holder's name | `noindex, nofollow` in page and header, crawl allowed so the noindex is seen; token never echoed in the head | Verified |
| P2 | Token links (reset, set-password, invitations, e-mail verification) | noindex + production `Disallow` | Verified |
| P3 | Dashboards, tickets, live tools | noindex (and sign-in, unchanged) | Verified |
| P4 | Draft / deleted conferences, non-public speakers, announcements for authors only | never in head, JSON-LD, noscript or sitemap (same rule as the public API) | Verified (lab MySQL fixtures) |
| P5 | Demonstration conferences on a public server | `SEO_EXCLUDE_SLUGS` | Verified |
| P6 | robots.txt is not access control | stated in the file and docs; access control unchanged | – |

### Content

| # | Finding | Action |
|---|---|---|
| C1 | Home title 84 characters (cut in results) | "Conference Management System \| Academic Conferences" (51) |
| C2 | Conference description was only the tagline | tagline/theme + dates + venue/city/country + start of the description, plain text ≤ 160 |
| C3 | Conference titles | `<name> \| Conference Details` (the owner's pattern). Long conference names are not shortened (they are the real names) |
| C4 | Call for papers, schedule, speakers, registration, proceedings are sections of the conference page | no thin extra pages created (would be low-value/doorway content); anchors exist |
| C5 | Keyword use | natural terms only (academic conference, call for papers, peer review, registration); no keyword stuffing, no meta keywords, no hidden text, no invented testimonials or achievements |
| C6 | Content accuracy of published conferences | owner/convenor task before launch (SEO_PRODUCTION_CHECKLIST.md A) |

### Structured data

| # | Finding | Action | Status |
|---|---|---|---|
| D1 | Events claimed offline/scheduled without data; on the listing page rather than the event page | home: WebSite + Organization only; conference page: WebPage + Event built only from stored facts; no Event without a physical location; no price, rating, availability or status | Implemented, Verified (unit + lab) |
| D2 | JSON-LD injection through conference fields | JSON hex escapes; test with `</script>` names | Verified |
| D3 | Scholarly article markup for proceedings | not added: proceedings/abstracts have no page of their own; markup must describe a page's main content | N/A (justified) |
| D4 | BreadcrumbList | not added: two-level site, no visible breadcrumb to match | N/A (justified) |
| D5 | Validation with Google's Rich Results Test | needs a public URL | Requires public hosting |

### Social sharing

Open Graph (type, site_name, title, description, url, image, image alt, image size for the fallback) and X
(`summary_large_image`, title, description, image, alt) on indexable pages; banner when present, else the branded
`og-image.png` (1200×630, existing brand colours). Private pages carry no preview tags. Verified in initial HTML
(PHPUnit, lab, Playwright). Platform debuggers: **requires public hosting** (never with localhost or private URLs).

### International

UTF-8 throughout (Ānanda, Śrī, Devanagari pass through titles, descriptions and JSON-LD unescaped as Unicode, escaped
only for `<>&'"`). `<html lang="en">`: all interface and content is English; no translated pages exist, so no `hreflang`
(none invented, nothing auto-translated). Right-to-left: the interface has no RTL layout; conference text in an RTL
script would display but is not mirrored (documented limitation). Certificates keep their Unicode implementation
(unchanged).

### Performance (lab, not field data)

See SEO_TEST_REPORT.md §4. Measured with Playwright Chromium, mobile emulation, Lighthouse-equivalent throttling (4×
CPU, 150 ms RTT, 1.6 Mbit/s): home LCP 1.84 s, CLS 0.054, TBT 34 ms; privacy LCP 1.91 s; conference page LCP 2.55 s
→ **2.34 s** after starting its chunk and data together; INP proxy 104 ms. FCP ≈ 1.8–2.0 s is dominated by the
render-blocking Google Fonts stylesheet and the 110 kB (gzip) main bundle on the slow profile. Field Core Web Vitals:
**requires public hosting** and real traffic. Not changed (trade-offs documented): self-hosting fonts (would remove two
third-party origins and ~2 RTTs; needs the font files and a licence check), making the font CSS non-blocking (would add
layout shift).

### Caching and delivery (nginx)

gzip for HTML, JS, CSS, JSON, SVG, calendar, CSV, and now XML and plain text; fingerprinted `/assets/*`
`public, max-age=31536000, immutable`; pages `no-cache` (PHP's ETag is dropped by nginx's SSI step, so pages of ~1.3 kB gzip are re-sent in full); public images ETag/Last-Modified from
storage; Brotli not available in the nginx-unprivileged image without a custom module (not justified at this scale);
HTTPS/HSTS by Caddy in production (`deploy/production`). Redis caching of public conference data and SEO lookups exists
behind `PUBLIC_CACHE_SECONDS` (off by default; TTL-based invalidation, at most that many seconds stale).

## 3. Security review of the SEO code

| Risk | Result |
|---|---|
| Stored XSS through conference name/tagline/venue in title, meta, noscript | escaped; hostile fixture produced no markup (PHPUnit + lab HTML inspection: only the JSON-LD and module script close a `<script>`) |
| JSON-LD injection | `JSON_HEX_TAG/AMP/APOS/QUOT`; value round-trips |
| Malicious canonical / Host header injection | `APP_URL` only; `Host: evil.example` and `X-Forwarded-Host` never appear (tested) |
| Open redirect | redirects from the route table or the stored slug; `safeLocation()` refuses `//`, `\`, absolute URLs (tested) |
| Sitemap data leakage | public columns of published conferences only; no IDs, tokens or users |
| Cache poisoning | HTML identical for every visitor and request header (tested with and without a session cookie); no `Set-Cookie` on pages |
| Cross-conference leakage | every sub-query is scoped by the looked-up conference's id |
| Expensive sitemap / resource exhaustion | one indexed query, `LIMIT 50000`, machine rate limit, optional Redis cache, 503 instead of a partial list; slug validated before any query |
| Authentication, CSRF/origin guard, admin view-as, rate limits, private files, audit logging | unchanged code paths; pages accept only GET/HEAD; full PHPUnit and the affected browser specs pass |

## 4. Accessibility and mobile (public pages)

Rendered audit at 360 px and 1440 px (SEO_TEST_REPORT.md §5) of `/`, a conference, `/privacy`, `/terms`, `/SYPN` and a
404: one `h1` each, no skipped heading levels, all images with `alt`, no vague link text, no unnamed controls, no
horizontal overflow, every link a crawlable `<a href>`. Small targets are spaced footer lists and inline links (WCAG
2.5.8 exceptions). `responsive` 54/54 and `usabilityAudit` 11/11 in Chromium after the change (Firefox/WebKit
re-runs pending memory; no layout or CSS change was made). The `<noscript>` summary is invisible to JavaScript users
and removed on the first navigation. Mobile content equals desktop content (same React page). Physical devices:
**requires physical-device testing** (RESPONSIVE_COMPATIBILITY_REPORT.md §8).

## 5. Remaining (hosting-dependent or approval-dependent)

1. Rebuild and scan the candidate images with these changes; run `e2e/seo.spec.ts` and the affected specs on the Docker
   test copy (production-equivalent gateway). **Blocked by resources** (≥ 4 GB free needed).
2. Public domain, HTTPS, `SEO_INDEXING=true`, Search Console, sitemap submission, URL Inspection, Rich Results Test,
   social debuggers, field Core Web Vitals. **Requires public hosting** and **owner approval**.
3. Analytics: none installed; options in SEO_PRODUCTION_CHECKLIST.md F. **Requires owner approval**.
4. Physical phones and real Safari for the public pages. **Requires physical devices**.
