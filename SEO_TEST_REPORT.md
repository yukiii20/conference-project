# SEO test report

Date 2026-12-23 · branch `conference-features` · code commits f78f79d, 3eacecb, 8d07f1c (SEO), ea6f4c9 (reports).
Synthetic data only (`@example.com`, `e2e-conf`, `feat-*`, temporary `seo-*` fixtures removed afterwards). Nothing was
run against the operational database except one read-only `SELECT @@…` (step 27). Lab measurements only; no field data.

## 1. Automated tests added

| Suite | File | Count | Covers |
|---|---|---|---|
| PHPUnit | `backend-php/tests/Feature/SeoTest.php` | 47 tests, 303 assertions | indexing switch matrix (flag × mode × URL: localhost, IP, http, `.local/.test`, single-label, path); robots.txt both modes; production indexable page with canonical from `APP_URL` while `Host`/`X-Forwarded-Host` are hostile; home JSON-LD; non-production noindex in HTML **and** header; page headers (CSP, frame, cache, ETag); 18 private paths never indexable even in production; tokens never echoed; real 404; `/api` and `/files` keep the kernel's 404; database outage → 503 + Retry-After; impossible slug → 404 without a query; 7 redirects, one hop; open-redirect refusal; escaping of hostile name/tagline/venue/organiser/keynote in title, meta and JSON-LD; Event uses only real fields and none without a location; descriptions plain and ≤ 160; sitemap XML valid, escaped, no invented lastmod; production sitemap 503 when the database is down; unmarked shell; every App.tsx route classified; behind the gateway the asset tags become one SSI include (and the swap matches what Vite writes); SSI commands cannot come from conference data |
| Vitest | `src/lib/seoRoutes.test.ts` | 61 | every `<Route path>` in App.tsx classified (32 paths); private routes have no canonical; unknown → not found; case/trailing-slash canonical; **client and server tables identical** (titles, descriptions, private list); title/description lengths |
| Playwright | `e2e/seo.spec.ts` | 6 | initial HTML of a conference (title, canonical without tracking parameter, OG image, X card, JSON-LD parses, `lang`, noscript); 404/301 behaviour; private pages and tokens; robots/sitemap on a test copy; **client navigation home → conference → back → privacy → sign-in with no leaked tag** (one title, one robots, JSON-LD removed, canonical/og:url match); missing conference; first page keeps the server's tags after the app starts. Server checks skip with a reason under the plain Vite preview |

## 2. Results

| Check | Environment | Result |
|---|---|---|
| `php vendor/bin/phpunit` | host (pdo_sqlite) | **166 tests, 772 assertions, 1 skip** (hb-shape, Windows; runs in the image) |
| `php scripts/check-route-inventory.php` | host | exit 0: 368 canonical + 44 documented PHP-only routes |
| `npx tsc -b`, `npm run lint` | host | 0 errors, 0 problems |
| `npx vitest run` | host | **231/231** (28 files) |
| `npm run build` | host | OK; markers kept in `dist/index.html`; main bundle 109.99 kB gzip (unchanged), ConferencePage 12.9 kB |
| `nginx -t` with the changed `site.conf` | nginx-unprivileged 1.31 | syntax ok |
| Lab integration: real MySQL 8 (127.0.0.1:3399, `conference_cms_php_feat` + synthetic fixtures), scratch PHP server | dev and production-mode (CLI) | statuses as designed (table below); **defect SEO-1 found and fixed** (sitemap 503: DATETIME as DateTimeImmutable); production sitemap valid XML (DOMDocument), 4 static + 4 published conferences, draft and deleted absent, lastmod = genuine change; `SEO_EXCLUDE_SLUGS` removes from sitemap and sets noindex; `Host: evil.example` never reflected |
| Throwaway gateway + FPM stack (internal network, no DB, no ports, removed after) | real nginx + PHP-FPM | `/api` → `X-Robots-Tag: noindex`; page headers equal the old nginx ones; DB outage → 503 + `Retry-After: 120` + app shell; **PHP-FPM stopped → plain shell, 503, noindex, security headers**; gzip on |
| Release-window check (SEO-5): throwaway stack where the PHP container has a **different build** (fake asset names) than the gateway | real nginx 1.31 + FPM | `/privacy` 200, `/nope` 404, `/c/x` 503, `/login` 200: each names the gateway's 6 asset files, 0 stale, 0 unprocessed SSI; `/_shell-assets.html` 404 from outside; busybox `grep` in node:22-alpine gives the same fragment as the test |
| `e2e/seo.spec.ts` | Chromium, Firefox, WebKit (one worker each) | **6/6, 6/6, 6/6** |
| Affected existing specs: `main`, `conferenceFeatures`, `adminPortal` | Chromium | **30/30** |
| `responsive` + `usabilityAudit` | Chromium | **65/65** (after correcting the scratch server to test mode, see §6) |
| Contract (Node/PHP) `95-reports`, `00-foundation` on the synced lab copy | lab | **20/20, 25/25** |
| No cookies / identical HTML for every visitor | scratch server | no `Set-Cookie` on pages; HTML byte-identical with and without a session cookie; ETag → 304 from PHP directly (through the gateway's SSI the ETag is dropped: full re-send) |

### Status codes measured on the lab (development mode = every copy except approved production)

| Address | Status | X-Robots-Tag |
|---|---|---|
| `/`, `/privacy`, `/terms`, `/SYPN`, `/c/<published>` | 200 | noindex, nofollow (non-production) |
| `/c/SEO-Synthetic-2027`, `/c/<slug>/`, `/author?x=1` | 301 → canonical (`?x=1` kept) | – |
| `/c/<draft>`, `/c/<deleted>`, `/c/no-such-conf`, `/nope` | 404 | noindex, nofollow |
| `/login`, `/verify/<id>`, `/portal/author` | 200 | noindex, nofollow |
| `/robots.txt` | 200 (`Disallow: /`) | noindex, nofollow |
| `/sitemap.xml` | 404 | noindex, nofollow |
| `/api/nope` | 404 (kernel's own page) | noindex (gateway) |

Production mode (CLI, same data): public pages `index, follow, max-image-preview:large`, no X-Robots-Tag; private
pages unchanged noindex; robots.txt Allow + 9 Disallow + `Sitemap: https://conference.example.org/sitemap.xml`.

## 3. Security regression (SEO)

All in SeoTest and the lab run: stored XSS through name/tagline/venue/organiser (escaped; only two `</script>` in the
page: JSON-LD and the app's module), JSON-LD injection (hex escapes, value round-trips, Unicode kept), malicious
canonical / Host header injection (APP_URL only), open redirect (`safeLocation`), sitemap leakage (public columns of
published conferences only), cache poisoning (no cookies, identical HTML), cross-conference leakage (sub-queries scoped
by id), token echo (none), expensive sitemap (one 1.25 ms query at 301 conferences, rate-limited, 50k cap, 503 on DB
failure), impossible slugs (no query). Authentication, origin/CSRF guard, admin view-as, rate limits, private files and
audit logging are untouched code paths; full PHPUnit and the affected browser and contract runs pass.

## 4. Performance (lab)

Playwright Chromium, Moto G4 emulation (DPR 1.75), Lighthouse-equivalent mobile throttling (4× CPU, 150 ms RTT,
1.6 Mbit/s down, 750 kbit/s up), cold cache, median of 3 (5 for the A/B), scratch proxy with gzip and immutable assets in
front of PHP + lab MySQL. **Lab values, not Core Web Vitals field data, not a Lighthouse score.**

| Page | TTFB | FCP | LCP (element) | CLS | TBT |
|---|---:|---:|---:|---:|---:|
| `/` | 28 ms | 1.84 s | 1.84 s (P) | 0.054 | 34 ms |
| `/privacy` | 24 ms | 1.91 s | 1.91 s (LI) | 0.001 | 0 ms |
| `/c/e2e-conf` before 8d07f1c | 36 ms | 2.00 s | 2.55 s (H1) | 0.026 | 157 ms |
| `/c/e2e-conf` after 8d07f1c | 37–43 ms | 1.93–1.96 s | **2.34 s** (H1) | 0.026 | 171–201 ms |
| `/c/no-such-conference-2099` (404) | 26 ms | 2.03 s | 2.25 s | 0.002 | 0 ms |

INP proxy (Event Timing, one tap on a home FAQ question, 4× CPU): 104 ms. Server cost of PHP page handling (gateway +
FPM, no DB, 300 requests): median 12.3 ms / p95 16.6 / p99 19.2 vs static file 2.4 / 3.5 / 4.5 ms.
A/B for the conference page: `<link rel=preload as=fetch>` 2.47 s vs none 2.64 s, but WebKit fetched the JSON twice
(verified at the proxy) → rejected; starting the chunk and data from `prefetch.ts` instead: 2.34 s, one request in all
three engines. Third-party requests on every public page: fonts.googleapis.com, fonts.gstatic.com only.

## 5. Accessibility and mobile (rendered, 360 px and 1440 px)

`/`, `/c/e2e-conf`, `/privacy`, `/terms`, `/SYPN`, 404: exactly one `h1`; no skipped heading level; every `img` has
`alt`; no vague link text; no control without an accessible name; no horizontal overflow; all links are `<a href>`
(crawlable). Targets under 24 px: footer link lists (17 px high, spaced: WCAG 2.5.8 spacing exception), inline links
in sentences (exempt), the visually hidden skip link. Images without width/height attributes sit in fixed-size boxes,
except the conference logo (fixed height, auto width; CLS 0.026 measured). No change made (design preserved).
Emulation only: **physical devices not tested**.

## 6. Problems met during testing

| ID | Kind | What | Resolution |
|---|---|---|---|
| SEO-1 | application (new code) | sitemap 503 on MySQL: DATETIME values arrive as `DateTimeImmutable`; unit tests (no DB) could not see it | normalised to UTC text inside the cached closure (3eacecb); verified on MySQL |
| SEO-2 | performance choice | API preload double-fetched in WebKit | replaced by client-side early fetch (8d07f1c) |
| SEO-3 | test environment | a rerun of `main` (2 tests) and a first `responsive` + `usabilityAudit` run (45 tests) failed at sign-in with "Too many attempts. Wait a minute and try again." (20 per 15 min, file store): the scratch PHP server ran in development mode with limits on; the lab's own browser runs use `NODE_ENV=test` | scratch server restarted in test mode: 19/19 and 65/65. Correct guard behaviour, not a defect |
| SEO-4 | test environment | the first contract rerun used the lab's stale code copy | `lab.sh sync`, rerun: 20/20 with the new code |
| SEO-5 | design (found in review, before release) | the PHP copies would have produced the page HTML while the gateway serves `/assets`: during `scalable.ps1 update` (new PHP copies first, gateway last, up to ~1 min) pages would name asset files the old gateway lacks | asset tags come from the gateway via SSI (`_shell-assets.html`); verified with mismatched builds |
| DBE-4 | application (pre-existing) | XLSX report export at 10k participants: attendance 260 s (> 130 s gateway timeout → 504), registrations 49 s | fixed (ea6f4c9): 6.1 s / 3.8 s, byte-identical parts, same peak memory |

## 7. Final candidate (checkpoint 24, 2026-12-23)

| Item | Result |
|---|---|
| Candidate images with the SEO and report changes; Trivy 0.77.0 | app sha256:2af64ffe6e19…, gateway sha256:fbed2144ed0a…: HIGH/CRITICAL fixable 0 / 0 |
| SeoTest with the image's PHP (intl present, no network) | 47/47, 303 assertions |
| Test copy on the final images (real gateway, 2 FPM replicas) | `/` 200, `/c/e2e-conf` 200, `/c/nope` and unknown pages 404, `/author`, `/C/E2E-CONF`, `/c/e2e-conf/` 301 to the stored slug; robots `Disallow: /` + X-Robots-Tag noindex; sitemap 404 (non-production); `/api` noindex; `/verify/…` noindex without canonical; tokens never echoed; `Host`/`X-Forwarded-Host` not reflected; one title, one robots meta; JSON-LD parses; SSI resolved and all 6 asset URLs 200 from this gateway; page headers and `no-cache`, no Set-Cookie |
| `e2e/seo.spec.ts` + affected specs on the Docker test copy (Chromium) | seo 6, main 19, responsive 54, usabilityAudit 11, conferenceFeatures 6, adminPortal 5 = **101/101** (after FV-15, a test-harness schema defect) |
| Firefox / WebKit `responsive` + `usabilityAudit` on the final images | 65/65 each |
| Production mode behind Caddy (Linux rehearsal) | noindex everywhere, `Disallow: /`, sitemap 404, canonical from `APP_URL`, HSTS; `SEO_INDEXING=true` on a non-public host has no effect (robots text then reads "SEO_INDEXING is off": wording only) |
| Not possible here | Google rendering (URL Inspection), Rich Results Test, social debuggers, field CWV: **require public hosting** (SEO_PRODUCTION_CHECKLIST.md) |
